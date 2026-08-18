import { PortalLayout } from '../components/PortalLayout';
import { DocumentActions } from '../components/DocumentActions';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, formatDate, formatPdfFilename, invoiceStatusLabel } from '../lib/format';

const STATUS_COLORS: Record<string, string> = {
  draft: 'bg-gray-100 text-gray-800',
  sent: 'bg-amber-100 text-amber-800',
  partial: 'bg-orange-100 text-orange-800',
  paid: 'bg-green-100 text-green-800',
  void: 'bg-red-100 text-red-800',
};

export function PortalInvoicesPage() {
  const { data: invoices, isLoading, error } = useQuery<any[]>(() => apiClient.getPortalInvoices());
  const customerName = localStorage.getItem('portal_customer_name') || 'Customer';
  const token = localStorage.getItem('auth_token') || '';

  return (
    <PortalLayout>
      <div className="space-y-6">
        <h1 className="text-3xl font-bold">Invoices</h1>

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading invoices...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : !invoices || invoices.length === 0 ? (
          <div className="text-center py-12 text-gray-600">No invoices on file yet.</div>
        ) : (
          <div className="space-y-3">
            {invoices.map((inv: any) => (
              <div key={inv.id} className="bg-white p-4 rounded-lg shadow flex flex-wrap items-center justify-between gap-3">
                <div>
                  <p className="font-semibold flex items-center gap-2">
                    {inv.invoice_number}
                    <span className={`px-2 py-0.5 rounded-full text-xs font-semibold ${STATUS_COLORS[inv.status] || 'bg-gray-100 text-gray-800'}`}>
                      {invoiceStatusLabel(inv.status)}
                    </span>
                  </p>
                  <p className="text-sm text-gray-500">
                    {inv.job_number && <>{inv.job_number} • </>}
                    Issued {formatDate(inv.invoice_date)}
                    {inv.due_date && <> • Due {formatDate(inv.due_date)}</>}
                  </p>
                </div>
                <div className="flex items-center gap-4">
                  <div className="text-right">
                    <p className="font-semibold">{formatCurrency(inv.total_amount)}</p>
                    {inv.status !== 'paid' && inv.status !== 'void' && parseFloat(inv.amount_remaining) > 0 && (
                      <p className="text-xs text-red-600">{formatCurrency(inv.amount_remaining)} due</p>
                    )}
                  </div>
                  <DocumentActions
                    fetchPdf={() => apiClient.getPortalInvoicePdf(inv.id)}
                    pdfUrl={`/api/v4/portal/invoices/${inv.id}/pdf?token=${token}`}
                    filename={formatPdfFilename(customerName, inv.invoice_number, inv.stock_code)}
                    showLabels
                    hideShare
                  />
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    </PortalLayout>
  );
}
