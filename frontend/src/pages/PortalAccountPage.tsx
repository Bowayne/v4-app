import { useEffect, useState } from 'react';
import { PortalLayout } from '../components/PortalLayout';
import { TextField, Button } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

// Self-service edit of the account's own contact/company details. Every change here
// notifies staff by email (see PortalController::updateAccount()) rather than requiring
// approval -- and the previous values are kept in the audit trail, so staff can restore
// a mistaken edit from the Customer Detail page in the staff app.
export function PortalAccountPage() {
  const { data: account, isLoading, error: accountError, refetch } = useQuery<any>(() => apiClient.getPortalAccount());

  const [form, setForm] = useState({
    vat_number: '', company_registration_number: '', phone: '', billing_address: '', delivery_address: '',
  });
  const [saving, setSaving] = useState(false);
  const [savedMsg, setSavedMsg] = useState('');
  const [error, setError] = useState('');

  const [newEmail, setNewEmail] = useState('');
  const [emailBusy, setEmailBusy] = useState(false);

  useEffect(() => {
    if (!account) return;
    setForm({
      vat_number: account.vat_number || '',
      company_registration_number: account.company_registration_number || '',
      phone: account.phone || '',
      billing_address: account.billing_address || '',
      delivery_address: account.delivery_address || '',
    });
  }, [account]);

  const handleSave = async () => {
    setSaving(true);
    setError('');
    setSavedMsg('');
    try {
      await apiClient.updatePortalAccount(form);
      setSavedMsg('Saved -- our team has been notified of the change.');
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  };

  const handleAddEmail = async () => {
    if (!newEmail.trim()) return;
    setEmailBusy(true);
    setError('');
    try {
      await apiClient.addPortalAccountEmail({ email: newEmail.trim() });
      setNewEmail('');
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to add email');
    } finally {
      setEmailBusy(false);
    }
  };

  const handleToggleEmail = async (emailId: number, isActive: boolean) => {
    setEmailBusy(true);
    setError('');
    try {
      await apiClient.togglePortalAccountEmail(emailId, isActive);
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to update email preference');
    } finally {
      setEmailBusy(false);
    }
  };

  if (isLoading) return <PortalLayout><p className="text-gray-600">Loading...</p></PortalLayout>;

  return (
    <PortalLayout>
      <h1 className="text-2xl font-bold mb-6">Account Details</h1>

      {accountError && (
        <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{accountError}</div>
      )}

      {error && <div className="mb-4 p-3 bg-red-100 border border-red-400 text-red-700 rounded text-sm">{error}</div>}

      <div className="bg-white p-6 rounded-lg shadow mb-6">
        <p className="text-sm text-gray-600 mb-4">
          <span className="font-semibold text-gray-800">{account?.name}</span> -- name and account number can only be changed by Burn Computers staff.
        </p>
        <TextField label="Phone / Cell" value={form.phone} onChange={(e) => setForm((f) => ({ ...f, phone: e.target.value }))} disabled={saving} />
        <TextField label="VAT Number" value={form.vat_number} onChange={(e) => setForm((f) => ({ ...f, vat_number: e.target.value }))} disabled={saving} />
        <TextField
          label="Company Registration Number"
          value={form.company_registration_number}
          onChange={(e) => setForm((f) => ({ ...f, company_registration_number: e.target.value }))}
          disabled={saving}
        />
        <TextField
          label="Billing Address"
          titleCase
          value={form.billing_address}
          onChange={(e) => setForm((f) => ({ ...f, billing_address: e.target.value }))}
          disabled={saving}
        />
        <TextField
          label="Delivery Address"
          titleCase
          value={form.delivery_address}
          onChange={(e) => setForm((f) => ({ ...f, delivery_address: e.target.value }))}
          disabled={saving}
        />
        <div className="flex items-center gap-3">
          <Button type="button" variant="primary" onClick={handleSave} disabled={saving}>
            {saving ? 'Saving...' : 'Save Changes'}
          </Button>
          {savedMsg && <span className="text-sm text-green-600">{savedMsg}</span>}
        </div>
      </div>

      <div className="bg-white p-6 rounded-lg shadow">
        <h2 className="text-lg font-semibold mb-3">Email Addresses</h2>
        <div className="space-y-2 mb-4">
          {(account?.emails || []).map((e: any) => (
            <div key={e.id} className="flex items-center justify-between p-2 border rounded">
              <span className={e.is_active ? '' : 'text-gray-400 line-through'}>{e.email}</span>
              <button
                type="button"
                onClick={() => handleToggleEmail(e.id, !e.is_active)}
                disabled={emailBusy}
                className="text-xs text-primary hover:underline disabled:opacity-50"
              >
                {e.is_active ? 'Deactivate' : 'Reactivate'}
              </button>
            </div>
          ))}
          {(!account?.emails || account.emails.length === 0) && <p className="text-sm text-gray-500">No emails on file.</p>}
        </div>
        <div className="flex gap-2">
          <input
            type="email"
            value={newEmail}
            onChange={(e) => setNewEmail(e.target.value)}
            placeholder="Add an email address..."
            disabled={emailBusy}
            className="flex-1 px-3 py-2 border border-gray-300 rounded-md text-sm"
          />
          <Button type="button" variant="secondary" onClick={handleAddEmail} disabled={emailBusy || !newEmail.trim()}>
            Add
          </Button>
        </div>
      </div>
    </PortalLayout>
  );
}
