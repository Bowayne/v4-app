import { useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button, TextField, SelectField } from '../components/FormFields';
import { CustomerCombobox } from '../components/CustomerCombobox';
import { DocumentsSection } from '../components/DocumentsSection';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, formatDate, toTitleCase } from '../lib/format';

function PortalStaffSection({ customerId }: { customerId: string }) {
  const { data: staff, refetch } = useQuery<any[]>(() => apiClient.getCustomerStaff(customerId), [customerId]);
  const [editValues, setEditValues] = useState<Record<number, { name: string; pin: string; is_admin: boolean }>>({});
  const [newName, setNewName] = useState('');
  const [newPin, setNewPin] = useState('');
  const [newIsAdmin, setNewIsAdmin] = useState(true);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const startEdit = (s: any) => setEditValues((prev) => ({ ...prev, [s.id]: { name: s.name, pin: s.pin || '', is_admin: s.is_admin !== undefined ? !!s.is_admin : true } }));
  const cancelEdit = (id: number) => setEditValues((prev) => { const next = { ...prev }; delete next[id]; return next; });

  const saveEdit = async (id: number) => {
    const values = editValues[id];
    if (!values) return;
    setBusy(true); setError('');
    try {
      await apiClient.updateCustomerStaff(customerId, id, values);
      cancelEdit(id);
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to update staff');
    } finally {
      setBusy(false);
    }
  };

  const handleDelete = async (id: number) => {
    setBusy(true); setError('');
    try {
      await apiClient.deleteCustomerStaff(customerId, id);
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to remove staff');
    } finally {
      setBusy(false);
    }
  };

  const handleAdd = async () => {
    if (!newName.trim()) return;
    setBusy(true); setError('');
    try {
      await apiClient.addCustomerStaff(customerId, { name: newName.trim(), pin: newPin.trim() || undefined, is_admin: newIsAdmin });
      setNewName(''); setNewPin(''); setNewIsAdmin(true);
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to add staff');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="mt-6 pt-4 border-t">
      <h3 className="text-sm font-semibold uppercase text-gray-600 mb-2">Portal Staff (Approval PINs & Permissions)</h3>
      <p className="text-xs text-gray-500 mb-3">
        Named approvers this customer can select from the portal. Staff marked as <strong>Admin</strong> automatically have access to the Quotes & Invoices tabs in the portal.
      </p>
      {error && <p className="text-sm text-red-600 mb-2">{error}</p>}

      <div className="space-y-2 mb-3">
        {(staff || []).map((s: any) => {
          const editing = editValues[s.id];
          return (
            <div key={s.id} className="flex items-center gap-2 text-sm bg-gray-50 p-2 rounded">
              {editing ? (
                <>
                  <input
                    type="text"
                    value={editing.name}
                    onChange={(e) => setEditValues((prev) => ({ ...prev, [s.id]: { ...editing, name: e.target.value } }))}
                    onBlur={(e) => setEditValues((prev) => ({ ...prev, [s.id]: { ...prev[s.id], name: toTitleCase(e.target.value) } }))}
                    className="flex-1 px-2 py-1 border border-gray-300 rounded text-sm"
                    disabled={busy}
                  />
                  <input
                    type="text"
                    value={editing.pin}
                    onChange={(e) => setEditValues((prev) => ({ ...prev, [s.id]: { ...editing, pin: e.target.value } }))}
                    placeholder="PIN"
                    className="w-24 px-2 py-1 border border-gray-300 rounded text-sm"
                    disabled={busy}
                  />
                  <label className="flex items-center gap-1 text-xs cursor-pointer select-none">
                    <input
                      type="checkbox"
                      checked={editing.is_admin}
                      onChange={(e) => setEditValues((prev) => ({ ...prev, [s.id]: { ...editing, is_admin: e.target.checked } }))}
                      className="rounded"
                    />
                    <span>Admin</span>
                  </label>
                  <Button type="button" variant="primary" className="text-xs px-2 py-1" onClick={() => saveEdit(s.id)} disabled={busy}>Save</Button>
                  <Button type="button" variant="secondary" className="text-xs px-2 py-1" onClick={() => cancelEdit(s.id)} disabled={busy}>Cancel</Button>
                </>
              ) : (
                <>
                  <span className="flex-1 font-medium flex items-center gap-2">
                    {s.name}
                    {s.is_admin ? (
                      <span className="text-[10px] font-bold bg-teal-100 text-teal-800 px-1.5 py-0.5 rounded border border-teal-200 uppercase">Admin</span>
                    ) : (
                      <span className="text-[10px] text-gray-500 bg-gray-200 px-1.5 py-0.5 rounded">Standard</span>
                    )}
                  </span>
                  <span className="font-mono text-gray-700">{s.pin || <span className="text-orange-600">no PIN set</span>}</span>
                  <Button type="button" variant="secondary" className="text-xs px-2 py-1" onClick={() => startEdit(s)}>Edit</Button>
                  {s.name !== 'HR' && (
                    <Button type="button" variant="danger" className="text-xs px-2 py-1" onClick={() => handleDelete(s.id)} disabled={busy}>Remove</Button>
                  )}
                </>
              )}
            </div>
          );
        })}
        {(!staff || staff.length === 0) && <p className="text-sm text-gray-500">No staff added yet</p>}
      </div>

      <div className="flex items-center gap-2">
        <input
          type="text"
          value={newName}
          onChange={(e) => setNewName(e.target.value)}
          onBlur={(e) => setNewName(toTitleCase(e.target.value))}
          placeholder="New staff name"
          className="flex-1 px-3 py-1.5 border border-gray-300 rounded text-sm"
          disabled={busy}
        />
        <input
          type="text"
          value={newPin}
          onChange={(e) => setNewPin(e.target.value)}
          placeholder="PIN (e.g. 1234)"
          className="w-32 px-3 py-1.5 border border-gray-300 rounded text-sm font-mono"
          disabled={busy}
        />
        <label className="flex items-center gap-1 text-xs cursor-pointer select-none">
          <input
            type="checkbox"
            checked={newIsAdmin}
            onChange={(e) => setNewIsAdmin(e.target.checked)}
            className="rounded"
          />
          <span>Admin</span>
        </label>
        <Button type="button" variant="primary" className="text-sm px-3 py-1.5" onClick={handleAdd} disabled={busy || !newName.trim()}>
          Add Staff
        </Button>
      </div>
    </div>
  );
}

// Client-portal login (username/password) for this customer -- separate from the PIN
// approvers above, this is the actual account used to sign into the portal.
function PortalLoginSection({ customerId }: { customerId: string }) {
  const { data, refetch } = useQuery<any>(() => apiClient.getPortalLogin(customerId), [customerId]);
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [savedMsg, setSavedMsg] = useState('');

  const hasAccount = !!data?.has_account;

  const handleSave = async () => {
    setBusy(true); setError(''); setSavedMsg('');
    try {
      await apiClient.updatePortalLogin(customerId, {
        username: username.trim() || undefined,
        password: password.trim() || undefined,
      });
      setPassword('');
      setSavedMsg(hasAccount ? 'Updated.' : 'Portal login created.');
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save portal login');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="mt-6 pt-4 border-t">
      <h3 className="text-sm font-semibold uppercase text-gray-600 mb-2">Client Portal Login</h3>
      {error && <p className="text-sm text-red-600 mb-2">{error}</p>}
      {hasAccount ? (
        <p className="text-sm text-gray-700 mb-2">
          Current username: <span className="font-mono font-semibold">{data.account.username}</span>
          {' · '}Current password:{' '}
          <span className={`font-mono font-semibold ${!data.account.portal_password_plain ? 'text-orange-500 italic' : ''}`}>
            {data.account.portal_password_plain || '(hidden -- set before this feature; update to reveal)'}
          </span>
        </p>
      ) : (
        <p className="text-xs text-gray-500 mb-2">No portal login exists yet for this customer.</p>
      )}
      <div className="flex gap-2 items-center">
        <input
          type="text"
          value={username}
          onChange={(e) => setUsername(e.target.value)}
          placeholder={hasAccount ? 'New username (leave blank to keep)' : 'Username'}
          className="flex-1 px-3 py-2 border border-gray-300 rounded-md text-sm"
          disabled={busy}
        />
        <input
          type="text"
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          placeholder={hasAccount ? 'New password (leave blank to keep)' : 'Password'}
          className="flex-1 px-3 py-2 border border-gray-300 rounded-md text-sm"
          disabled={busy}
        />
        <Button type="button" variant="secondary" onClick={handleSave} disabled={busy}>
          {hasAccount ? 'Update' : 'Create Login'}
        </Button>
      </div>
      {savedMsg && <p className="text-sm text-green-600 mt-2">{savedMsg}</p>}
    </div>
  );
}

const HISTORY_FIELD_LABELS: Record<string, string> = {
  vat_number: 'VAT Number', company_registration_number: 'Company Registration Number',
  phone: 'Phone', billing_address: 'Billing Address', delivery_address: 'Delivery Address',
  name: 'Name', account_number: 'Account Number', city: 'City', postal_code: 'Postal Code',
  country: 'Country', notes: 'Notes',
};

// Every Customer edit (staff or via the client portal) is restorable from here -- old_values
// is the full pre-change row (see AuditLogger), diffed against new_values to show just what
// changed.
function CustomerHistorySection({ customerId }: { customerId: string }) {
  const { data: history, isLoading, refetch } = useQuery<any[]>(() => apiClient.getCustomerHistory(customerId), [customerId]);
  const [restoringId, setRestoringId] = useState<number | null>(null);

  const handleRestore = async (entryId: number) => {
    if (!window.confirm('Restore the values from before this change?')) return;
    setRestoringId(entryId);
    try {
      await apiClient.restoreCustomerHistory(customerId, entryId);
      refetch();
    } finally {
      setRestoringId(null);
    }
  };

  const changedFields = (entry: any): string[] => {
    if (!entry.new_values || typeof entry.new_values !== 'object') return [];
    return Object.keys(entry.new_values).filter((k) => HISTORY_FIELD_LABELS[k]);
  };

  return (
    <div className="bg-white p-6 rounded-lg shadow">
      <h2 className="text-lg font-bold mb-4">Edit History</h2>
      {isLoading ? (
        <p className="text-sm text-gray-500">Loading...</p>
      ) : !history || history.length === 0 ? (
        <p className="text-sm text-gray-500">No changes recorded yet.</p>
      ) : (
        <div className="space-y-3">
          {history.map((entry: any) => {
            const fields = changedFields(entry);
            if (entry.action !== 'UPDATE' && entry.action !== 'RESTORE') return null;
            return (
              <div key={entry.id} className="text-sm border rounded p-3">
                <div className="flex items-center justify-between mb-1">
                  <span className="text-gray-600">
                    {formatDate(entry.timestamp)} &middot; {entry.changed_by_name || 'Unknown'}
                    {entry.action === 'RESTORE' && <span className="ml-2 text-xs uppercase text-amber-700">Restored</span>}
                  </span>
                  {entry.old_values && (
                    <button
                      type="button"
                      onClick={() => handleRestore(entry.id)}
                      disabled={restoringId === entry.id}
                      className="text-xs text-primary hover:underline disabled:opacity-50"
                    >
                      {restoringId === entry.id ? 'Restoring...' : 'Restore previous values'}
                    </button>
                  )}
                </div>
                {fields.length > 0 && (
                  <ul className="text-xs text-gray-700 list-disc list-inside">
                    {fields.map((f) => (
                      <li key={f}>
                        <span className="font-medium">{HISTORY_FIELD_LABELS[f]}:</span>{' '}
                        <span className="text-gray-500 line-through">{entry.old_values?.[f] || '(empty)'}</span>{' '}
                        &rarr; <span>{entry.new_values?.[f] || '(empty)'}</span>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}

export function CustomerDetailPage() {
  const { customerId } = useParams<{ customerId: string }>();
  const navigate = useNavigate();
  const [newEmail, setNewEmail] = useState('');
  const [emailError, setEmailError] = useState('');
  const [editing, setEditing] = useState(false);
  const [editValues, setEditValues] = useState<any>(null);

  const { data: customer, isLoading, refetch } = useQuery<any>(
    () => apiClient.getCustomer(customerId!),
    [customerId]
  );
  const { data: credits } = useQuery<any[]>(() => apiClient.getCustomerCredits(customerId!), [customerId]);
  // customer_id filters server-side for all three (jobs/quotes matched invoices' 2026-08-11 fix
  // on 2026-08-24, when this page relied on fetching the company-wide list and filtering
  // client-side, which would've silently dropped this customer's own records at scale -- and,
  // since the general jobs/quotes lists now exclude the demo "Test Customer" account by
  // default, would've shown that customer's own detail page as having zero jobs/quotes).
  const { data: jobs } = useQuery<any[]>(() => apiClient.getJobs({ customer_id: customerId, show_all: '1', per_page: 200 }), [customerId]);
  const { data: quotes } = useQuery<any[]>(() => apiClient.getQuotes({ customer_id: customerId, per_page: 200 }), [customerId]);
  const { data: invoices } = useQuery<any[]>(() => apiClient.getInvoices({ customer_id: customerId, per_page: 200 }), [customerId]);
  const { data: priceLists } = useQuery<any[]>(() => apiClient.getPriceLists());
  const { data: allCustomers } = useQuery<any[]>(() => apiClient.getCustomers({ per_page: 500 }));

  const customerJobs = (jobs || []).filter((j: any) => String(j.customer_id) === customerId);
  const customerQuotes = (quotes || []).filter((q: any) => String(q.customer_id) === customerId);
  const customerInvoices = (invoices || []).filter((i: any) => String(i.customer_id) === customerId);

  const startEdit = () => {
    setEditValues({
      name: customer.name || '',
      customer_type: customer.customer_type || 'individual',
      account_number: customer.account_number || '',
      phone: customer.phone || '',
      billing_address: customer.billing_address || '',
      delivery_address: customer.delivery_address || '',
      city: customer.city || '',
      postal_code: customer.postal_code || '',
      country: customer.country || 'South Africa',
      vat_number: customer.vat_number || '',
      company_registration_number: customer.company_registration_number || '',
      notes: customer.notes || '',
      price_list_id: customer.price_list_id || '',
      owner_customer_id: customer.owner_customer_id || '',
    });
    setEditing(true);
  };

  const saveEdit = async () => {
    await apiClient.updateCustomer(customerId!, {
      ...editValues,
      name: toTitleCase(editValues.name),
      price_list_id: editValues.price_list_id || null,
      owner_customer_id: editValues.owner_customer_id || null,
    });
    setEditing(false);
    refetch();
  };

  const handleResetPriceListToOwner = async () => {
    if (!customer.owner) return;
    await apiClient.updateCustomer(customerId!, {
      price_list_id: customer.owner.price_list_id || null,
      price_list_manually_set: 0,
    });
    refetch();
  };

  const handleAddEmail = async () => {
    setEmailError('');
    if (!newEmail.trim()) return;
    try {
      await apiClient.addCustomerEmail(customerId!, { email: newEmail.trim() });
      setNewEmail('');
      refetch();
    } catch (err: any) {
      setEmailError(err?.response?.data?.message || 'Failed to add email');
    }
  };

  const handleToggleEmail = async (emailId: number, isActive: boolean) => {
    await apiClient.toggleCustomerEmail(customerId!, emailId, !isActive);
    refetch();
  };

  if (isLoading || !customer) return <Layout><div>Loading...</div></Layout>;

  return (
    <Layout>
      <div className="max-w-5xl mx-auto space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">{customer.name}</h1>
          <div className="flex flex-wrap gap-2">
            <Button type="button" variant="secondary" onClick={() => navigate(`/customers/${customerId}/statement`)}>
              View Statement
            </Button>
            <Button type="button" variant="secondary" onClick={() => navigate(-1)}>
              Back to Customers
            </Button>
          </div>
        </div>

        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
          {/* Customer Info */}
          <div className="lg:col-span-2 bg-white p-6 rounded-lg shadow">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">Customer Info</h2>
              {!editing && (
                <Button type="button" variant="secondary" className="text-xs px-3 py-1" onClick={startEdit}>
                  Edit
                </Button>
              )}
            </div>

            {editing ? (
              <div>
                <TextField label="Name" titleCase value={editValues.name} onChange={(e) => setEditValues((s: any) => ({ ...s, name: e.target.value }))} />
                <SelectField label="Customer Type" value={editValues.customer_type} onChange={(e) => setEditValues((s: any) => ({ ...s, customer_type: e.target.value }))}>
                  <option value="individual">Individual</option>
                  <option value="company">Company</option>
                </SelectField>
                <TextField label="Account Number" value={editValues.account_number} onChange={(e) => setEditValues((s: any) => ({ ...s, account_number: e.target.value }))} />
                <TextField label="Phone" value={editValues.phone} onChange={(e) => setEditValues((s: any) => ({ ...s, phone: e.target.value }))} />
                <TextField label="Billing Address" titleCase value={editValues.billing_address} onChange={(e) => setEditValues((s: any) => ({ ...s, billing_address: e.target.value }))} />
                <TextField label="Delivery Address" titleCase value={editValues.delivery_address} onChange={(e) => setEditValues((s: any) => ({ ...s, delivery_address: e.target.value }))} />
                <TextField label="City" titleCase value={editValues.city} onChange={(e) => setEditValues((s: any) => ({ ...s, city: e.target.value }))} />
                <TextField label="Postal Code" value={editValues.postal_code} onChange={(e) => setEditValues((s: any) => ({ ...s, postal_code: e.target.value }))} />
                <TextField label="Country" titleCase value={editValues.country} onChange={(e) => setEditValues((s: any) => ({ ...s, country: e.target.value }))} />
                <SelectField
                  label="Price List"
                  value={editValues.price_list_id}
                  onChange={(e) => setEditValues((s: any) => ({ ...s, price_list_id: e.target.value }))}
                >
                  <option value="">Default</option>
                  {(priceLists || []).filter((p: any) => !p.is_default).map((p: any) => (
                    <option key={p.id} value={p.id}>{p.name}</option>
                  ))}
                </SelectField>
                <CustomerCombobox
                  label="Owner Account (Billed Via -- Leave Blank If Not A Branch)"
                  customers={(allCustomers || []).filter((c: any) => String(c.id) !== customerId)}
                  value={String(editValues.owner_customer_id || '')}
                  onChange={(id) => setEditValues((s: any) => ({ ...s, owner_customer_id: id }))}
                />
                {editValues.customer_type === 'company' && (
                  <>
                    <TextField label="VAT Number" value={editValues.vat_number} onChange={(e) => setEditValues((s: any) => ({ ...s, vat_number: e.target.value }))} />
                    <TextField label="Company Registration Number" value={editValues.company_registration_number} onChange={(e) => setEditValues((s: any) => ({ ...s, company_registration_number: e.target.value }))} />
                  </>
                )}
                <div className="flex gap-2">
                  <Button type="button" variant="primary" onClick={saveEdit}>Save</Button>
                  <Button type="button" variant="secondary" onClick={() => setEditing(false)}>Cancel</Button>
                </div>
              </div>
            ) : (
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                <div><p className="text-gray-600">Type</p><p className="font-semibold capitalize">{customer.customer_type || 'individual'}</p></div>
                <div><p className="text-gray-600">Account Number</p><p className="font-semibold">{customer.account_number || '-'}</p></div>
                <div><p className="text-gray-600">Phone</p><p className="font-semibold">{customer.phone || '-'}</p></div>
                {customer.customer_type === 'company' && (
                  <>
                    <div><p className="text-gray-600">VAT Number</p><p className="font-semibold">{customer.vat_number || '-'}</p></div>
                    <div><p className="text-gray-600">Company Reg. Number</p><p className="font-semibold">{customer.company_registration_number || '-'}</p></div>
                  </>
                )}
                <div className="col-span-2"><p className="text-gray-600">Billing Address</p><p className="font-semibold">{customer.billing_address || '-'}</p></div>
                {customer.delivery_address && customer.delivery_address !== customer.billing_address && (
                  <div className="col-span-2"><p className="text-gray-600">Delivery Address</p><p className="font-semibold">{customer.delivery_address}</p></div>
                )}
                <div><p className="text-gray-600">City</p><p className="font-semibold">{customer.city || '-'}</p></div>
                <div><p className="text-gray-600">Postal Code</p><p className="font-semibold">{customer.postal_code || '-'}</p></div>
                <div><p className="text-gray-600">Country</p><p className="font-semibold">{customer.country || '-'}</p></div>
                <div>
                  <p className="text-gray-600">Price List</p>
                  <p className="font-semibold">
                    {(priceLists || []).find((p: any) => p.id === customer.price_list_id)?.name || 'Default'}
                    {customer.owner && customer.price_list_manually_set ? (
                      <span className="ml-2 text-xs font-normal text-amber-700">
                        (manually set -- won't follow {customer.owner.name}'s price list)
                      </span>
                    ) : customer.owner ? (
                      <span className="ml-2 text-xs font-normal text-gray-500">(follows {customer.owner.name})</span>
                    ) : null}
                  </p>
                  {customer.owner && customer.price_list_manually_set ? (
                    <button
                      type="button"
                      onClick={() => handleResetPriceListToOwner()}
                      className="text-xs text-primary hover:underline mt-0.5"
                    >
                      Reset to follow {customer.owner.name}
                    </button>
                  ) : null}
                </div>
                {customer.owner && (
                  <>
                    <div><p className="text-gray-600">Billed via (Owner Account)</p><p className="font-semibold">{customer.owner.name}</p></div>
                    <div>
                      <p className="text-gray-600">Documents Show</p>
                      <p className="font-semibold">
                        {customer.use_owner_info_on_documents ? `${customer.owner.name}'s Info` : `This Branch's Own Info`}
                      </p>
                    </div>
                  </>
                )}
              </div>
            )}

            {/* Emails */}
            <div className="mt-6 pt-4 border-t">
              <h3 className="text-sm font-semibold uppercase text-gray-600 mb-2">Email Addresses</h3>
              {emailError && <p className="text-sm text-red-600 mb-2">{emailError}</p>}
              <div className="space-y-2 mb-3">
                {(customer.emails || []).map((e: any) => (
                  <div key={e.id} className="flex items-center justify-between text-sm bg-gray-50 p-2 rounded">
                    <span>{e.email} {e.label && <span className="text-gray-500">({e.label})</span>}</span>
                    <label className="flex items-center gap-1 text-xs">
                      <input type="checkbox" checked={!!e.is_active} onChange={() => handleToggleEmail(e.id, !!e.is_active)} />
                      Include when emailing
                    </label>
                  </div>
                ))}
                {(!customer.emails || customer.emails.length === 0) && (
                  <p className="text-sm text-gray-500">No emails on file</p>
                )}
              </div>
              <div className="flex gap-2">
                <input
                  type="email"
                  value={newEmail}
                  onChange={(e) => setNewEmail(e.target.value)}
                  placeholder="Add email address"
                  className="flex-1 px-3 py-2 border border-gray-300 rounded-md text-sm"
                />
                <Button type="button" variant="secondary" onClick={handleAddEmail}>Add</Button>
              </div>
            </div>

            <PortalStaffSection customerId={customerId!} />
            <PortalLoginSection customerId={customerId!} />

            {customer.branches?.length > 0 && (
              <div className="mt-6 pt-4 border-t">
                <h3 className="text-sm font-semibold uppercase text-gray-600 mb-2">Branch Accounts</h3>
                <div className="space-y-1">
                  {customer.branches.map((b: any) => (
                    <p key={b.id} className="text-sm">
                      <button className="text-primary hover:underline" onClick={() => navigate(`/customers/${b.id}`)}>{b.name}</button>
                    </p>
                  ))}
                </div>
              </div>
            )}
          </div>

          {/* Balance & Credits */}
          <div className="bg-white p-6 rounded-lg shadow h-fit">
            <h2 className="text-lg font-bold mb-4">Account</h2>
            <div className="space-y-2 text-sm mb-4">
              <div className="flex justify-between">
                <span className="text-gray-600">Total Spent</span>
                <span className="font-semibold">{formatCurrency(customer.total_spent)}</span>
              </div>
              <div className="flex justify-between">
                <span className="text-gray-600">Credit Balance</span>
                <span className="font-bold text-primary">{formatCurrency(customer.credit_balance)}</span>
              </div>
            </div>
            {credits && credits.length > 0 && (
              <div className="pt-4 border-t">
                <h3 className="text-xs font-semibold uppercase text-gray-600 mb-2">Credit History</h3>
                <div className="space-y-1">
                  {credits.map((c: any) => (
                    <div key={c.id} className="text-xs flex justify-between">
                      <span>{c.source} • {formatDate(c.created_date)}</span>
                      <span className="font-semibold">{formatCurrency(c.amount)}</span>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </div>
        </div>

        {/* Related records */}
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-6">
          <RelatedList title="Jobs" items={customerJobs} onClick={(id) => navigate(`/jobs/${id}`)}
            render={(j) => <>{j.job_number} — <span className="text-gray-600">{j.status}</span></>} />
          <RelatedList title="Quotes" items={customerQuotes} onClick={(id) => navigate(`/quotes/${id}/edit`)}
            render={(q) => <>{q.quote_number} — {formatCurrency(q.total_amount)}</>} />
          <RelatedList title="Invoices" items={customerInvoices} onClick={(id) => navigate(`/invoices/${id}/send`)}
            render={(i) => <>{i.invoice_number} — {formatCurrency(i.amount_remaining)} due</>} />
        </div>

        <DocumentsSection customerId={customerId!} jobs={customerJobs} />

        <CustomerHistorySection customerId={customerId!} />

        <div>
          <Button type="button" variant="secondary" onClick={() => navigate(-1)}>
            Back to Customers
          </Button>
        </div>
      </div>
    </Layout>
  );
}

function RelatedList({ title, items, onClick, render }: { title: string; items: any[]; onClick: (id: any) => void; render: (item: any) => React.ReactNode }) {
  return (
    <div className="bg-white p-4 rounded-lg shadow">
      <h3 className="font-bold mb-2">{title}</h3>
      {items.length === 0 ? (
        <p className="text-sm text-gray-500">None yet</p>
      ) : (
        <div className="space-y-1">
          {items.map((item: any) => (
            <div key={item.id} onClick={() => onClick(item.id)} className="text-sm text-primary hover:underline cursor-pointer">
              {render(item)}
            </div>
          ))}
        </div>
      )}
    </div>
  );
}
