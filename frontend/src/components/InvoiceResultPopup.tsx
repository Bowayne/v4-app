import { useState } from 'react';
import { Modal } from './FormFields';
import { apiClient } from '../lib/api';
import { toTitleCase, formatCurrency } from '../lib/format';

const PAYMENT_METHODS = ['Cash', 'Card', 'EFT', 'Other'];

// Shown right after an invoice is created for a job (direct invoice, or converting an
// approved quote) -- CreateInvoicePage.tsx and QuotesListPage.tsx both open this. Two
// independent steps, each skippable on its own: Repair Status writes to the job's existing
// `result` field (Fixed/No-Fix/free text). Picking Fixed or No-Fix specifically -- not the
// free-text Other, which isn't a definitive outcome -- also advances job.status straight to
// Ready for Collection/Delivery (2026-08-13), overriding the 'invoiced' status
// TaskAutomation::markJobInvoiced() just set moments earlier when the invoice itself was
// created. Paid records a real payment (same effect as Record Payment) rather than just
// flipping a status flag, so it stays consistent with normal invoice accounting.
export function InvoiceResultPopup({
  invoice,
  onDone,
}: {
  invoice: { id: number | string; job_id: number | string; total_amount: number };
  onDone: () => void;
}) {
  const [step, setStep] = useState<'result' | 'payment' | null>('result');
  const [otherText, setOtherText] = useState('');
  const [showOtherInput, setShowOtherInput] = useState(false);
  const [paymentMethod, setPaymentMethod] = useState('Cash');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const saveResult = async (value: string, advanceStatus: boolean) => {
    setSaving(true);
    setError('');
    try {
      await apiClient.updateJob(invoice.job_id, {
        result: value,
        ...(advanceStatus ? { status: 'ready_for_collection' } : {}),
      });
      setStep('payment');
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save repair status');
    } finally {
      setSaving(false);
    }
  };

  const recordPaid = async () => {
    setSaving(true);
    setError('');
    try {
      await apiClient.createPayment({
        invoice_id: invoice.id,
        amount: invoice.total_amount,
        payment_method: paymentMethod,
        payment_date: new Date().toISOString().split('T')[0],
      });
      setStep(null);
      onDone();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to record payment');
    } finally {
      setSaving(false);
    }
  };

  if (!step) return null;

  return (
    <Modal isOpen title={step === 'result' ? 'Repair Result' : 'Payment'} onClose={onDone}>
      {error && <div className="mb-3 p-2 bg-red-100 border border-red-400 text-red-700 rounded text-sm">{error}</div>}

      {step === 'result' && !showOtherInput && (
        <div className="space-y-2">
          <p className="text-sm text-gray-600 mb-3">Was the item fixed?</p>
          <button
            type="button"
            disabled={saving}
            onClick={() => saveResult('fix', true)}
            className="w-full px-4 py-2.5 bg-green-100 text-green-800 font-semibold rounded-md hover:bg-green-200 disabled:opacity-50"
          >
            Fixed
          </button>
          <button
            type="button"
            disabled={saving}
            onClick={() => saveResult('no-fix', true)}
            className="w-full px-4 py-2.5 bg-red-100 text-red-800 font-semibold rounded-md hover:bg-red-200 disabled:opacity-50"
          >
            No-Fix
          </button>
          <button
            type="button"
            disabled={saving}
            onClick={() => setShowOtherInput(true)}
            className="w-full px-4 py-2.5 bg-gray-100 text-gray-700 font-semibold rounded-md hover:bg-gray-200 disabled:opacity-50"
          >
            Other, Please Specify...
          </button>
          <button type="button" onClick={() => setStep('payment')} className="w-full text-xs text-gray-400 hover:underline pt-1">
            Skip
          </button>
        </div>
      )}

      {step === 'result' && showOtherInput && (
        <div className="space-y-3">
          <input
            type="text"
            autoFocus
            value={otherText}
            onChange={(e) => setOtherText(e.target.value)}
            placeholder="Describe the repair status..."
            className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm"
          />
          <div className="flex gap-2">
            <button
              type="button"
              onClick={() => setShowOtherInput(false)}
              className="flex-1 px-4 py-2 bg-gray-100 text-gray-700 rounded-md hover:bg-gray-200"
            >
              Back
            </button>
            <button
              type="button"
              disabled={saving || !otherText.trim()}
              onClick={() => saveResult(toTitleCase(otherText.trim()), false)}
              className="flex-1 px-4 py-2 bg-primary text-white rounded-md disabled:opacity-50"
            >
              {saving ? 'Saving...' : 'Save'}
            </button>
          </div>
        </div>
      )}

      {step === 'payment' && (
        <div className="space-y-3">
          <p className="text-sm text-gray-600">
            Invoice total: <span className="font-semibold">{formatCurrency(invoice.total_amount)}</span>
          </p>
          <div className="flex gap-2">
            <select
              value={paymentMethod}
              onChange={(e) => setPaymentMethod(e.target.value)}
              className="flex-1 px-3 py-2 border border-gray-300 rounded-md text-sm"
              disabled={saving}
            >
              {PAYMENT_METHODS.map((m) => <option key={m} value={m}>{m}</option>)}
            </select>
            <button
              type="button"
              disabled={saving}
              onClick={recordPaid}
              className="px-4 py-2 bg-green-600 text-white font-semibold rounded-md hover:bg-green-700 disabled:opacity-50"
            >
              {saving ? 'Recording...' : 'Paid'}
            </button>
          </div>
          <button
            type="button"
            disabled={saving}
            onClick={() => { setStep(null); onDone(); }}
            className="w-full px-4 py-2.5 bg-gray-100 text-gray-700 font-semibold rounded-md hover:bg-gray-200 disabled:opacity-50"
          >
            Unpaid
          </button>
        </div>
      )}
    </Modal>
  );
}
