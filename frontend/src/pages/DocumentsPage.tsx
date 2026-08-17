import { useState } from 'react';
import { Layout } from '../components/Layout';
import { CustomerCombobox } from '../components/CustomerCombobox';
import { DocumentsSection } from '../components/DocumentsSection';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

// Cross-customer entry point for Documents (nav tab) -- pick a customer, then the same
// upload/list widget CustomerDetailPage uses inline shows up below. Kept as a thin picker
// wrapper around DocumentsSection rather than a separate "browse everything" table, since
// every document already belongs to exactly one customer.
export function DocumentsPage() {
  const [customerId, setCustomerId] = useState('');
  const { data: customers } = useQuery<any[]>(() => apiClient.getCustomers({ per_page: 1000 }));
  const { data: jobs } = useQuery<any[]>(() => apiClient.getJobs({ show_all: '1', per_page: 200 }), [customerId]);

  const customerJobs = (jobs || []).filter((j: any) => String(j.customer_id) === customerId);

  return (
    <Layout>
      <div className="space-y-6">
        <h1 className="text-3xl font-bold">Documents</h1>

        <div className="bg-white p-4 rounded-lg shadow">
          <CustomerCombobox customers={customers || []} value={customerId} onChange={setCustomerId} label="Select a customer" />
        </div>

        {customerId ? (
          <DocumentsSection customerId={customerId} jobs={customerJobs} />
        ) : (
          <p className="text-sm text-gray-500">Pick a customer above to view or upload their documents.</p>
        )}
      </div>
    </Layout>
  );
}
