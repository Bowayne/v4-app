import { useState, useEffect } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { SelectField, TextField, TextareaField, Button } from '../components/FormFields';
import { LineItemsEditor, LineItem } from '../components/LineItemsEditor';
import { DocumentActions } from '../components/DocumentActions';
import { OwnerInfoToggle } from '../components/OwnerInfoToggle';
import { useAuth } from '../contexts/AuthContext';
import { hasInternalNotesAccess } from '../lib/permissions';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, formatDateTime, formatPdfFilename, normalizeLineItem, toTitleCase, JOB_RESULT_LABELS } from '../lib/format';

export function EditInvoicePage() {
  const { invoiceId } = useParams<{ invoiceId: string }>();
  const navigate = useNavigate();
  const { permissions } = useAuth();
  const canSeeInternalNotes = hasInternalNotesAccess(permissions);

  const { data: invoice, isLoading } = useQuery<any>(() => apiClient.getInvoice(invoiceId!), [invoiceId]);

  // "Fault Reported" and "Work Done" on the PDF come from the linked job's customer_complaint
  // and result columns, not from the invoice itself -- there was no way to edit them from here
  // even though they're right there on the document (confirmed 2026-08-12, user: "i cannot see
  // all the things that is on the pdf"). Jobs and Quotes both read the exact same job columns
  // for their own PDFs (see QuotesController's job_customer_complaint/job_result join), so
  // saving here through apiClient.updateJob() automatically reflects on both -- no separate
  // sync needed, there's only ever one copy of this data.
  const { data: job } = useQuery<any>(
    () => apiClient.getJob(invoice.job_id),
    [invoice?.job_id],
    { skip: !invoice?.job_id }
  );

  const [lineItems, setLineItems] = useState<LineItem[]>([]);
  const [discountType, setDiscountType] = useState('fixed');
  const [discountAmount, setDiscountAmount] = useState('0');
  const [dueDate, setDueDate] = useState('');
  const [notes, setNotes] = useState('');
  const [subject, setSubject] = useState('');
  const [internalNotes, setInternalNotes] = useState('');
  const [status, setStatus] = useState('sent');
  const [customerComplaint, setCustomerComplaint] = useState('');
  const [result, setResult] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  const financialsLocked = parseFloat(invoice?.amount_paid || '0') > 0;

  useEffect(() => {
    if (!invoice) return;
    let items: any[] = [];
    try {
      items = typeof invoice.line_items_json === 'string' ? JSON.parse(invoice.line_items_json) : invoice.line_items_json || [];
    } catch {
      items = [];
    }
    setLineItems(items.map(normalizeLineItem));
    setDiscountType(invoice.discount_type || 'fixed');
    setDiscountAmount(String(invoice.discount_amount ?? '0'));
    setDueDate(invoice.due_date || (invoice.invoice_date || ''));
    setNotes(invoice.notes || '');
    setSubject(invoice.subject || '');
    setInternalNotes(invoice.internal_notes || '');
    setStatus(invoice.status === 'draft' ? 'sent' : (invoice.status || 'sent'));
  }, [invoice]);

  useEffect(() => {
    if (!job) return;
    setCustomerComplaint(job.customer_complaint || '');
    setResult(job.result || '');
  }, [job]);

  const subtotal = lineItems.reduce((sum, item) => sum + (item.amount || 0), 0);
  const discount = discountType === 'percentage' ? (subtotal * parseFloat(discountAmount || '0')) / 100 : parseFloat(discountAmount || '0');
  const total = subtotal - discount;

  const handleDelete = async () => {
    if (!window.confirm(`Delete invoice ${invoice.invoice_number}? This cannot be undone.`)) return;
    setSubmitting(true);
    setError('');
    try {
      await apiClient.deleteInvoice(invoiceId!);
      navigate(-1);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to delete invoice');
      setSubmitting(false);
    }
  };

  const handleSave = async () => {
    setSubmitting(true);
    setError('');
    try {
      const payload: any = { due_date: dueDate || undefined, notes, subject, status };
      // Only sent by someone who can actually see the current value -- a non-Technical
      // staff member's blank local state (field hidden from them) must never overwrite it.
      if (canSeeInternalNotes) {
        payload.internal_notes = internalNotes;
      }
      if (!financialsLocked) {
        payload.line_items_json = lineItems.filter((i) => i.description.trim());
        payload.discount_type = discountType;
        payload.discount_amount = parseFloat(discountAmount || '0');
      }
      await apiClient.updateInvoice(invoiceId!, payload);
      if (invoice.job_id) {
        await apiClient.updateJob(invoice.job_id, { customer_complaint: toTitleCase(customerComplaint), result: result || null });
      }
      navigate(-1);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save invoice');
    } finally {
      setSubmitting(false);
    }
  };

  if (isLoading || !invoice) return <Layout><div>Loading...</div></Layout>;

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <div className="flex items-center justify-between mb-2">
          <h1 className="text-3xl font-bold">Edit Invoice {invoice.invoice_number}</h1>
          <div className="flex items-center gap-2">
            <Button type="button" variant="primary" disabled={submitting} onClick={handleSave}>
              {submitting ? 'Saving...' : 'Save Changes'}
            </Button>
            <DocumentActions
              fetchPdf={() => apiClient.getInvoicePdf(invoiceId!)}
              pdfUrl={`/api/v4/invoices/${invoiceId}/pdf?token=${localStorage.getItem('auth_token') || ''}`}
              filename={formatPdfFilename(invoice.customer_name, invoice.invoice_number, invoice.stock_code)}
              onTrack={(action) => apiClient.trackInvoiceActivity(invoiceId!, action === 'print' ? 'downloaded' : 'shared')}
              onEmail={() => navigate(`/invoices/${invoiceId}/send`)}
            />
          </div>
        </div>
        <div className="mb-6">
          <p className="text-sm text-gray-600">{invoice.customer_name}</p>
          <OwnerInfoToggle
            customerId={invoice.customer_id}
            ownerCustomerId={invoice.customer_owner_customer_id}
            ownerName={invoice.owner_name}
            branchName={invoice.branch_customer_name}
            initialValue={!!invoice.customer_use_owner_info_on_documents}
          />
          {invoice.approved_by && (
            <p className="text-[10px] text-gray-500 mt-1">
              Approved by {invoice.approved_by} on {formatDateTime(invoice.approved_at)}
            </p>
          )}
        </div>

        {error && <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>}

        {financialsLocked && (
          <div className="mb-4 p-3 bg-yellow-50 border border-yellow-300 rounded text-sm text-yellow-800">
            A payment has already been recorded against this invoice (R{invoice.amount_paid} paid), so line items and
            discount are frozen to protect the payment record. Status, due date, and notes can still be changed.
          </div>
        )}

        <div className="bg-white p-6 rounded-lg shadow">
          <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <SelectField label="Status" value={status} onChange={(e) => setStatus(e.target.value)} disabled={submitting}>
              <option value="draft">Draft</option>
              <option value="sent">Unpaid</option>
              <option value="partial">Partial</option>
              <option value="paid">Paid</option>
              <option value="void">Void</option>
            </SelectField>
            <TextField label="Due Date" type="date" value={dueDate} onChange={(e) => setDueDate(e.target.value)} disabled={submitting} />
          </div>

          {invoice.job_id && (
            <div className="mb-6 border-t pt-4">
              <h2 className="text-lg font-semibold mb-1">Device & Job Details</h2>
              <p className="text-xs text-gray-500 mb-4">
                These come from the linked job, not the invoice — editing them here updates the job directly, so the change also shows on the job page and on any quote for this job.
              </p>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <TextareaField
                  label="Fault Reported"
                  titleCase
                  value={customerComplaint}
                  onChange={(e) => setCustomerComplaint(e.target.value)}
                  rows={3}
                  disabled={submitting}
                />
                <SelectField label="Repair Result" value={result} onChange={(e) => setResult(e.target.value)} disabled={submitting}>
                  <option value="">-- Not Set --</option>
                  {Object.keys(JOB_RESULT_LABELS).map((r) => (
                    <option key={r} value={r}>{JOB_RESULT_LABELS[r]}</option>
                  ))}
                </SelectField>
              </div>
            </div>
          )}

          <div className="mb-6 border-t pt-4">
            <h2 className="text-lg font-semibold mb-4">Line Items</h2>
            {financialsLocked ? (
              <div className="space-y-2">
                {lineItems.map((item, idx) => (
                  <div key={idx} className="flex items-center justify-between p-3 bg-gray-50 rounded">
                    <div className="flex-1">
                      <p className="font-medium">{item.description}</p>
                      <p className="text-sm text-gray-600">{item.qty} × {formatCurrency(item.rate)}</p>
                    </div>
                    <p className="font-semibold text-primary">{formatCurrency(item.amount)}</p>
                  </div>
                ))}
              </div>
            ) : (
              <LineItemsEditor items={lineItems} onChange={setLineItems} disabled={submitting} />
            )}
          </div>

          <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 gap-4 border-t pt-4">
            <SelectField label="Discount Type" value={discountType} onChange={(e) => setDiscountType(e.target.value)} disabled={submitting || financialsLocked}>
              <option value="fixed">Fixed Amount (R)</option>
              <option value="percentage">Percentage (%)</option>
            </SelectField>
            <TextField
              label="Discount Amount"
              type="number"
              step="0.01"
              value={discountAmount}
              onChange={(e) => setDiscountAmount(e.target.value)}
              disabled={submitting || financialsLocked}
            />
          </div>

          <div className="mb-6 p-4 bg-blue-50 rounded border-2 border-primary">
            <div className="space-y-2 text-sm">
              <div className="flex justify-between"><span className="text-gray-600">Subtotal</span><span className="font-semibold">{formatCurrency(subtotal)}</span></div>
              {discount > 0 && (
                <div className="flex justify-between text-red-600"><span>Discount</span><span>-{formatCurrency(discount)}</span></div>
              )}
              <div className="pt-2 border-t-2 border-primary flex justify-between text-lg">
                <span className="font-bold">Total</span>
                <span className="font-bold text-primary">{formatCurrency(total)}</span>
              </div>
              <div className="flex justify-between text-gray-600">
                <span>Amount Paid</span><span>{formatCurrency(invoice.amount_paid)}</span>
              </div>
            </div>
          </div>

          <div className="mb-6">
            <TextField
              label="Subject (optional -- shown on the PDF only when filled in)"
              titleCase
              value={subject}
              onChange={(e) => setSubject(e.target.value)}
              disabled={submitting}
              placeholder="Leave blank to omit from the PDF"
            />
            <TextareaField label="Invoice Notes" titleCase value={notes} onChange={(e) => setNotes(e.target.value)} rows={3} disabled={submitting} />
            {canSeeInternalNotes && (
              <TextareaField
                label="Internal Notes (Technical/Admin only -- never shown to the client or on any PDF)"
                titleCase
                value={internalNotes}
                onChange={(e) => setInternalNotes(e.target.value)}
                rows={3}
                disabled={submitting}
              />
            )}
          </div>

          <div className="flex gap-3 border-t pt-4">
            <Button type="button" variant="primary" className="flex-1" disabled={submitting} onClick={handleSave}>
              {submitting ? 'Saving...' : 'Save Changes'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => navigate(-1)} disabled={submitting}>
              Cancel
            </Button>
            {!financialsLocked && (
              <Button type="button" variant="danger" onClick={handleDelete} disabled={submitting}>
                Delete Invoice
              </Button>
            )}
          </div>
        </div>
      </div>
    </Layout>
  );
}
