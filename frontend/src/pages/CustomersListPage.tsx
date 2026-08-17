import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button, TextField } from '../components/FormFields';
import { CredentialsTab } from '../components/CredentialsTab';
import { useQuery } from '../hooks/useQuery';
import { usePreservedListState } from '../hooks/usePreservedListState';
import { apiClient } from '../lib/api';
import { toTitleCase } from '../lib/format';

export function CustomersListPage() {
  const navigate = useNavigate();
  const { search, setSearch } = usePreservedListState();
  const [activeTab, setActiveTab] = useState<'customers' | 'credentials'>('customers');
  const [showNew, setShowNew] = useState(false);
  const [newCustomer, setNewCustomer] = useState({ name: '', phone: '', email: '' });
  const [createError, setCreateError] = useState('');
  const [counts, setCounts] = useState<{ active: number; archived: number } | null>(null);

  const { data: customers, isLoading, error, refetch } = useQuery<any[]>(
    () => apiClient.getCustomers({ search: search || undefined, per_page: 100 }),
    [search]
  );

  useEffect(() => {
    apiClient.getCustomers({ per_page: 1 }).then((res) => setCounts(res.data?.counts || null)).catch(() => {});
  }, [customers]);

  const handleCreate = async () => {
    setCreateError('');
    if (!newCustomer.name.trim()) { setCreateError('Name is required'); return; }
    try {
      await apiClient.createCustomer({
        name: toTitleCase(newCustomer.name.trim()),
        phone: newCustomer.phone.trim(),
        email: newCustomer.email.trim() || undefined,
      });
      setNewCustomer({ name: '', phone: '', email: '' });
      setShowNew(false);
      refetch();
    } catch (err: any) {
      setCreateError(err?.response?.data?.message || 'Failed to create customer');
    }
  };

  return (
    <Layout>
      <div className="space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Customers</h1>
          {activeTab === 'customers' && (
            <Button type="button" variant="primary" onClick={() => setShowNew(!showNew)}>
              {showNew ? 'Cancel' : '+ New Customer'}
            </Button>
          )}
        </div>

        {/* Tab Bar */}
        <div className="flex border-b border-gray-200">
          {(['customers', 'credentials'] as const).map((tab) => (
            <button
              key={tab}
              type="button"
              onClick={() => { setActiveTab(tab); setShowNew(false); }}
              className={`px-5 py-2 text-sm font-medium border-b-2 transition-colors ${
                activeTab === tab
                  ? 'border-primary text-primary'
                  : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300'
              }`}
            >
              {tab === 'customers' ? 'Customers' : 'Logins & PINs'}
            </button>
          ))}
        </div>

        {activeTab === 'credentials' ? (
          <CredentialsTab />
        ) : (
          <>
        {showNew && (
          <div className="bg-white p-4 rounded-lg shadow">
            {createError && <div className="mb-3 p-2 bg-red-100 text-red-700 rounded text-sm">{createError}</div>}
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
              <TextField
                label="Name"
                titleCase
                value={newCustomer.name}
                onChange={(e) => setNewCustomer((s) => ({ ...s, name: e.target.value }))}
              />
              <TextField
                label="Phone"
                value={newCustomer.phone}
                onChange={(e) => setNewCustomer((s) => ({ ...s, phone: e.target.value }))}
              />
              <TextField
                label="Email"
                type="email"
                value={newCustomer.email}
                onChange={(e) => setNewCustomer((s) => ({ ...s, email: e.target.value }))}
              />
            </div>
            <Button type="button" variant="primary" onClick={handleCreate}>
              Save Customer
            </Button>
          </div>
        )}

        <div className="bg-white p-4 rounded-lg shadow">
          <input
            type="text"
            placeholder="Search by name, phone, device, serial #, job #, stock code, VAT #, email..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
          {counts && (
            <p className="text-xs text-gray-500 mt-2">
              {counts.active} active • {counts.archived} archived
            </p>
          )}
        </div>

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading customers...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : !customers || customers.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {search ? 'No matching customers' : 'No customers yet'}
          </div>
        ) : (
          <div className="grid gap-3">
            {customers.map((customer: any) => (
              <div
                key={customer.id}
                onClick={() => navigate(`/customers/${customer.id}`)}
                className="bg-white p-5 rounded-lg shadow hover:shadow-lg transition cursor-pointer grid grid-cols-2 sm:grid-cols-4 gap-4 items-center"
              >
                <div>
                  <p className="font-semibold text-lg">{customer.name}</p>
                  <p className="text-xs text-gray-500">
                    {customer.account_number && <span>#{customer.account_number} • </span>}
                    <span className="capitalize">{customer.customer_type || 'individual'}</span>
                    {customer.owner_customer_id && <span> • Branch account</span>}
                  </p>
                </div>
                <div>
                  <p className="text-xs text-gray-600 uppercase">Phone</p>
                  <p className="font-medium">{customer.phone || '-'}</p>
                </div>
                <div>
                  <p className="text-xs text-gray-600 uppercase">Email</p>
                  <p className="font-medium">{customer.primary_email || '-'}</p>
                </div>
                <div className="text-right">
                  <p className="text-xs text-gray-600 uppercase">Credit Balance</p>
                  <p className="font-semibold text-primary">R {parseFloat(customer.credit_balance || 0).toFixed(2)}</p>
                </div>
              </div>
            ))}
          </div>
        )}
        </>
        )}
      </div>
    </Layout>
  );
}
