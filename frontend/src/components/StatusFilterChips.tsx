interface StatusFilterChipsProps {
  options: { value: string; label: string }[];
  active: string;
  onChange: (value: string) => void;
  counts?: Record<string, number>;
}

// Shared quick-filter chip row for list pages (Jobs/Quotes/Invoices) -- click a status to
// narrow the list to it, click again (or "All") to clear. Purely client-side filtering on
// top of whatever the page already fetched, same as the existing text search box.
export function StatusFilterChips({ options, active, onChange, counts }: StatusFilterChipsProps) {
  const chipClass = (isActive: boolean) =>
    `px-3 py-1 rounded-full text-xs font-semibold border transition whitespace-nowrap ${
      isActive
        ? 'bg-primary text-white border-primary'
        : 'bg-gray-100 text-gray-700 border-gray-200 hover:bg-gray-200'
    }`;

  return (
    <div className="flex flex-wrap gap-2">
      <button type="button" className={chipClass(active === '')} onClick={() => onChange('')}>
        All{counts ? ` (${Object.values(counts).reduce((a, b) => a + b, 0)})` : ''}
      </button>
      {options.map((opt) => (
        <button
          key={opt.value}
          type="button"
          className={chipClass(active === opt.value)}
          onClick={() => onChange(active === opt.value ? '' : opt.value)}
        >
          {opt.label}
          {counts ? ` (${counts[opt.value] || 0})` : ''}
        </button>
      ))}
    </div>
  );
}
