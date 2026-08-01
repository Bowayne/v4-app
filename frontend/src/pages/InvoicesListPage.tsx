import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

export function InvoicesListPage() {
  const navigate = useNavigate();
  const [searchTerm, setSearchTerm] = useState('');

  const { data: invoices, isLoading } = useQuery(() =>
    apiClient.getInvoices({ ordering: '-invoice_date' })
  );

  const filteredInvoices = useMemo(() => {
    if (!invoices?.results) return [];
    return invoices.results.filter(
      (invoice: any) =>
        invoice.invoice_number?.includes(searchTerm) ||
        invoice.customer?.name?.toLowerCase().includes(searchTerm.toLowerCase())
    );
  }, [invoices?.results, searchTerm]);

  const getStatusColor = (status: string) => {
    const colors: Record<string, string> = {
      pending: 'bg-yellow-100 text-yellow-800',
      sent: 'bg-blue-100 text-blue-800',
      partial: 'bg-orange-100 text-orange-800',
      paid: 'bg-green-100 text-green-800',
      void: 'bg-red-100 text-red-800',
    };
    return colors[status] || 'bg-gray-100 text-gray-800';
  };

  return (
    <Layout>
      <div className="space-y-6">
        <div className="flex items-center justify-between">
          <h1 className="text-3xl font-bold">Invoices</h1>
        </div>

        <div className="bg-white p-4 rounded-lg shadow">
          <input
            type="text"
            placeholder="Search by invoice number or customer..."
            value={searchTerm}
            onChange={(e) => setSearchTerm(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
        </div>

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading invoices...</div>
        ) : filteredInvoices.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {invoices?.results?.length === 0 ? 'No invoices yet' : 'No matching invoices'}
          </div>
        ) : (
          <div className="grid gap-4">
            {filteredInvoices.map((invoice: any) => (
              <div
                key={invoice.invoice_uuid}
                onClick={() => navigate(`/invoices/${invoice.invoice_uuid}`)}
                className="bg-white p-6 rounded-lg shadow hover:shadow-lg transition cursor-pointer"
              >
                <div className="grid grid-cols-5 gap-4 items-center">
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Invoice #</p>
                    <p className="font-semibold text-lg">{invoice.invoice_number}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Customer</p>
                    <p className="font-semibold">{invoice.customer?.name}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Status</p>
                    <div
                      className={`inline-block px-3 py-1 rounded-full text-sm font-semibold ${getStatusColor(
                        invoice.invoice_status
                      )}`}
                    >
                      {invoice.invoice_status}
                    </div>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Due Date</p>
                    <p className="font-semibold">
                      {invoice.due_date
                        ? new Date(invoice.due_date).toLocaleDateString()
                        : '-'}
                    </p>
                  </div>
                  <div className="text-right">
                    <p className="text-xs text-gray-600 uppercase">Remaining</p>
                    <p className="font-bold text-primary text-lg">
                      R {(invoice.amount_remaining || 0).toFixed(2)}
                    </p>
                  </div>
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    </Layout>
  );
}
