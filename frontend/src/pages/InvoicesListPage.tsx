import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { DocumentActions } from '../components/DocumentActions';
import { PaymentStatusControl } from '../components/PaymentStatusControl';
import { StatusFilterChips } from '../components/StatusFilterChips';
import { useQuery } from '../hooks/useQuery';
import { usePreservedListState } from '../hooks/usePreservedListState';
import { usePersistedToggle } from '../hooks/usePersistedToggle';
import { apiClient } from '../lib/api';
import { formatCurrency, formatDate, formatDateTime, invoiceStatusLabel, INVOICE_STATUS_LABELS, formatPdfFilename, toTitleCase, jobResultLabel, jobResultBadgeClass } from '../lib/format';

const INVOICE_STATUS_FILTER_OPTIONS = Object.keys(INVOICE_STATUS_LABELS)
  .filter((s) => s !== 'waiting_for_parts')
  .map((s) => ({ value: s, label: invoiceStatusLabel(s) }));

export function InvoicesListPage() {
  const navigate = useNavigate();
  const { search, setSearch } = usePreservedListState();
  const [showAll, setShowAll] = usePersistedToggle('invoices');
  const [statusFilter, setStatusFilter] = useState('');
  const [reminderBusy, setReminderBusy] = useState<number | null>(null);
  const [reminderError, setReminderError] = useState('');
  const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set());
  const [showBulkModal, setShowBulkModal] = useState(false);
  const [bulkMessage, setBulkMessage] = useState('');
  const [bulkSending, setBulkSending] = useState(false);
  const [bulkResults, setBulkResults] = useState<any[] | null>(null);
  const [bulkError, setBulkError] = useState('');

  const [deleteBusy, setDeleteBusy] = useState<number | null>(null);
  const [deleteError, setDeleteError] = useState('');

  // Always fetch the full set (show_all=1) and do the "hide paid/void by default" behavior
  // client-side instead of via the show_all query param. Previously this only fetched with
  // show_all when the checkbox was ticked, and the backend excludes paid/void entirely when
  // it's not (see InvoicesController::list()) -- so the moment an invoice became Paid, it
  // vanished from view and the "Paid" tab permanently showed "(0)" regardless of how many
  // were actually paid, since its count was computed from that same already-filtered dataset.
  // Confirmed 2026-08-12 chasing a "Mark Paid doesn't change status" report -- the status did
  // change, staff just couldn't see it without separately ticking Show All.
  const { data: invoices, isLoading, error, refetch } = useQuery<any[]>(
    () => apiClient.getInvoices({ show_all: '1', per_page: 100 }),
    []
  );

  const toggleSelect = (id: number) => {
    setSelectedIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  };

  const openBulkModal = () => {
    setBulkMessage('');
    setBulkResults(null);
    setBulkError('');
    setShowBulkModal(true);
  };

  const handleBulkSend = async () => {
    setBulkSending(true);
    setBulkError('');
    try {
      const res = await apiClient.bulkSendInvoices(Array.from(selectedIds), bulkMessage);
      setBulkResults(res.data.data.results);
      setSelectedIds(new Set());
      refetch();
    } catch (err: any) {
      setBulkError(err?.response?.data?.message || 'Failed to send invoices');
    } finally {
      setBulkSending(false);
    }
  };

  const handleRemind = async (id: number) => {
    setReminderBusy(id);
    setReminderError('');
    try {
      await apiClient.sendInvoiceReminder(id);
      refetch(); // last_reminded_at comes from the server (audit log), not local state
    } catch (err: any) {
      setReminderError(err?.response?.data?.message || 'Failed to send reminder');
    } finally {
      setReminderBusy(null);
    }
  };

  const handleDelete = async (invoice: any) => {
    if (!window.confirm(`Delete invoice ${invoice.invoice_number}? This cannot be undone.`)) return;
    setDeleteBusy(invoice.id);
    setDeleteError('');
    try {
      await apiClient.deleteInvoice(invoice.id);
      refetch();
    } catch (err: any) {
      // The backend refuses to delete an invoice with a payment recorded against it (void it
      // instead) -- surface that message rather than a generic failure.
      setDeleteError(err?.response?.data?.message || 'Failed to delete invoice');
    } finally {
      setDeleteBusy(null);
    }
  };

  const statusCounts = useMemo(() => {
    const counts: Record<string, number> = {};
    for (const invoice of invoices || []) {
      counts[invoice.status] = (counts[invoice.status] || 0) + 1;
    }
    return counts;
  }, [invoices]);

  const filteredInvoices = useMemo(() => {
    if (!invoices) return [];
    let result = invoices;
    if (statusFilter) {
      // A specific status tab always shows every invoice in that status -- paid/void included
      // -- regardless of the Show All checkbox, which only controls the default "All" view.
      result = result.filter((invoice: any) => invoice.status === statusFilter);
    } else if (!showAll) {
      result = result.filter((invoice: any) => invoice.status !== 'paid' && invoice.status !== 'void');
    }
    if (search) {
      const term = search.toLowerCase();
      result = result.filter(
        (invoice: any) =>
          invoice.invoice_number?.toLowerCase().includes(term) ||
          invoice.customer_name?.toLowerCase().includes(term) ||
          invoice.customer_phone?.toLowerCase().includes(term) ||
          invoice.stock_code?.toLowerCase().includes(term) ||
          invoice.job_number?.toLowerCase().includes(term) ||
          invoice.device_brand?.toLowerCase().includes(term) ||
          invoice.device_model?.toLowerCase().includes(term) ||
          invoice.device_serial_number?.toLowerCase().includes(term)
      );
    }
    return result;
  }, [invoices, search, statusFilter, showAll]);

  // Lets staff see at a glance whether an unpaid invoice actually went out to the customer
  // somehow (shared via the Share button, or downloaded for manual sending) before chasing it
  // up as if it were never sent. Doesn't repeat "Emailed" -- that's already shown in its own
  // small line next to the Send Email button, and showing it twice on the card was confusing
  // (user report 2026-08-11). Returns null when there's nothing extra to add (i.e. it was
  // emailed and that's it) so the caller can skip rendering the line entirely.
  const deliveryStatusText = (invoice: any) => {
    const parts: string[] = [];
    if (invoice.last_shared_at) parts.push(`Shared ${formatDate(invoice.last_shared_at)}`);
    if (invoice.last_downloaded_at) parts.push(`Downloaded ${formatDate(invoice.last_downloaded_at)}`);
    if (parts.length) return parts.join(' · ');
    return invoice.last_emailed_at ? null : 'Not yet sent, shared, or downloaded';
  };

  const selectedInvoices = useMemo(
    () => (invoices || []).filter((i: any) => selectedIds.has(i.id)),
    [invoices, selectedIds]
  );
  const selectedByCustomer = useMemo(() => {
    const groups: Record<string, any[]> = {};
    for (const inv of selectedInvoices) {
      const key = inv.customer_name || `Customer #${inv.customer_id}`;
      (groups[key] ||= []).push(inv);
    }
    return groups;
  }, [selectedInvoices]);

  return (
    <Layout>
      <div className="space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Invoices</h1>
          <div className="flex flex-wrap gap-2">
            {selectedIds.size > 0 && (
              <Button type="button" variant="primary" className="bg-teal-600 hover:bg-teal-700" onClick={openBulkModal}>
                Bulk Send ({selectedIds.size})
              </Button>
            )}
            <Button type="button" variant="secondary" onClick={() => navigate('/jobs')}>
              + New Invoice (from Job)
            </Button>
            <Button type="button" variant="primary" onClick={() => navigate('/invoices/new')}>
              + New Invoice (General)
            </Button>
          </div>
        </div>

        <div className="bg-white p-4 rounded-lg shadow space-y-3">
          <input
            type="text"
            placeholder="Search by invoice #, customer, device, serial #, job #, or stock code..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
          <label className="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" checked={showAll} onChange={(e) => setShowAll(e.target.checked)} />
            Show All (incl. paid & void)
          </label>
        </div>

        <StatusFilterChips
          options={INVOICE_STATUS_FILTER_OPTIONS}
          active={statusFilter}
          onChange={setStatusFilter}
          counts={statusCounts}
        />

        {reminderError && (
          <div className="p-3 bg-red-100 border border-red-400 text-red-700 rounded">{reminderError}</div>
        )}
        {deleteError && (
          <div className="p-3 bg-red-100 border border-red-400 text-red-700 rounded">{deleteError}</div>
        )}

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading invoices...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : filteredInvoices.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {invoices?.length === 0 ? 'No invoices yet' : 'No matching invoices'}
          </div>
        ) : (
          <div className="grid gap-4">
            {filteredInvoices.map((invoice: any) => (
              <div
                key={invoice.id}
                onClick={() => navigate(`/invoices/${invoice.id}/edit`)}
                className="bg-white p-4 rounded-lg shadow hover:shadow-lg transition cursor-pointer"
              >
                <div className="flex flex-wrap items-start gap-3 sm:gap-4">
                  {invoice.status !== 'void' && (
                    <div
                      onClick={(e) => { e.stopPropagation(); toggleSelect(invoice.id); }}
                      className="flex-none flex items-center pt-1"
                    >
                      <input
                        type="checkbox"
                        checked={selectedIds.has(invoice.id)}
                        onChange={() => {}}
                        title="Select for bulk send"
                      />
                    </div>
                  )}
                  <div className="flex-none w-24">
                    <p className="text-xs text-gray-600 uppercase">Invoice #</p>
                    <p className="font-semibold break-words">{invoice.invoice_number}</p>
                    {!invoice.vat_enabled && (
                      <span className="inline-block text-[10px] font-semibold text-red-700 bg-red-100 px-1.5 py-0.5 rounded mt-1">
                        NON-VAT
                      </span>
                    )}
                  </div>
                  {(invoice.stock_code || invoice.job_number) && (
                    <div className="flex-none w-24 sm:w-28">
                      {invoice.stock_code ? (
                        <>
                          <p className="text-xs text-gray-600 uppercase">Stock #</p>
                          <p className="font-semibold break-words">{invoice.stock_code}</p>
                          {invoice.job_number && (
                            <p className="text-[10px] text-gray-500 break-words">Job: {invoice.job_number}</p>
                          )}
                        </>
                      ) : (
                        <>
                          <p className="text-xs text-gray-600 uppercase">Job #</p>
                          <p className="font-semibold break-words">{invoice.job_number}</p>
                        </>
                      )}
                    </div>
                  )}
                  {(invoice.device_brand || invoice.device_model) && (
                    <div className="flex-none w-32">
                      <p className="text-xs text-gray-600 uppercase">Device</p>
                      <p className="font-semibold break-words">{invoice.device_brand} {invoice.device_model}</p>
                    </div>
                  )}
                  <div className="flex-1 min-w-[10rem] basis-48">
                    <p className="text-xs text-gray-600 uppercase">Customer</p>
                    <p className="font-semibold break-words">{invoice.customer_name}</p>
                  </div>
                  <div className="flex-none w-24">
                    <p className="text-xs text-gray-600 uppercase">Repair Result</p>
                    {invoice.job_id ? (
                      <span className={`inline-block px-3 py-1 rounded-full text-sm font-semibold ${jobResultBadgeClass(invoice.job_result)}`}>
                        {invoice.job_result ? jobResultLabel(invoice.job_result) : 'Pending'}
                      </span>
                    ) : (
                      <span className="text-sm text-gray-400">—</span>
                    )}
                  </div>
                  <div className="flex-none w-32">
                    <PaymentStatusControl
                      invoiceId={invoice.id}
                      status={invoice.status}
                      amountRemaining={parseFloat(invoice.amount_remaining ?? invoice.total_amount)}
                      dueDate={invoice.due_date}
                      onChanged={refetch}
                    />
                  </div>
                  {invoice.status !== 'paid' && (
                    <div className="flex-none w-24">
                      <p className="text-xs text-gray-600 uppercase">Due Date</p>
                      <p className="font-semibold whitespace-nowrap">{formatDate(invoice.due_date)}</p>
                    </div>
                  )}
                  <div className="flex-none text-right ml-auto">
                    <p className="text-xs text-gray-600 uppercase">Remaining</p>
                    <p className="font-bold text-primary text-lg whitespace-nowrap">{formatCurrency(invoice.amount_remaining)}</p>
                  </div>
                </div>

                {invoice.approved_by && (
                  <p className="text-[10px] text-gray-500">
                    Approved by {invoice.approved_by} on {formatDateTime(invoice.approved_at)}
                  </p>
                )}

                <div
                  className="flex gap-2 pt-3 mt-3 border-t items-start flex-wrap"
                  onClick={(e) => e.stopPropagation()}
                >
                  <div className="flex flex-col items-start">
                    {invoice.status !== 'void' && (
                      <button
                        onClick={() => navigate(`/invoices/${invoice.id}/send`)}
                        className="text-xs px-3 py-1 bg-gray-200 text-gray-800 rounded hover:bg-gray-300"
                      >
                        Send Email
                      </button>
                    )}
                    {invoice.last_emailed_at && (
                      <span className="text-[10px] text-gray-500 mt-0.5">Emailed {formatDate(invoice.last_emailed_at)}</span>
                    )}
                  </div>
                  {invoice.status !== 'void' && ['sent', 'partial'].includes(invoice.status) && (
                    <div className="flex flex-col items-start">
                      <button
                        onClick={() => handleRemind(invoice.id)}
                        disabled={reminderBusy === invoice.id}
                        className="text-xs px-3 py-1 bg-orange-100 text-orange-800 rounded hover:bg-orange-200"
                      >
                        {reminderBusy === invoice.id ? 'Sending...' : 'Send Reminder'}
                      </button>
                      {invoice.last_reminded_at && (
                        <span className="text-[10px] text-gray-500 mt-0.5">Sent {formatDate(invoice.last_reminded_at)}</span>
                      )}
                    </div>
                  )}
                  <DocumentActions
                    compact
                    fetchPdf={() => apiClient.getInvoicePdf(invoice.id)}
                    pdfUrl={`/api/v4/invoices/${invoice.id}/pdf?token=${localStorage.getItem('auth_token') || ''}`}
                    filename={formatPdfFilename(invoice.customer_name, invoice.invoice_number, invoice.stock_code)}
                    onTrack={(action) =>
                      apiClient.trackInvoiceActivity(invoice.id, action === 'print' ? 'downloaded' : 'shared')
                    }
                  />
                  <button
                    onClick={() => handleDelete(invoice)}
                    disabled={deleteBusy === invoice.id}
                    className="text-xs px-3 py-1 bg-red-100 text-red-800 rounded hover:bg-red-200 ml-auto"
                  >
                    {deleteBusy === invoice.id ? 'Deleting...' : 'Delete'}
                  </button>
                </div>

                {invoice.status !== 'paid' && invoice.status !== 'void' && deliveryStatusText(invoice) && (
                  <p className="text-xs text-gray-500 mt-2">{deliveryStatusText(invoice)}</p>
                )}
              </div>
            ))}
          </div>
        )}
      </div>

      {showBulkModal && (
        <div
          className="fixed inset-0 bg-black bg-opacity-40 flex items-center justify-center z-50 p-4"
          onClick={() => !bulkSending && setShowBulkModal(false)}
        >
          <div
            className="bg-white rounded-lg shadow-xl p-6 w-full max-w-lg max-h-[85vh] overflow-y-auto"
            onClick={(e) => e.stopPropagation()}
          >
            <h3 className="text-lg font-bold mb-1">Bulk Send Invoices</h3>

            {bulkResults ? (
              <>
                <p className="text-sm text-gray-600 mb-3">Send complete:</p>
                <div className="space-y-2 mb-4">
                  {bulkResults.map((r: any, idx: number) => (
                    <div
                      key={idx}
                      className={`text-sm p-2 rounded border ${r.sent ? 'bg-green-50 border-green-300 text-green-800' : 'bg-red-50 border-red-300 text-red-800'}`}
                    >
                      <span className="font-semibold">{r.customer_name}</span> — {r.invoice_count} invoice(s):{' '}
                      {r.sent ? 'Sent ✓' : `Failed (${r.reason})`}
                    </div>
                  ))}
                </div>
                <Button type="button" variant="primary" className="w-full" onClick={() => setShowBulkModal(false)}>
                  Close
                </Button>
              </>
            ) : (
              <>
                <p className="text-sm text-gray-600 mb-3">
                  One email per customer, with all their selected invoices attached as PDFs.
                </p>
                <div className="space-y-1 mb-4 max-h-40 overflow-y-auto border rounded p-2 bg-gray-50">
                  {Object.entries(selectedByCustomer).map(([customerName, invs]) => (
                    <div key={customerName} className="text-sm">
                      <span className="font-semibold">{customerName}</span>{' '}
                      <span className="text-gray-600">
                        — {invs.map((i: any) => i.invoice_number).join(', ')} (
                        {formatCurrency(invs.reduce((sum: number, i: any) => sum + parseFloat(i.amount_remaining || 0), 0))} due)
                      </span>
                    </div>
                  ))}
                </div>

                <label className="block text-sm font-medium text-gray-700 mb-1">Summary Message</label>
                <textarea
                  className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm mb-4"
                  rows={4}
                  placeholder="e.g. Hi, here are your outstanding invoices for checklist work completed this month..."
                  value={bulkMessage}
                  onChange={(e) => setBulkMessage(e.target.value)}
                  onBlur={(e) => setBulkMessage(toTitleCase(e.target.value))}
                  disabled={bulkSending}
                />

                {bulkError && (
                  <div className="mb-3 p-2 bg-red-100 border border-red-400 text-red-700 rounded text-sm">{bulkError}</div>
                )}

                <div className="flex gap-2">
                  <Button type="button" variant="primary" className="flex-1" disabled={bulkSending} onClick={handleBulkSend}>
                    {bulkSending ? 'Sending...' : `Send to ${Object.keys(selectedByCustomer).length} Customer(s)`}
                  </Button>
                  <Button type="button" variant="secondary" onClick={() => setShowBulkModal(false)} disabled={bulkSending}>
                    Cancel
                  </Button>
                </div>
              </>
            )}
          </div>
        </div>
      )}
    </Layout>
  );
}
