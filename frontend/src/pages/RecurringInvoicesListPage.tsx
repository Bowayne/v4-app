import { useState } from 'react';
import { Layout } from '../components/Layout';
import { Button, TextField } from '../components/FormFields';
import { CustomerCombobox } from '../components/CustomerCombobox';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatDate, toTitleCase } from '../lib/format';

export function RecurringInvoicesListPage() {
  const [showForm, setShowForm] = useState(false);
  const [formError, setFormError] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [customerId, setCustomerId] = useState('');
  const [description, setDescription] = useState('');
  const [amount, setAmount] = useState('');
  const [dayOfMonth, setDayOfMonth] = useState('1');
  const [autoEmail, setAutoEmail] = useState(true);
  const [busyId, setBusyId] = useState<number | null>(null);

  const { data: customers } = useQuery<any[]>(() => apiClient.getCustomers({ per_page: 500 }));
  const { data: recurring, isLoading, error, refetch } = useQuery<any[]>(() => apiClient.getRecurringInvoices({ per_page: 200 }));

  const resetForm = () => {
    setCustomerId(''); setDescription(''); setAmount(''); setDayOfMonth('1'); setAutoEmail(true);
    setFormError(''); setShowForm(false);
  };

  const handleCreate = async () => {
    setFormError('');
    if (!customerId) { setFormError('Customer is required'); return; }
    if (!description.trim()) { setFormError('Description is required'); return; }
    const amt = parseFloat(amount);
    if (!amt || amt <= 0) { setFormError('Amount must be greater than zero'); return; }
    const day = parseInt(dayOfMonth, 10);
    if (!day || day < 1 || day > 31) { setFormError('Day of month must be between 1 and 31'); return; }

    setSubmitting(true);
    try {
      await apiClient.createRecurringInvoice({
        customer_id: customerId,
        description: toTitleCase(description.trim()),
        amount: amt,
        day_of_month: day,
        auto_email: autoEmail ? 1 : 0,
      });
      resetForm();
      refetch();
    } catch (err: any) {
      setFormError(err?.response?.data?.message || 'Failed to create recurring invoice');
    } finally {
      setSubmitting(false);
    }
  };

  const toggleStatus = async (r: any) => {
    setBusyId(r.id);
    try {
      await apiClient.updateRecurringInvoice(r.id, { status: r.status === 'active' ? 'paused' : 'active' });
      refetch();
    } finally {
      setBusyId(null);
    }
  };

  const handleDelete = async (r: any) => {
    if (!window.confirm(`Delete the recurring invoice "${r.description}" for ${r.customer_name}? This cannot be undone.`)) return;
    setBusyId(r.id);
    try {
      await apiClient.deleteRecurringInvoice(r.id);
      refetch();
    } finally {
      setBusyId(null);
    }
  };

  return (
    <Layout>
      <div className="space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Recurring Invoices</h1>
          <Button type="button" variant="primary" onClick={() => setShowForm((s) => !s)}>
            {showForm ? 'Cancel' : '+ New Recurring Invoice'}
          </Button>
        </div>
        <p className="text-sm text-gray-600 -mt-4">
          Automatically bills a customer the same amount every month. A cron job generates each invoice on its scheduled day and, if turned on, emails it straight away.
        </p>

        {showForm && (
          <div className="bg-white p-6 rounded-lg shadow space-y-4">
            <CustomerCombobox customers={customers || []} value={customerId} onChange={setCustomerId} disabled={submitting} />
            <TextField
              label="Description"
              name="description"
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              disabled={submitting}
              placeholder="e.g. Monthly Email Hosting"
            />
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <TextField
                label="Amount (R)"
                name="amount"
                type="number"
                value={amount}
                onChange={(e) => setAmount(e.target.value)}
                disabled={submitting}
              />
              <TextField
                label="Day of Month"
                name="day_of_month"
                type="number"
                value={dayOfMonth}
                onChange={(e) => setDayOfMonth(e.target.value)}
                disabled={submitting}
                placeholder="1-31"
              />
            </div>
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={autoEmail} onChange={(e) => setAutoEmail(e.target.checked)} disabled={submitting} />
              Automatically email the invoice to the customer when it's generated
            </label>
            {formError && <div className="p-3 bg-red-100 border border-red-400 text-red-700 rounded text-sm">{formError}</div>}
            <Button type="button" variant="primary" onClick={handleCreate} disabled={submitting}>
              {submitting ? 'Creating...' : 'Create Recurring Invoice'}
            </Button>
          </div>
        )}

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading recurring invoices...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : !recurring || recurring.length === 0 ? (
          <div className="text-center py-12 text-gray-600">No recurring invoices yet</div>
        ) : (
          <div className="grid gap-4">
            {recurring.map((r: any) => (
              <div key={r.id} className="bg-white p-6 rounded-lg shadow">
                <div className="grid grid-cols-2 sm:grid-cols-5 gap-4 items-center mb-3">
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Customer</p>
                    <p className="font-semibold">{r.customer_name}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Description</p>
                    <p className="font-semibold">{r.description}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Amount</p>
                    <p className="font-semibold">R {parseFloat(r.amount).toFixed(2)} / mo (day {r.day_of_month})</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Next Invoice</p>
                    <p className="font-semibold">{formatDate(r.next_run_date)}</p>
                    {r.last_run_date && <p className="text-xs text-gray-500">Last: {formatDate(r.last_run_date)}</p>}
                  </div>
                  <div className="text-right">
                    <p className="text-xs text-gray-600 uppercase">Status</p>
                    <p className={`font-semibold capitalize ${r.status === 'active' ? 'text-green-700' : 'text-gray-500'}`}>
                      {r.status}{!!r.auto_email && r.status === 'active' ? ' · Auto-Email On' : ''}
                    </p>
                  </div>
                </div>
                <div className="flex items-center gap-2 pt-3 border-t">
                  <button
                    onClick={() => toggleStatus(r)}
                    disabled={busyId === r.id}
                    className="text-xs px-3 py-1 bg-blue-100 text-blue-800 rounded hover:bg-blue-200"
                  >
                    {r.status === 'active' ? 'Pause' : 'Resume'}
                  </button>
                  <button
                    onClick={() => handleDelete(r)}
                    disabled={busyId === r.id}
                    className="text-xs px-3 py-1 bg-red-100 text-red-800 rounded hover:bg-red-200"
                  >
                    Delete
                  </button>
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    </Layout>
  );
}
