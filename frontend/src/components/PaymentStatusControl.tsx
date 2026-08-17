import { useState } from 'react';
import { apiClient } from '../lib/api';
import { formatCurrency } from '../lib/format';

const todayStr = () => new Date().toISOString().split('T')[0];

const PAYMENT_METHODS = [
  { value: 'cash', label: 'Cash' },
  { value: 'card', label: 'Card' },
  { value: 'eft', label: 'Bank Transfer (EFT)' },
  { value: 'cheque', label: 'Cheque' },
  { value: 'credit-note', label: 'Credit Note' },
];

interface Props {
  invoiceId: number;
  status: string;
  amountRemaining: number;
  dueDate?: string | null;
  onChanged: () => void;
  // Row card stops propagation on this control's own click already; clicking inside the open
  // panel must too, or it opens the invoice edit page underneath (see InvoicesListPage/JobsListPage
  // row onClick).
  stopPropagation?: (e: React.MouseEvent) => void;
}

export function PaymentStatusControl({ invoiceId, status, amountRemaining, dueDate, onChanged, stopPropagation }: Props) {
  const [open, setOpen] = useState(false);
  const [date, setDate] = useState('');
  const [method, setMethod] = useState('cash');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  if (status === 'void') {
    return <span className="text-xs font-semibold text-red-700">Void</span>;
  }

  const isPaid = status === 'paid';
  const label = isPaid ? 'Paid' : status === 'partial' ? 'Partial' : 'Unpaid';
  const color = isPaid ? 'bg-green-100 text-green-800' : status === 'partial' ? 'bg-orange-100 text-orange-800' : 'bg-blue-100 text-blue-800';

  const openPanel = (e: React.MouseEvent) => {
    e.stopPropagation();
    stopPropagation?.(e);
    setError('');
    setDate(dueDate || todayStr());
    setMethod('cash');
    setOpen(true);
  };

  const closePanel = (e: React.MouseEvent) => {
    e.stopPropagation();
    stopPropagation?.(e);
    setOpen(false);
  };

  const confirmMarkPaid = async (e: React.MouseEvent) => {
    e.stopPropagation();
    setBusy(true);
    setError('');
    try {
      const result = await apiClient.createPayment({
        invoice_id: invoiceId,
        amount: amountRemaining,
        payment_date: date,
        payment_method: method,
      });
      const creditIssued = result.data?.data?.credit_issued;
      if (creditIssued) {
        window.alert(`Payment exceeded the balance due. ${formatCurrency(creditIssued)} was added as customer credit.`);
      }
      setOpen(false);
      onChanged();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to record payment');
    } finally {
      setBusy(false);
    }
  };

  const confirmUnmarkPaid = async (e: React.MouseEvent) => {
    e.stopPropagation();
    if (!window.confirm('Revert this invoice back to Unpaid? This removes the recorded payment.')) return;
    setBusy(true);
    setError('');
    try {
      await apiClient.unmarkPaidInvoice(invoiceId);
      setOpen(false);
      onChanged();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to revert payment');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="relative" onClick={(e) => { e.stopPropagation(); stopPropagation?.(e); }}>
      <p className="text-xs text-gray-600 uppercase">Payment</p>
      <button
        type="button"
        onClick={openPanel}
        className={`px-3 py-1 rounded-full text-sm font-semibold ${color} hover:opacity-80`}
      >
        {label}
      </button>

      {open && (
        <div
          className="absolute z-10 mt-1 w-64 p-3 bg-white border border-gray-300 rounded-lg shadow-lg"
          onClick={(e) => { e.stopPropagation(); stopPropagation?.(e); }}
        >
          {isPaid ? (
            <>
              <p className="text-sm text-gray-700 mb-3">This invoice is marked Paid.</p>
              <div className="flex gap-2">
                <button
                  type="button"
                  disabled={busy}
                  onClick={confirmUnmarkPaid}
                  className="flex-1 text-xs px-3 py-1.5 bg-red-100 text-red-800 rounded hover:bg-red-200"
                >
                  {busy ? 'Saving...' : 'Revert to Unpaid'}
                </button>
                <button type="button" disabled={busy} onClick={closePanel} className="text-xs px-3 py-1.5 bg-gray-100 hover:bg-gray-200 rounded">
                  Close
                </button>
              </div>
            </>
          ) : (
            <>
              <label className="block text-xs font-medium text-gray-700 mb-1">Payment Date</label>
              <input
                type="date"
                value={date}
                onChange={(e) => setDate(e.target.value)}
                disabled={busy}
                className="w-full mb-2 px-2 py-1.5 border border-gray-300 rounded text-sm"
              />
              <label className="block text-xs font-medium text-gray-700 mb-1">Paid Via</label>
              <select
                value={method}
                onChange={(e) => setMethod(e.target.value)}
                disabled={busy}
                className="w-full mb-2 px-2 py-1.5 border border-gray-300 rounded text-sm"
              >
                {PAYMENT_METHODS.map((m) => (
                  <option key={m.value} value={m.value}>{m.label}</option>
                ))}
              </select>
              <p className="text-xs text-gray-600 mb-2">Marking {formatCurrency(amountRemaining)} as paid</p>
              <div className="flex gap-2">
                <button
                  type="button"
                  disabled={busy}
                  onClick={confirmMarkPaid}
                  className="flex-1 text-xs px-3 py-1.5 bg-green-600 text-white rounded hover:bg-green-700"
                >
                  {busy ? 'Saving...' : 'Confirm Paid'}
                </button>
                <button type="button" disabled={busy} onClick={closePanel} className="text-xs px-3 py-1.5 bg-gray-100 hover:bg-gray-200 rounded">
                  Cancel
                </button>
              </div>
            </>
          )}
          {error && <p className="text-xs text-red-700 mt-2">{error}</p>}
        </div>
      )}
    </div>
  );
}
