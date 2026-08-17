import { useState } from 'react';
import { Button } from './FormFields';
import { toTitleCase } from '../lib/format';

export const EXTRA_OPTIONS = ['Charger', 'No Charger', 'Power Cord', 'Controller', 'DVD', 'Power Supply'];
export const DEVICE_TYPE_OPTIONS = ['Laptop', 'Computer PC', 'Console', 'Controller', 'Monitor', 'TV', 'Phone'];

export interface ExtraItem {
  item: string;
  qty?: number;
}

interface ExtrasEditorProps {
  extras: ExtraItem[];
  onChange: (extras: ExtraItem[]) => void;
  disabled?: boolean;
}

// Reusable "add from a preset list, or type your own, with an optional quantity" picker for
// items included with a device at intake (charger, DVDs, etc.) -- used on both the New Job
// Intake form and the Job Details page (so extras can be corrected/added after intake too).
export function ExtrasEditor({ extras, onChange, disabled }: ExtrasEditorProps) {
  const [pick, setPick] = useState('');
  const [otherText, setOtherText] = useState('');
  const [dvdQty, setDvdQty] = useState('1');

  const add = () => {
    if (!pick) return;
    if (pick === 'Other') {
      const text = toTitleCase(otherText.trim());
      if (!text) return;
      onChange([...extras, { item: text }]);
      setOtherText('');
    } else if (pick === 'DVD') {
      const qty = parseInt(dvdQty, 10) || 1;
      onChange([...extras, { item: 'DVD', qty }]);
      setDvdQty('1');
    } else {
      onChange([...extras, { item: pick }]);
    }
    setPick('');
  };

  const remove = (idx: number) => {
    onChange(extras.filter((_, i) => i !== idx));
  };

  return (
    <div className="mb-4">
      <label className="block text-sm font-medium text-gray-700 mb-1">Extras Included</label>
      <div className="flex gap-2 mb-2">
        <select
          value={pick}
          onChange={(e) => setPick(e.target.value)}
          disabled={disabled}
          className="flex-1 px-3 py-2 border border-gray-300 rounded-md text-sm focus:outline-none focus:ring-1 focus:ring-primary"
        >
          <option value="">-- Select Extra --</option>
          {EXTRA_OPTIONS.map((o) => (
            <option key={o} value={o}>{o}</option>
          ))}
          <option value="Other">Other...</option>
        </select>
        {pick === 'DVD' && (
          <input
            type="number"
            min={1}
            onWheel={(e) => e.currentTarget.blur()}
            value={dvdQty}
            onChange={(e) => setDvdQty(e.target.value)}
            placeholder="Qty"
            className="w-20 px-3 py-2 border border-gray-300 rounded-md text-sm"
          />
        )}
        {pick === 'Other' && (
          <input
            type="text"
            value={otherText}
            onChange={(e) => setOtherText(e.target.value)}
            placeholder="Describe extra..."
            className="flex-1 px-3 py-2 border border-gray-300 rounded-md text-sm"
          />
        )}
        <Button type="button" variant="secondary" onClick={add} disabled={disabled}>Add</Button>
      </div>
      {extras.length > 0 && (
        <div className="flex flex-wrap gap-2">
          {extras.map((e, idx) => (
            <span key={idx} className="inline-flex items-center gap-1 px-2 py-1 bg-gray-100 border rounded text-sm">
              {e.item}{e.qty ? ` x${e.qty}` : ''}
              <button type="button" onClick={() => remove(idx)} disabled={disabled} className="text-gray-500 hover:text-red-600">×</button>
            </span>
          ))}
        </div>
      )}
    </div>
  );
}
