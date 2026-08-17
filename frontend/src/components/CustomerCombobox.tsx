import { useEffect, useRef, useState } from 'react';

interface CustomerComboboxProps {
  customers: any[];
  value: string;
  onChange: (customerId: string) => void;
  disabled?: boolean;
  error?: string;
  label?: string;
}

// Single type-to-filter + select box: typing narrows a dropdown of matching customers
// (by name or phone), clicking one selects it. Replaces the old separate
// "filter text box" + "native select" pair with one combined control.
export function CustomerCombobox({ customers, value, onChange, disabled, error, label = 'Customer' }: CustomerComboboxProps) {
  const [query, setQuery] = useState('');
  const [open, setOpen] = useState(false);
  const containerRef = useRef<HTMLDivElement>(null);

  const selected = (customers || []).find((c: any) => String(c.id) === String(value));

  useEffect(() => {
    function handleClickOutside(e: MouseEvent) {
      if (containerRef.current && !containerRef.current.contains(e.target as Node)) {
        setOpen(false);
        setQuery('');
      }
    }
    document.addEventListener('mousedown', handleClickOutside);
    return () => document.removeEventListener('mousedown', handleClickOutside);
  }, []);

  // Restricted roles get phone redacted server-side (null) -- account_number still
  // disambiguates same-named customers without exposing contact info.
  const disambiguator = (c: any) => c.phone || (c.account_number ? `#${c.account_number}` : '');
  const labelFor = (c: any) => {
    const d = disambiguator(c);
    return d ? `${c.name} (${d})` : c.name;
  };

  const filterLower = query.trim().toLowerCase();
  const filtered = filterLower
    ? (customers || []).filter(
        (c: any) =>
          (c.name || '').toLowerCase().includes(filterLower) ||
          (c.phone || '').toLowerCase().includes(filterLower) ||
          (c.account_number || '').toLowerCase().includes(filterLower)
      )
    : customers || [];

  const displayValue = open ? query : selected ? labelFor(selected) : '';

  const handleSelect = (id: string) => {
    onChange(id);
    setOpen(false);
    setQuery('');
  };

  return (
    <div className="mb-4 relative" ref={containerRef}>
      <label className="block text-sm font-medium text-gray-700 mb-1">{label}</label>
      <input
        type="text"
        value={displayValue}
        onChange={(e) => {
          setQuery(e.target.value);
          setOpen(true);
        }}
        onFocus={() => {
          setOpen(true);
          setQuery('');
        }}
        onKeyDown={(e) => {
          if (e.key === 'Escape') {
            setOpen(false);
            setQuery('');
          }
        }}
        placeholder="Type to search by name or phone..."
        disabled={disabled}
        className={`w-full px-3 py-2 border rounded-md text-sm focus:outline-none focus:ring-1 ${
          error ? 'border-red-300 focus:ring-red-500' : 'border-gray-300 focus:ring-primary'
        }`}
      />
      {error && <p className="text-sm text-red-600 mt-1">{error}</p>}
      {open && (
        <div className="absolute z-10 mt-1 w-full max-h-60 overflow-auto bg-white border border-gray-300 rounded-md shadow-lg">
          <div
            className="px-3 py-2 text-sm text-gray-500 cursor-pointer hover:bg-gray-100"
            onMouseDown={() => handleSelect('')}
          >
            -- Select Customer --
          </div>
          {filtered.length === 0 && <div className="px-3 py-2 text-sm text-gray-400">No matching customers</div>}
          {filtered.map((c: any) => (
            <div
              key={c.id}
              className="px-3 py-2 text-sm cursor-pointer hover:bg-gray-100"
              onMouseDown={() => handleSelect(String(c.id))}
            >
              {labelFor(c)}
            </div>
          ))}
        </div>
      )}
    </div>
  );
}
