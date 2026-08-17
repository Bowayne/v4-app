import { useState } from 'react';
import { apiClient } from '../lib/api';

interface OwnerInfoToggleProps {
  customerId: number | string;
  ownerCustomerId: number | string | null | undefined;
  ownerName: string | null | undefined;
  branchName: string | null | undefined;
  initialValue: boolean;
}

// Shown on invoice/quote/job-card edit screens only when the loaded customer is a branch
// (has owner_customer_id set). Lets staff swap the document's displayed identity between the
// branch's own info and its owner account's info, and optionally propagate the same choice to
// the owner's other branches in one click.
export function OwnerInfoToggle({ customerId, ownerCustomerId, ownerName, branchName, initialValue }: OwnerInfoToggleProps) {
  const [useOwnerInfo, setUseOwnerInfo] = useState(initialValue);
  const [saving, setSaving] = useState(false);
  const [applying, setApplying] = useState(false);
  const [appliedMsg, setAppliedMsg] = useState('');

  if (!ownerCustomerId) return null;

  const handleToggle = async () => {
    const next = !useOwnerInfo;
    setUseOwnerInfo(next);
    setSaving(true);
    setAppliedMsg('');
    try {
      await apiClient.updateCustomer(customerId, { use_owner_info_on_documents: next ? 1 : 0 });
    } catch {
      setUseOwnerInfo(!next);
    } finally {
      setSaving(false);
    }
  };

  const handleApplyToBranches = async () => {
    setApplying(true);
    setAppliedMsg('');
    try {
      const res: any = await apiClient.applyOwnerPreferenceToBranches(customerId);
      const count = res?.data?.data?.updated_count ?? 0;
      setAppliedMsg(`Applied to ${count} other branch${count === 1 ? '' : 'es'}.`);
    } catch {
      setAppliedMsg('Failed to apply to other branches.');
    } finally {
      setApplying(false);
    }
  };

  return (
    <div className="mt-3 p-3 rounded border border-gray-200 bg-gray-50 text-sm">
      <label className="flex items-center gap-2 cursor-pointer">
        <input type="checkbox" checked={useOwnerInfo} disabled={saving} onChange={handleToggle} />
        <span>
          Show <strong>{ownerName || 'Owner'}</strong>'s Info On This Document Instead Of{' '}
          <strong>{branchName || 'This Branch'}</strong>'s
        </span>
      </label>
      <div className="mt-2 flex items-center gap-2">
        <button
          type="button"
          onClick={handleApplyToBranches}
          disabled={applying}
          className="text-blue-600 hover:underline disabled:opacity-50"
        >
          {applying ? 'Applying…' : `Apply To All Of ${ownerName || 'Owner'}'s Branches`}
        </button>
        {appliedMsg && <span className="text-gray-500">{appliedMsg}</span>}
      </div>
    </div>
  );
}
