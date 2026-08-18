import { useState } from 'react';
import { PortalLayout } from '../components/PortalLayout';
import { DocumentActions } from '../components/DocumentActions';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, formatDate, formatPdfFilename } from '../lib/format';

export function PortalQuotesPage() {
  const { data: quotes, isLoading, error } = useQuery<any[]>(() => apiClient.getPortalQuotes(), []);
  const [filter, setFilter] = useState<'all' | 'pending' | 'approved' | 'declined'>('all');
  const customerName = localStorage.getItem('portal_customer_name') || 'Customer';
  const token = localStorage.getItem('auth_token') || '';

  const filteredQuotes = (quotes || []).filter((q) => {
    if (filter === 'pending') return ['pending_approval', 'sent', 'draft'].includes(q.status);
    if (filter === 'approved') return q.status === 'approved' || q.status === 'converted';
    if (filter === 'declined') return q.status === 'declined';
    return true;
  });

  return (
    <PortalLayout>
      <div className="flex flex-wrap items-center justify-between gap-3 mb-6">
        <div>
          <h1 className="text-2xl font-bold text-gray-800">Quotes</h1>
          <p className="text-sm text-gray-500">All new and previous quotes for your account</p>
        </div>

        {/* Filter buttons */}
        <div className="flex gap-1 bg-white p-1 rounded-lg shadow-sm border border-gray-200">
          {(['all', 'pending', 'approved', 'declined'] as const).map((f) => (
            <button
              key={f}
              onClick={() => setFilter(f)}
              className={`px-3 py-1 text-xs font-medium rounded transition-colors ${
                filter === f ? 'bg-teal-600 text-white' : 'text-gray-600 hover:bg-gray-100'
              }`}
            >
              {f === 'all' ? 'All Quotes' : f === 'pending' ? 'Pending Decision' : f.charAt(0).toUpperCase() + f.slice(1)}
            </button>
          ))}
        </div>
      </div>

      {isLoading ? (
        <div className="text-center py-12 text-gray-500">Loading quotes...</div>
      ) : error ? (
        <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
      ) : filteredQuotes.length === 0 ? (
        <div className="bg-white p-8 rounded-lg shadow text-center text-gray-500">
          No quotes found.
        </div>
      ) : (
        <div className="space-y-4">
          {filteredQuotes.map((q) => (
            <div key={q.id} className="bg-white p-5 rounded-lg shadow border border-gray-100 hover:border-gray-200 transition-colors">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                  <div className="flex items-center gap-2 mb-1">
                    <span className="font-bold text-lg text-gray-900">{q.quote_number}</span>
                    <span className={`px-2 py-0.5 text-xs font-semibold rounded-full capitalize ${
                      q.status === 'approved' || q.status === 'converted' ? 'bg-green-100 text-green-800' :
                      q.status === 'declined' ? 'bg-red-100 text-red-800' :
                      'bg-amber-100 text-amber-800'
                    }`}>
                      {q.status === 'pending_approval' || q.status === 'sent' || q.status === 'draft' ? 'Pending Decision' : q.status}
                    </span>
                  </div>
                  <p className="text-xs text-gray-500">
                    Date: {formatDate(q.created_at)}
                    {q.job_number && ` • Job: ${q.job_number}`}
                    {q.device_brand && ` • ${q.device_brand} ${q.device_model || ''}`}
                  </p>
                </div>

                <div className="flex flex-wrap items-center gap-4">
                  <span className="text-xl font-bold text-teal-700">
                    {q.total_amount === null ? <span className="text-amber-600 text-sm">Awaiting Option Choice</span> : formatCurrency(q.total_amount)}
                  </span>
                  <DocumentActions
                    fetchPdf={() => apiClient.getPortalQuotePdf(q.id)}
                    pdfUrl={`/api/v4/portal/quotes/${q.id}/pdf?token=${token}`}
                    filename={formatPdfFilename(customerName, q.quote_number, q.stock_code)}
                    showLabels
                    hideShare
                  />
                </div>
              </div>
            </div>
          ))}
        </div>
      )}
    </PortalLayout>
  );
}
