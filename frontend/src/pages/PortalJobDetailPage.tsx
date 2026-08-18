import { useEffect, useRef, useState } from 'react';
import { useParams, useNavigate, useSearchParams } from 'react-router-dom';
import { PortalLayout } from '../components/PortalLayout';
import { DocumentActions } from '../components/DocumentActions';
import { Button } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, formatDate, jobStatusLabel, quoteStatusLabel, toTitleCase, formatPdfFilename, daysSince } from '../lib/format';

// Mirrors the data-loss clause in backend-php/utils/DocumentRenderer.php's
// DISCLAIMER_COMMON -- kept as a visually separate block here per explicit instruction,
// rather than buried in the general disclaimer paragraph.
const DATA_LOSS_DISCLAIMER =
  'Burn Computers is not responsible for data loss. Customers must keep their own backups ' +
  'before any repair, diagnostic, software work, reload, upgrade or data transfer.';

function hoursLabel(hours: number | null) {
  if (hours === null) return '—';
  if (hours < 24) return `${hours.toFixed(1)} hrs`;
  return `${(hours / 24).toFixed(1)} days`;
}

const MESSAGE_EDIT_WINDOW_MS = 5 * 60 * 1000;

export function PortalJobDetailPage() {
  const { jobId } = useParams<{ jobId: string }>();
  const navigate = useNavigate();
  const [decidingQuoteId, setDecidingQuoteId] = useState<number | null>(null);
  const [messageText, setMessageText] = useState('');
  const [sendingMessage, setSendingMessage] = useState(false);
  const [editingMessageId, setEditingMessageId] = useState<number | null>(null);
  const [editText, setEditText] = useState('');
  const [savingEdit, setSavingEdit] = useState(false);
  const [searchParams] = useSearchParams();
  const highlightedMessageId = searchParams.get('msg');
  const messageRefs = useRef<Record<number, HTMLDivElement | null>>({});
  // The 5-minute edit window has to expire on its own while the page sits open, not just on
  // next render -- this just forces a re-check periodically.
  const [, forceTick] = useState(0);

  const customerName = localStorage.getItem('portal_customer_name') || 'Customer';
  const token = localStorage.getItem('auth_token') || '';

  const { data: job, isLoading, error: jobError, refetch } = useQuery<any>(() => apiClient.getPortalJob(jobId!), [jobId]);
  const { data: messages, refetch: refetchMessages } = useQuery<any[]>(() => apiClient.getPortalJobMessages(jobId!), [jobId]);

  useEffect(() => {
    const interval = setInterval(() => forceTick((t) => t + 1), 15000);
    return () => clearInterval(interval);
  }, []);

  useEffect(() => {
    if (!highlightedMessageId || !messages) return;
    const el = messageRefs.current[Number(highlightedMessageId)];
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }, [highlightedMessageId, messages]);

  const handleSendMessage = async () => {
    if (!messageText.trim()) return;
    setSendingMessage(true);
    try {
      await apiClient.sendPortalJobMessage(jobId!, messageText.trim());
      setMessageText('');
      refetchMessages();
    } finally {
      setSendingMessage(false);
    }
  };

  const canEditMessage = (m: any) => m.sender_type === 'customer' && Date.now() - new Date(m.created_at).getTime() < MESSAGE_EDIT_WINDOW_MS;

  const handleStartEdit = (m: any) => {
    setEditingMessageId(m.id);
    setEditText(m.message);
  };

  const handleCancelEdit = () => {
    setEditingMessageId(null);
    setEditText('');
  };

  const handleSaveEdit = async (messageId: number) => {
    if (!editText.trim()) return;
    setSavingEdit(true);
    try {
      await apiClient.updatePortalJobMessage(jobId!, messageId, editText.trim());
      setEditingMessageId(null);
      setEditText('');
      refetchMessages();
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Failed to update message');
    } finally {
      setSavingEdit(false);
    }
  };

  if (isLoading) return <PortalLayout><p className="text-gray-600">Loading...</p></PortalLayout>;
  if (!job) {
    return (
      <PortalLayout>
        <Button type="button" variant="secondary" className="mb-4 text-sm" onClick={() => navigate('/portal')}>
          ← Back
        </Button>
        <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded text-sm">
          {jobError || 'Could not load this job.'}
          <button type="button" onClick={refetch} className="ml-2 underline font-semibold">Retry</button>
        </div>
      </PortalLayout>
    );
  }

  const decidingQuote = (job.quotes || []).find((q: any) => q.id === decidingQuoteId);

  return (
    <PortalLayout>
      <Button type="button" variant="secondary" className="mb-4 text-sm" onClick={() => navigate('/portal')}>
        ← Back
      </Button>

      <div className="bg-white p-6 rounded-lg shadow mb-6">
        <h1 className="text-2xl font-bold mb-1">{job.device_brand} {job.device_model}</h1>
        <p className="text-gray-500 mb-4">{job.job_number} • Serial {job.device_serial_number || '—'}</p>

        <div className="grid grid-cols-2 gap-4 text-sm">
          <div>
            <p className="text-gray-600">Status</p>
            <p className="font-semibold">{jobStatusLabel(job.status)}</p>
            {job.status === 'in-progress' && job.in_progress_since && (
              <p className="text-xs text-gray-500 mt-0.5">Day {daysSince(job.in_progress_since)}</p>
            )}
            {job.approved_by && (
              <p className="text-xs text-gray-500 mt-0.5">Approved by {job.approved_by} on {formatDate(job.approved_at)}</p>
            )}
          </div>
          <div><p className="text-gray-600">Received</p><p className="font-semibold">{formatDate(job.intake_date)}</p></div>
        </div>

        {job.customer_notes && (
          <div className="mt-4 pt-4 border-t">
            <p className="text-gray-600 text-sm mb-1">Notes From Burn Computers</p>
            <p className="text-gray-800 whitespace-pre-wrap">{job.customer_notes}</p>
          </div>
        )}

        {job.turnaround && (job.turnaround.total_hours !== null || job.turnaround.intake_to_decision_hours !== null) && (
          <div className="mt-4 pt-4 border-t grid grid-cols-2 gap-3 text-sm">
            <h3 className="col-span-2 text-xs font-semibold uppercase text-gray-500">Turnaround</h3>
            {job.turnaround.intake_to_decision_hours !== null && (
              <div><p className="text-gray-600">Time to approve/decline quote</p><p className="font-semibold">{hoursLabel(job.turnaround.intake_to_decision_hours)}</p></div>
            )}
            {job.turnaround.decision_to_ready_hours !== null && (
              <div><p className="text-gray-600">Repair time</p><p className="font-semibold">{hoursLabel(job.turnaround.decision_to_ready_hours)}</p></div>
            )}
            {job.turnaround.waiting_for_parts_hours !== null && (
              <div><p className="text-gray-600">Waiting for parts</p><p className="font-semibold">{hoursLabel(job.turnaround.waiting_for_parts_hours)}</p></div>
            )}
            {job.turnaround.total_hours !== null && (
              <div><p className="text-gray-600">Total time (received → returned)</p><p className="font-semibold">{hoursLabel(job.turnaround.total_hours)}</p></div>
            )}
          </div>
        )}

        {job.checklist_fee_status === 'requested' && (
          <div className="mt-4 p-3 bg-pink-50 border border-pink-200 rounded text-sm">
            A full diagnostic checklist (R100) has been requested for this device.
          </div>
        )}
      </div>

      <h2 className="text-lg font-bold mb-3">Quotes</h2>
      <div className="space-y-3 mb-6">
        {(job.quotes || []).length === 0 && <p className="text-gray-500 text-sm">No quotes yet.</p>}
        {(job.quotes || []).map((q: any) => (
          <div key={q.id} className="bg-white p-4 rounded-lg shadow">
            <div className="flex items-center justify-between">
              <div>
                <p className="font-semibold">
                  {q.quote_number} — {q.total_amount === null ? <span className="text-amber-600">Awaiting Option Choice</span> : formatCurrency(q.total_amount)}
                </p>
                <p className="text-sm text-gray-600">
                  {job.status === 're_quote_pending' && ['pending_approval', 'sent', 'draft'].includes(q.status)
                    ? 'Pending Re-Approval'
                    : quoteStatusLabel(q.status)}
                </p>
              </div>
              <div className="flex gap-2 items-center">
                <DocumentActions
                  fetchPdf={() => apiClient.getPortalQuotePdf(q.id)}
                  pdfUrl={`/api/v4/portal/quotes/${q.id}/pdf?token=${token}`}
                  filename={formatPdfFilename(job?.customer_name, q.quote_number, job?.stock_code)}
                  showLabels
                  hideShare
                />
                {['pending_approval', 'sent', 'draft'].includes(q.status) && (
                  <Button type="button" variant="primary" className="text-sm" onClick={() => setDecidingQuoteId(q.id)}>
                    {job.status === 're_quote_pending' ? 'Deny / Re-Approve' : 'Approve / Decline'}
                  </Button>
                )}
              </div>
            </div>
          </div>
        ))}
      </div>

      <h2 className="text-lg font-bold mb-3">Invoices</h2>
      <div className="space-y-3">
        {(job.invoices || []).length === 0 && <p className="text-gray-500 text-sm">No invoices yet.</p>}
        {(job.invoices || []).map((i: any) => (
          <div key={i.id} className="bg-white p-4 rounded-lg shadow flex items-center justify-between">
            <div>
              <p className="font-semibold">{i.invoice_number} — {formatCurrency(i.total_amount)}</p>
              <p className="text-sm text-gray-600 capitalize">{i.status}</p>
            </div>
            <DocumentActions
              fetchPdf={() => apiClient.getPortalInvoicePdf(i.id)}
              pdfUrl={`/api/v4/portal/invoices/${i.id}/pdf?token=${token}`}
              filename={formatPdfFilename(job?.customer_name, i.invoice_number, job?.stock_code)}
              showLabels
              hideShare
            />
          </div>
        ))}
      </div>

      <h2 className="text-lg font-bold mb-3 mt-6">Messages</h2>
      <div className="bg-white p-4 rounded-lg shadow">
        {!messages || messages.length === 0 ? (
          <p className="text-gray-500 text-sm mb-4">No messages yet. Ask us a question about this job below.</p>
        ) : (
          <div className="space-y-3 mb-4 max-h-96 overflow-y-auto">
            {messages.map((m: any) => (
              <div
                key={m.id}
                ref={(el) => { messageRefs.current[m.id] = el; }}
                className={`flex ${m.sender_type === 'customer' ? 'justify-end' : 'justify-start'}`}
              >
                <div className={`max-w-[75%] flex flex-col ${m.sender_type === 'customer' ? 'items-end' : 'items-start'}`}>
                  {editingMessageId === m.id ? (
                    <div className="w-full">
                      <textarea
                        value={editText}
                        onChange={(e) => setEditText(e.target.value)}
                        rows={2}
                        disabled={savingEdit}
                        className="w-full border border-success rounded-md px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-success"
                      />
                      <div className="flex justify-end gap-2 mt-1">
                        <button type="button" onClick={handleCancelEdit} className="text-[11px] text-gray-500 hover:underline">
                          Cancel
                        </button>
                        <button
                          type="button"
                          onClick={() => handleSaveEdit(m.id)}
                          disabled={savingEdit || !editText.trim()}
                          className="text-[11px] text-success font-semibold hover:underline disabled:opacity-50"
                        >
                          {savingEdit ? 'Saving...' : 'Save'}
                        </button>
                      </div>
                    </div>
                  ) : (
                    <div
                      className={`px-3 py-2 rounded-lg ${
                        m.sender_type === 'customer' ? 'bg-success text-white rounded-br-none' : 'bg-primary text-white rounded-bl-none'
                      } ${String(m.id) === highlightedMessageId ? 'ring-4 ring-yellow-300' : ''}`}
                    >
                      <p className="text-sm whitespace-pre-wrap">{m.message}</p>
                    </div>
                  )}
                  <span className="flex items-center gap-1.5 text-[11px] text-gray-500 mt-0.5 px-1">
                    {m.sender_name} &middot; {formatDate(m.created_at)}
                    {m.edited_at && <span className="italic"> &middot; edited</span>}
                    {m.sender_type === 'customer' && <PortalReadTicks read={!!m.read_by_staff} />}
                    {canEditMessage(m) && editingMessageId !== m.id && (
                      <button type="button" onClick={() => handleStartEdit(m)} className="text-success hover:underline">
                        Edit
                      </button>
                    )}
                  </span>
                </div>
              </div>
            ))}
          </div>
        )}

        <div className="border-t pt-4">
          <textarea
            value={messageText}
            onChange={(e) => setMessageText(e.target.value)}
            onBlur={(e) => setMessageText(toTitleCase(e.target.value))}
            rows={2}
            placeholder="Ask a question about this job..."
            disabled={sendingMessage}
            className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm"
          />
          <div className="flex justify-end mt-2">
            <Button type="button" variant="primary" onClick={handleSendMessage} disabled={sendingMessage || !messageText.trim()}>
              {sendingMessage ? 'Sending...' : 'Send'}
            </Button>
          </div>
        </div>
      </div>

      {decidingQuote && (
        <QuoteDecisionModal
          quote={decidingQuote}
          jobId={job.id}
          isReApproval={job.status === 're_quote_pending'}
          onClose={() => setDecidingQuoteId(null)}
          onDone={() => { setDecidingQuoteId(null); refetch(); }}
        />
      )}
    </PortalLayout>
  );
}

function QuoteDecisionModal({ quote, jobId, isReApproval, onClose, onDone }: { quote: any; jobId: number; isReApproval: boolean; onClose: () => void; onDone: () => void }) {
  const activeStaffName = localStorage.getItem('portal_staff_name') || '';
  const activeStaffPin = localStorage.getItem('portal_staff_pin') || '';
  const [staffName, setStaffName] = useState(activeStaffName);
  const [pin, setPin] = useState(activeStaffPin);
  const [reason, setReason] = useState('');
  const [checklistFee, setChecklistFee] = useState(false);
  const [agreed, setAgreed] = useState(false);
  const [error, setError] = useState('');
  const [submitting, setSubmitting] = useState(false);

  // A quote with 2+ repair-option bundles has no total until the client picks one -- see
  // QuotesController::syncFromRepairs(). Each item carries its own option_number.
  const lineItems: any[] = (() => {
    try {
      return typeof quote.line_items_json === 'string' ? JSON.parse(quote.line_items_json) : quote.line_items_json || [];
    } catch {
      return [];
    }
  })();
  const optionGroups = lineItems.reduce((acc: Record<number, any[]>, item: any) => {
    const opt = item.option_number || 1;
    (acc[opt] = acc[opt] || []).push(item);
    return acc;
  }, {});
  const optionNumbers = Object.keys(optionGroups).map(Number).sort((a, b) => a - b);
  const needsOptionChoice = quote.total_amount === null && optionNumbers.length > 1;
  const [selectedOption, setSelectedOption] = useState<number | null>(null);

  const { data: staff } = useQuery<any[]>(() => apiClient.getPortalStaff(), []);

  const approveLabel = isReApproval ? 'Re-Approve' : 'Approve';

  const submit = async (decision: 'approve' | 'decline') => {
    setError('');
    if (!staffName || !pin) { setError('Select your name and enter your PIN.'); return; }
    if (!agreed) { setError('Please confirm you agree to the disclaimer below.'); return; }
    if (decision === 'approve' && needsOptionChoice && !selectedOption) { setError('Please choose an option first.'); return; }
    setSubmitting(true);
    try {
      const body: any = { staff_name: staffName, pin, checklist_fee_requested: checklistFee };
      if (decision === 'decline') body.reason = reason;
      if (decision === 'approve' && needsOptionChoice) body.selected_option_number = selectedOption;
      if (decision === 'approve') await apiClient.approvePortalQuote(quote.id, body);
      else await apiClient.declinePortalQuote(quote.id, body);
      onDone();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Something went wrong');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
      <div className="bg-white rounded-lg shadow-lg w-full max-w-lg p-6 max-h-[90vh] overflow-y-auto">
        <h2 className="text-lg font-bold mb-4">{isReApproval ? 'Re-Approve or Deny' : 'Approve or Decline'} {quote.quote_number}</h2>
        {isReApproval && (
          <div className="mb-4 p-3 bg-amber-50 border border-amber-300 rounded text-sm text-amber-900">
            This quote was updated after your original approval and needs to be re-approved.
          </div>
        )}

        {error && <div className="mb-4 p-3 bg-red-100 border border-red-400 text-red-700 rounded text-sm">{error}</div>}

        {needsOptionChoice && (
          <div className="mb-4">
            <label className="block text-sm font-medium text-gray-700 mb-2">This repair has more than one option -- please choose one:</label>
            <div className="space-y-2">
              {optionNumbers.map((optionNumber) => {
                const subtotal = optionGroups[optionNumber].reduce((sum: number, item: any) => sum + (item.amount || item.qty * item.rate || 0), 0);
                return (
                  <label key={optionNumber} className="flex items-start gap-2 p-3 border rounded-md cursor-pointer hover:bg-gray-50">
                    <input
                      type="radio"
                      name="option_choice"
                      className="mt-1"
                      checked={selectedOption === optionNumber}
                      onChange={() => setSelectedOption(optionNumber)}
                    />
                    <span className="flex-1">
                      <span className="block font-semibold">Option {optionNumber} — {formatCurrency(subtotal)}</span>
                      {optionGroups[optionNumber].map((item: any, i: number) => (
                        <span key={i} className="block text-sm text-gray-600">{item.description}</span>
                      ))}
                    </span>
                  </label>
                );
              })}
            </div>
          </div>
        )}

        <div className="mb-4">
          <label className="block text-sm font-medium text-gray-700 mb-1">Your Name</label>
          <select value={staffName} onChange={(e) => setStaffName(e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm">
            <option value="">-- Select --</option>
            {(staff || []).filter((s) => s.customer_id === quote.customer_id).map((s) => (
              <option key={s.id} value={s.name}>{s.name}</option>
            ))}
          </select>
        </div>

        <div className="mb-4">
          <label className="block text-sm font-medium text-gray-700 mb-1">PIN</label>
          <input
            type="password"
            inputMode="numeric"
            value={pin}
            onChange={(e) => setPin(e.target.value)}
            className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm"
          />
        </div>

        <div className="mb-4 p-3 bg-gray-50 rounded border">
          <label className="flex items-start gap-2 text-sm">
            <input type="checkbox" className="mt-1" checked={checklistFee} onChange={(e) => setChecklistFee(e.target.checked)} />
            <span>
              Would you like us to run a <strong>full diagnostic checklist</strong> on your device? This checks for
              any other issues beyond what's covered in this quote — <strong>R100</strong>, charged in addition to
              the repair cost, whether or not you approve this quote. You'll have 15 minutes to cancel this request
              after confirming.
            </span>
          </label>
        </div>

        <div className="mb-4">
          <label className="block text-sm font-medium text-gray-700 mb-1">Reason (only needed if declining)</label>
          <textarea value={reason} onChange={(e) => setReason(e.target.value)} onBlur={(e) => setReason(toTitleCase(e.target.value))} rows={2} className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm" />
        </div>

        <div className="mb-4 p-3 bg-yellow-50 border border-yellow-300 rounded text-sm">
          <p className="font-semibold mb-1">Data & Liability Disclaimer</p>
          <p className="text-gray-700">{DATA_LOSS_DISCLAIMER}</p>
          <label className="flex items-start gap-2 mt-2">
            <input type="checkbox" className="mt-1" checked={agreed} onChange={(e) => setAgreed(e.target.checked)} />
            <span>By approving or declining this repair, I agree to this and the rest of Burn Computers' disclaimer.</span>
          </label>
        </div>

        <div className="flex gap-3">
          <Button type="button" variant="primary" className="flex-1" disabled={submitting} onClick={() => submit('approve')}>
            {approveLabel}
          </Button>
          <Button type="button" variant="danger" className="flex-1" disabled={submitting} onClick={() => submit('decline')}>
            {isReApproval ? 'Deny' : 'Decline'}
          </Button>
          <Button type="button" variant="secondary" disabled={submitting} onClick={onClose}>
            Cancel
          </Button>
        </div>
      </div>
    </div>
  );
}

// WhatsApp-style receipt: one gray check while unread, two green checks once staff has opened
// the thread (read_by_staff) -- shown only on the customer's own sent messages.
function PortalReadTicks({ read }: { read: boolean }) {
  return (
    <svg width="16" height="11" viewBox="0 0 16 11" className={read ? 'text-success' : 'text-gray-400'} aria-label={read ? 'Read' : 'Sent'}>
      <path d="M1 5.5L4 8.5L9.5 1.5" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
      {read && <path d="M5.5 5.5L8.5 8.5L15 1" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />}
    </svg>
  );
}
