interface ToggleProps {
  checked: boolean;
  onChange: (next: boolean) => void;
  disabled?: boolean;
  label?: string;
}

// Reusable on/off switch for the permission matrix (Settings > Staff & Permissions) and
// anywhere else a boolean setting needs a visual switch rather than a bare checkbox.
export function Toggle({ checked, onChange, disabled, label }: ToggleProps) {
  return (
    <label className={`inline-flex items-center gap-2 ${disabled ? 'opacity-50' : 'cursor-pointer'}`}>
      <button
        type="button"
        role="switch"
        aria-checked={checked}
        disabled={disabled}
        onClick={() => onChange(!checked)}
        className={`relative inline-flex h-5 w-9 flex-none items-center rounded-full transition-colors ${
          checked ? 'bg-primary' : 'bg-gray-300'
        } ${disabled ? 'cursor-not-allowed' : 'cursor-pointer'}`}
      >
        <span
          className={`inline-block h-4 w-4 transform rounded-full bg-white transition-transform ${
            checked ? 'translate-x-4' : 'translate-x-0.5'
          }`}
        />
      </button>
      {label && <span className="text-sm text-gray-700">{label}</span>}
    </label>
  );
}

// Three-state all/own/none control for a resource action (Jobs: edit, Checklists: delete, ...).
export function ScopeSelect({
  value,
  onChange,
  disabled,
}: {
  value: 'all' | 'own' | 'none';
  onChange: (next: 'all' | 'own' | 'none') => void;
  disabled?: boolean;
}) {
  return (
    <select
      value={value}
      disabled={disabled}
      onChange={(e) => onChange(e.target.value as 'all' | 'own' | 'none')}
      className="text-sm border border-gray-300 rounded px-2 py-1 disabled:opacity-50"
    >
      <option value="all">All records</option>
      <option value="own">Own records only</option>
      <option value="none">No access</option>
    </select>
  );
}
