import { formatCurrency, toTitleCase } from '../lib/format';

export interface LineItem {
  description: string;
  qty: number;
  rate: number;
  amount: number;
  // Which repair-option bundle this item belongs to (1 = the default/only bundle in the
  // common case). Only meaningful when a quote has 2+ distinct values present -- see
  // EditQuotePage's grouped rendering and QuotesController::syncFromRepairs() server-side.
  option_number?: number;
}

interface LineItemsEditorProps {
  items: LineItem[];
  onChange: (items: LineItem[]) => void;
  disabled?: boolean;
  // Which option bundle new items added here should belong to -- e.g. EditQuotePage renders
  // one LineItemsEditor per option group and passes that group's number through. Defaults to
  // 1 (the only/default bundle) for callers that don't use the option-bundle feature.
  optionNumber?: number;
}

export function LineItemsEditor({ items, onChange, disabled, optionNumber = 1 }: LineItemsEditorProps) {
  const updateItem = (idx: number, patch: Partial<LineItem>) => {
    const next = items.map((item, i) => {
      if (i !== idx) return item;
      const merged = { ...item, ...patch };
      merged.amount = (merged.qty || 0) * (merged.rate || 0);
      return merged;
    });
    onChange(next);
  };

  const addItem = () => {
    onChange([...items, { description: '', qty: 1, rate: 0, amount: 0, option_number: optionNumber }]);
  };

  const removeItem = (idx: number) => {
    onChange(items.filter((_, i) => i !== idx));
  };

  return (
    <div>
      <div className="space-y-3">
        {items.map((item, idx) => (
          <div key={idx} className="border border-gray-200 rounded-md p-2 space-y-2 bg-gray-50">
            {/* Description — full-width auto-growing textarea */}
            <textarea
              placeholder="Description"
              value={item.description}
              rows={1}
              ref={(el) => {
                // Auto-grow on mount/whenever loaded value changes, not just on typing --
                // otherwise existing long descriptions loaded from the server stay clipped
                // at minHeight until the user happens to edit that field.
                if (el) {
                  el.style.height = 'auto';
                  el.style.height = el.scrollHeight + 'px';
                }
              }}
              onChange={(e) => {
                // Auto-grow: reset height then set to scrollHeight
                e.target.style.height = 'auto';
                e.target.style.height = e.target.scrollHeight + 'px';
                updateItem(idx, { description: e.target.value });
              }}
              onBlur={(e) => updateItem(idx, { description: toTitleCase(e.target.value) })}
              disabled={disabled}
              style={{ resize: 'none', overflow: 'hidden', minHeight: '36px' }}
              className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm leading-snug"
            />
            {/* Qty / Rate / Amount / Remove on one row */}
            <div className="flex items-center gap-2">
              <input
                type="number"
                min="0"
                step="1"
                onWheel={(e) => e.currentTarget.blur()}
                placeholder="Qty"
                value={item.qty}
                onChange={(e) => updateItem(idx, { qty: parseFloat(e.target.value) || 0 })}
                disabled={disabled}
                className="w-20 px-3 py-2 border border-gray-300 rounded-md text-sm"
              />
              <input
                type="number"
                min="0"
                step="0.01"
                onWheel={(e) => e.currentTarget.blur()}
                placeholder="Rate"
                value={item.rate}
                onChange={(e) => updateItem(idx, { rate: parseFloat(e.target.value) || 0 })}
                disabled={disabled}
                className="w-28 px-3 py-2 border border-gray-300 rounded-md text-sm"
              />
              <span className="flex-1 text-sm font-semibold text-right">{formatCurrency(item.amount)}</span>
              <button
                type="button"
                onClick={() => removeItem(idx)}
                disabled={disabled}
                className="text-red-600 hover:text-red-800 text-sm px-1"
                title="Remove item"
              >
                ✕
              </button>
            </div>
          </div>
        ))}
      </div>

      {items.length === 0 && <p className="text-sm text-gray-500 mb-2">No line items yet.</p>}

      <button
        type="button"
        onClick={addItem}
        disabled={disabled}
        className="mt-3 text-sm text-primary hover:underline"
      >
        + Add Line Item
      </button>
    </div>
  );
}
