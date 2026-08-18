import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { DocumentActions } from '../components/DocumentActions';
import { InvoiceResultPopup } from '../components/InvoiceResultPopup';
import { StatusFilterChips } from '../components/StatusFilterChips';
import { useQuery } from '../hooks/useQuery';
import { usePreservedListState } from '../hooks/usePreservedListState';
import { usePersistedToggle } from '../hooks/usePersistedToggle';
import { apiClient } from '../lib/api';
import { formatCurrency, formatDate, quoteStatusLabel, QUOTE_STATUS_LABELS, formatPdfFilename, toTitleCase } from '../lib/format';

const QUOTE_STATUS_FILTER_OPTIONS = Object.keys(QUOTE_STATUS_LABELS)
  .filter((s) => s !== 'waiting_for_parts')
  .map((s) => ({ value: s, label: quoteStatusLabel(s) }));

const HistoryIcon = () => (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-4 h-4">
    <path d="M3 3v5h5" />
    <path d="M3.05 13a9 9 0 1 0 .5-4.5" />
    <path d="M12 7v5l4 2" />
  </svg>
);

// Read-only activity log per quote (status changes, portal approve/decline, failed portal-PIN
// attempts) -- staff can view who did what and when, but there's nothing to edit here, unlike
// CustomerDetailPage's Edit History section which lets you restore old field values. Fetched
// on demand per quote (not prefetched for the whole list) since a shop can have hundreds of
// quotes on screen with "Show All" ticked.
function QuoteHistoryButton({ quoteId, quoteNumber }: { quoteId: number; quoteNumber: string }) {
  const [open, setOpen] = useState(false);
  const [entries, setEntries] = useState<any[] | null>(null);
  const [loading, setLoading] = useState(false);

  const handleOpen = async () => {
    setOpen(true);
    if (entries !== null) return; // already fetched this session
    setLoading(true);
    try {
      const res = await apiClient.getQuoteHistory(quoteId);
      setEntries(res.data.data || []);
    } finally {
      setLoading(false);
    }
  };

  const describe = (entry: any) => {
    if (entry.description) return entry.description;
    const oldStatus = entry.old_values?.status;
    const newStatus = entry.new_values?.status;
    if (oldStatus || newStatus) return `Status changed${oldStatus ? ` from ${oldStatus}` : ''}${newStatus ? ` to ${newStatus}` : ''}`;
    return entry.action;
  };

  return (
    <>
      <button
        type="button"
        title="View Approval Log"
        aria-label="View Approval Log"
        onClick={handleOpen}
        className="p-1.5 rounded text-gray-600 hover:bg-gray-100 hover:text-primary transition"
      >
        <HistoryIcon />
      </button>

      {open && (
        <div className="fixed inset-0 bg-black bg-opacity-40 flex items-center justify-center z-50 p-4" onClick={() => setOpen(false)}>
          <div className="bg-white rounded-lg shadow-xl p-6 w-full max-w-lg max-h-[80vh] overflow-y-auto" onClick={(e) => e.stopPropagation()}>
            <h3 className="font-semibold mb-4">Approval Log — {quoteNumber}</h3>
            {loading ? (
              <p className="text-sm text-gray-500">Loading...</p>
            ) : !entries || entries.length === 0 ? (
              <p className="text-sm text-gray-500">No activity recorded yet.</p>
            ) : (
              <div className="space-y-3">
                {entries.map((entry: any) => (
                  <div key={entry.id} className="text-sm border rounded p-3">
                    <p className="text-xs text-gray-500 mb-1">
                      {formatDate(entry.timestamp)} &middot; {entry.changed_by_name || 'Client portal'}
                    </p>
                    <p className="text-gray-800">{describe(entry)}</p>
                  </div>
                ))}
              </div>
            )}
            <button type="button" onClick={() => setOpen(false)} className="w-full mt-4 px-4 py-2 text-sm text-gray-600 hover:underline">
              Close
            </button>
          </div>
        </div>
      )}
    </>
  );
}

export function QuotesListPage() {
  const navigate = useNavigate();
  const { search, setSearch } = usePreservedListState();
  const [showAll, setShowAll] = usePersistedToggle('quotes');
  const [busyId, setBusyId] = useState<number | null>(null);
  const [actionError, setActionError] = useState('');
  const [sentInfo, setSentInfo] = useState<{ id: number; to: string[] } | null>(null);
  const [statusFilter, setStatusFilter] = useState('');
  const [newInvoice, setNewInvoice] = useState<{ id: number; job_id: number; total_amount: number } | null>(null);

  // Always fetch the full set (show_all=1) and do the "hide converted/old by default"
  // behavior client-side instead of via the show_all query param -- same fix as
  // InvoicesListPage's "hide paid/void by default": tying the fetch itself to a toggle meant
  // a status-specific chip (e.g. Converted) returned nothing whenever the toggle was off,
  // since the backend had already excluded those rows before the chip filter ever saw them.
  const { data: quotes, isLoading, error, refetch } = useQuery<any[]>(
    () => apiClient.getQuotes({ show_all: '1', per_page: 100 }),
    []
  );

  const statusCounts = useMemo(() => {
    const counts: Record<string, number> = {};
    for (const quote of quotes || []) {
      counts[quote.status] = (counts[quote.status] || 0) + 1;
    }
    return counts;
  }, [quotes]);

  const filteredQuotes = useMemo(() => {
    if (!quotes) return [];
    let result = quotes;
    if (statusFilter) {
      // A specific status chip always shows every quote in that status -- converted and
      // older than 1 month included -- regardless of the Show All checkbox, which only
      // controls the default "All" view.
      result = result.filter((quote: any) => quote.status === statusFilter);
    } else if (!showAll) {
      const oneMonthAgo = new Date();
      oneMonthAgo.setMonth(oneMonthAgo.getMonth() - 1);
      result = result.filter((quote: any) => quote.status !== 'converted' && new Date(quote.created_at) >= oneMonthAgo);
    }
    if (search) {
      const term = search.toLowerCase();
      result = result.filter(
        (quote: any) =>
          quote.quote_number?.toLowerCase().includes(term) ||
          quote.customer_name?.toLowerCase().includes(term) ||
          quote.customer_phone?.toLowerCase().includes(term) ||
          quote.stock_code?.toLowerCase().includes(term) ||
          quote.job_number?.toLowerCase().includes(term) ||
          quote.device_brand?.toLowerCase().includes(term) ||
          quote.device_model?.toLowerCase().includes(term) ||
          quote.device_serial_number?.toLowerCase().includes(term)
      );
    }
    return result;
  }, [quotes, search, statusFilter, showAll]);


  const getStatusColor = (status: string) => {
    const colors: Record<string, string> = {
      draft: 'bg-gray-100 text-gray-800',
      pending_approval: 'bg-amber-100 text-amber-800',
      sent: 'bg-blue-100 text-blue-800',
      approved: 'bg-green-100 text-green-800',
      declined: 'bg-red-100 text-red-800',
      converted: 'bg-purple-100 text-purple-800',
      waiting_for_parts: 'bg-yellow-200 text-yellow-900',
    };
    return colors[status] || 'bg-gray-100 text-gray-800';
  };

  const handleApprove = async (id: number) => {
    setBusyId(id); setActionError('');
    try {
      await apiClient.approveQuote(id);
      refetch();
    } catch (err: any) {
      setActionError(err?.response?.data?.message || 'Failed to approve quote');
    } finally {
      setBusyId(null);
    }
  };

  const handleDecline = async (id: number) => {
    const reason = toTitleCase(window.prompt('Reason for declining this quote?') || '');
    setBusyId(id); setActionError('');
    try {
      await apiClient.declineQuote(id, reason);
      refetch();
    } catch (err: any) {
      setActionError(err?.response?.data?.message || 'Failed to decline quote');
    } finally {
      setBusyId(null);
    }
  };

  const handleConvert = async (id: number) => {
    setBusyId(id); setActionError('');
    try {
      const res = await apiClient.convertToInvoice(id);
      const invoice = res.data.data;
      // Only a job-linked invoice has a Repair Status to set -- an ad-hoc quote with no job
      // (rare, but possible) skips straight to the invoices list like before.
      if (invoice?.job_id) {
        setNewInvoice({ id: invoice.id, job_id: invoice.job_id, total_amount: invoice.total_amount });
      } else {
        navigate('/invoices');
      }
    } catch (err: any) {
      setActionError(err?.response?.data?.message || 'Failed to convert quote to invoice');
    } finally {
      setBusyId(null);
    }
  };

  const handleEmail = async (id: number) => {
    setBusyId(id); setActionError(''); setSentInfo(null);
    try {
      const res = await apiClient.sendQuoteEmail(id);
      setSentInfo({ id, to: res.data.data.sent_to });
      refetch();
    } catch (err: any) {
      setActionError(err?.response?.data?.message || 'Failed to email quote');
    } finally {
      setBusyId(null);
    }
  };

  return (
    <Layout>
      <div className="space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Quotes</h1>
          <div className="flex flex-wrap gap-2">
            <Button type="button" variant="secondary" onClick={() => navigate('/jobs')}>
              + New Quote (from Job)
            </Button>
            <Button type="button" variant="primary" onClick={() => navigate('/quotes/new')}>
              + New Quote (General)
            </Button>
          </div>
        </div>

        <div className="bg-white p-4 rounded-lg shadow space-y-3">
          <input
            type="text"
            placeholder="Search by quote #, customer, device, serial #, job #, or stock code..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
          <label className="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" checked={showAll} onChange={(e) => setShowAll(e.target.checked)} />
            Show All (incl. converted & older than 1 month)
          </label>
        </div>

        <StatusFilterChips
          options={QUOTE_STATUS_FILTER_OPTIONS}
          active={statusFilter}
          onChange={setStatusFilter}
          counts={statusCounts}
        />

        {actionError && (
          <div className="p-3 bg-red-100 border border-red-400 text-red-700 rounded">{actionError}</div>
        )}

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading quotes...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : filteredQuotes.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {quotes?.length === 0 ? 'No quotes yet' : 'No matching quotes'}
          </div>
        ) : (
          <div className="grid gap-4">
            {filteredQuotes.map((quote: any) => (
              <div
                key={quote.id}
                onClick={() => navigate(`/quotes/${quote.id}/edit`)}
                className="bg-white p-6 rounded-lg shadow hover:shadow-lg transition cursor-pointer"
              >
                <div className="grid grid-cols-2 sm:grid-cols-6 gap-4 items-center mb-3">
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Quote #</p>
                    <p className="font-semibold text-lg">{quote.quote_number}</p>
                    {!quote.vat_enabled && (
                      <span className="inline-block text-[10px] font-semibold text-orange-700 bg-orange-100 px-1.5 py-0.5 rounded mt-1">
                        NON-VAT
                      </span>
                    )}
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Customer</p>
                    <p className="font-semibold">{quote.customer_name}</p>
                  </div>
                  {(quote.device_brand || quote.device_model) && (
                    <div>
                      <p className="text-xs text-gray-600 uppercase">Device</p>
                      <p className="font-semibold break-words">{quote.device_brand} {quote.device_model}</p>
                      {quote.device_serial_number && <p className="text-sm text-gray-600 break-words">{quote.device_serial_number}</p>}
                    </div>
                  )}
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Status</p>
                    <div
                      className={`inline-block px-3 py-1 rounded-full text-sm font-semibold ${getStatusColor(quote.status)}`}
                    >
                      {quoteStatusLabel(quote.status)}
                    </div>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Date</p>
                    <p className="font-semibold">{formatDate(quote.created_at)}</p>
                  </div>
                  <div className="text-right">
                    <p className="text-xs text-gray-600 uppercase">Total</p>
                    <p className="font-bold text-primary text-lg">
                      {quote.total_amount === null ? <span className="text-amber-600 text-sm">Awaiting Option Choice</span> : formatCurrency(quote.total_amount)}
                    </p>
                  </div>
                </div>

                {(quote.job_customer_complaint || quote.job_shop_recommendation) && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-3 text-sm">
                    {quote.job_customer_complaint && (
                      <div>
                        <p className="text-xs text-gray-600 uppercase">Complaint</p>
                        <p className="text-gray-800 break-words">{quote.job_customer_complaint}</p>
                      </div>
                    )}
                    {quote.job_shop_recommendation && (
                      <div>
                        <p className="text-xs text-gray-600 uppercase">Shop Found</p>
                        <p className="text-gray-800 break-words">{quote.job_shop_recommendation}</p>
                      </div>
                    )}
                  </div>
                )}

                {sentInfo?.id === quote.id && (
                  <div className="mb-2 p-2 bg-green-100 border border-green-400 text-green-700 rounded text-xs">
                    Emailed to: {sentInfo.to.join(', ')}
                  </div>
                )}

                <div className="flex gap-2 pt-3 border-t flex-wrap items-center" onClick={(e) => e.stopPropagation()}>
                  {['draft', 'pending_approval', 'sent'].includes(quote.status) && (
                    <>
                      <Button
                        type="button"
                        variant="primary"
                        className="text-xs px-3 py-1"
                        disabled={busyId === quote.id}
                        onClick={() => handleApprove(quote.id)}
                      >
                        Approve
                      </Button>
                      <Button
                        type="button"
                        variant="danger"
                        className="text-xs px-3 py-1"
                        disabled={busyId === quote.id}
                        onClick={() => handleDecline(quote.id)}
                      >
                        Decline
                      </Button>
                    </>
                  )}
                  <QuoteHistoryButton quoteId={quote.id} quoteNumber={quote.quote_number} />
                  {quote.status === 'approved' && (
                    <Button
                      type="button"
                      variant="primary"
                      className="text-xs px-3 py-1"
                      disabled={busyId === quote.id}
                      onClick={() => handleConvert(quote.id)}
                    >
                      Convert to Invoice
                    </Button>
                  )}
                  {quote.status !== 'converted' && (
                    <Button
                      type="button"
                      variant="secondary"
                      className="text-xs px-3 py-1"
                      disabled={busyId === quote.id}
                      onClick={() => handleEmail(quote.id)}
                    >
                      {busyId === quote.id ? 'Sending...' : 'Email Quote'}
                    </Button>
                  )}
                  <DocumentActions
                    compact
                    fetchPdf={() => apiClient.getQuotePdf(quote.id)}
                    pdfUrl={`/api/v4/quotes/${quote.id}/pdf?token=${localStorage.getItem('auth_token') || ''}`}
                    filename={formatPdfFilename(quote.customer_name, quote.quote_number, quote.stock_code)}
                  />
                </div>

                {quote.decided_at && (
                  <p className="text-xs text-gray-500 mt-2">
                    {quoteStatusLabel(quote.status)} by {quote.decided_by || 'unknown'} on {formatDate(quote.decided_at)}
                  </p>
                )}
              </div>
            ))}
          </div>
        )}
      </div>
      {newInvoice && (
        <InvoiceResultPopup
          invoice={newInvoice}
          onDone={() => { setNewInvoice(null); navigate('/invoices'); }}
        />
      )}
    </Layout>
  );
}
