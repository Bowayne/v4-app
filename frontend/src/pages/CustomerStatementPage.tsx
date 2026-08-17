import { useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatDate, formatPdfFilename } from '../lib/format';
import { DocumentActions } from '../components/DocumentActions';

export function CustomerStatementPage() {
  const { customerId } = useParams<{ customerId: string }>();
  const navigate = useNavigate();
  const [sending, setSending] = useState(false);
  const [sentTo, setSentTo] = useState<string[] | null>(null);
  const [error, setError] = useState('');

  const { data, isLoading } = useQuery<any>(() => apiClient.getCustomerStatement(customerId!), [customerId]);

  const handleEmail = async () => {
    setSending(true); setError(''); setSentTo(null);
    try {
      const res = await apiClient.sendCustomerStatementEmail(customerId!);
      setSentTo(res.data.data.sent_to);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to email statement');
    } finally {
      setSending(false);
    }
  };

  if (isLoading || !data) return <Layout><div>Loading...</div></Layout>;

  const { customer, invoices, totals, as_of } = data;

  return (
    <Layout>
      <div className="max-w-5xl mx-auto space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Statement of Account — {customer.name}</h1>
          <div className="flex flex-wrap items-center gap-2">
            <DocumentActions
              showLabels
              hideShare
              fetchPdf={() => apiClient.getCustomerStatementPdf(customerId!)}
              pdfUrl={`/api/v4/customers/${customerId}/statement?format=pdf&token=${localStorage.getItem('auth_token') || ''}`}
              filename={formatPdfFilename(customer.name, 'Statement')}
            />
            <Button type="button" variant="primary" onClick={handleEmail} disabled={sending}>
              {sending ? 'Sending...' : 'Email Statement'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => navigate(`/customers/${customerId}`)}>
              Back to Customer
            </Button>
          </div>
        </div>
        <p className="text-sm text-gray-600 -mt-4">As of {formatDate(as_of)}. Void and draft invoices are excluded.</p>

        {error && <div className="p-3 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>}
        {sentTo && (
          <div className="p-3 bg-green-100 border border-green-400 text-green-700 rounded text-sm">
            Emailed to: {sentTo.join(', ')}
          </div>
        )}

        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
          <div className="bg-white p-4 rounded-lg shadow">
            <p className="text-xs text-gray-600 uppercase">Total Invoiced</p>
            <p className="text-xl font-bold">R {totals.invoiced}</p>
          </div>
          <div className="bg-white p-4 rounded-lg shadow">
            <p className="text-xs text-gray-600 uppercase">Total Paid</p>
            <p className="text-xl font-bold text-green-700">R {totals.paid}</p>
          </div>
          <div className="bg-white p-4 rounded-lg shadow">
            <p className="text-xs text-gray-600 uppercase">Total Outstanding</p>
            <p className="text-xl font-bold text-red-700">R {totals.outstanding}</p>
          </div>
        </div>

        <div className="bg-white rounded-lg shadow overflow-x-auto">
          {invoices.length === 0 ? (
            <div className="text-center py-12 text-gray-600">No issued invoices on file for this customer.</div>
          ) : (
            <table className="w-full text-sm min-w-[640px]">
              <thead>
                <tr className="bg-gray-50 text-left">
                  <th className="px-4 py-2">Date</th>
                  <th className="px-4 py-2">Invoice #</th>
                  <th className="px-4 py-2">Description</th>
                  <th className="px-4 py-2 text-right">Total</th>
                  <th className="px-4 py-2 text-right">Paid</th>
                  <th className="px-4 py-2 text-right">Balance</th>
                </tr>
              </thead>
              <tbody>
                {invoices.map((inv: any) => (
                  <tr
                    key={inv.id}
                    onClick={() => navigate(`/invoices/${inv.id}/edit`)}
                    className="border-t hover:bg-gray-50 cursor-pointer"
                  >
                    <td className="px-4 py-2">{formatDate(inv.invoice_date)}</td>
                    <td className="px-4 py-2 font-medium">{inv.invoice_number}</td>
                    <td className="px-4 py-2 text-gray-600">
                      {inv.description || '-'}
                      {inv.branch_name && (
                        <span className="block text-xs text-gray-400">Branch: {inv.branch_name}</span>
                      )}
                    </td>
                    <td className="px-4 py-2 text-right">R {Number(inv.total_amount).toFixed(2)}</td>
                    <td className="px-4 py-2 text-right">R {Number(inv.amount_paid).toFixed(2)}</td>
                    <td className={`px-4 py-2 text-right ${Number(inv.amount_remaining) > 0 ? 'font-semibold text-red-700' : ''}`}>
                      R {Number(inv.amount_remaining).toFixed(2)}
                    </td>
                  </tr>
                ))}
              </tbody>
              <tfoot>
                <tr className="border-t-2 font-bold bg-gray-50">
                  <td className="px-4 py-2" colSpan={3}>Totals</td>
                  <td className="px-4 py-2 text-right">R {totals.invoiced}</td>
                  <td className="px-4 py-2 text-right">R {totals.paid}</td>
                  <td className="px-4 py-2 text-right">R {totals.outstanding}</td>
                </tr>
              </tfoot>
            </table>
          )}
        </div>
      </div>
    </Layout>
  );
}
