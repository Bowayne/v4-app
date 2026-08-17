// Business/personal split percentage input, reused on the transaction row, the category
// form, and the rule form. `value` follows the same null-means-inherit convention as the
// backend: null on a transaction means "use the category's default_business_percent",
// null on a category means "not typically split" (100/0 from business_personal).
interface SplitEditorProps {
  value: number | string | null | undefined;
  onChange: (value: number | null) => void;
  inheritedPercent?: number | null; // what null actually resolves to, for the placeholder/label
  disabled?: boolean;
}

export function SplitEditor({ value, onChange, inheritedPercent, disabled }: SplitEditorProps) {
  const numeric = value === null || value === undefined || value === '' ? null : Number(value);
  const effective = numeric !== null ? numeric : inheritedPercent ?? 100;

  return (
    <div className="flex items-center gap-2">
      <input
        type="number"
        min={0}
        max={100}
        step={1}
        disabled={disabled}
        value={numeric ?? ''}
        placeholder={String(inheritedPercent ?? 100)}
        onChange={(e) => {
          const raw = e.target.value;
          if (raw === '') { onChange(null); return; }
          const n = Math.max(0, Math.min(100, Number(raw)));
          onChange(n);
        }}
        onWheel={(e) => e.currentTarget.blur()}
        className="w-16 px-2 py-1 border border-gray-300 rounded text-sm text-right disabled:bg-gray-100"
        title="Business % -- leave blank to use the category default"
      />
      <span className="text-xs text-gray-500 whitespace-nowrap">
        {effective}% Biz / {100 - effective}% Personal
      </span>
    </div>
  );
}
