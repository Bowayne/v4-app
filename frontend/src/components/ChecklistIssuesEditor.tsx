import { toTitleCase } from '../lib/format';

export interface ChecklistIssue {
  item: string;
  note: string;
  price: number | '';
}

interface ChecklistIssuesEditorProps {
  issues: ChecklistIssue[];
  onChange: (issues: ChecklistIssue[]) => void;
  disabled?: boolean;
}

export function ChecklistIssuesEditor({ issues, onChange, disabled }: ChecklistIssuesEditorProps) {
  const updateIssue = (idx: number, patch: Partial<ChecklistIssue>) => {
    onChange(issues.map((issue, i) => (i === idx ? { ...issue, ...patch } : issue)));
  };

  const addIssue = () => onChange([...issues, { item: '', note: '', price: '' }]);
  const removeIssue = (idx: number) => onChange(issues.filter((_, i) => i !== idx));

  return (
    <div>
      <div className="space-y-2">
        {issues.map((issue, idx) => (
          <div key={idx} className="grid grid-cols-6 sm:grid-cols-12 gap-2 items-center">
            <input
              type="text"
              placeholder="Item (e.g. Screen, Keyboard)"
              value={issue.item}
              onChange={(e) => updateIssue(idx, { item: e.target.value })}
              onBlur={(e) => updateIssue(idx, { item: toTitleCase(e.target.value) })}
              disabled={disabled}
              className="col-span-3 px-3 py-2 border border-gray-300 rounded-md text-sm"
            />
            <input
              type="text"
              placeholder="Note"
              value={issue.note}
              onChange={(e) => updateIssue(idx, { note: e.target.value })}
              onBlur={(e) => updateIssue(idx, { note: toTitleCase(e.target.value) })}
              disabled={disabled}
              className="col-span-6 order-last sm:order-none px-3 py-2 border border-gray-300 rounded-md text-sm"
            />
            <input
              type="number"
              min="0"
              step="0.01"
              onWheel={(e) => e.currentTarget.blur()}
              placeholder="Price"
              value={issue.price}
              onChange={(e) => updateIssue(idx, { price: e.target.value === '' ? '' : parseFloat(e.target.value) })}
              disabled={disabled}
              className="col-span-2 px-3 py-2 border border-gray-300 rounded-md text-sm"
            />
            <button
              type="button"
              onClick={() => removeIssue(idx)}
              disabled={disabled}
              className="col-span-1 text-red-600 hover:text-red-800 text-sm"
              title="Remove issue"
            >
              ✕
            </button>
          </div>
        ))}
      </div>

      {issues.length === 0 && <p className="text-sm text-gray-500 mb-2">No issues recorded.</p>}

      <button
        type="button"
        onClick={addIssue}
        disabled={disabled}
        className="mt-3 text-sm text-primary hover:underline"
      >
        + Add Issue
      </button>
    </div>
  );
}
