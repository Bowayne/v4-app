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
import { formatCurrency, formatPdfFilename, normalizeLineItem } from '../lib/format';

export function EditQuotePage() {
  const { quoteId } = useParams<{ quoteId: string }>();
  const navigate = useNavigate();
  const { permissions } = useAuth();
  const canSeeInternalNotes = hasInternalNotesAccess(permissions);

  const { data: quote, isLoading } = useQuery<any>(() => apiClient.getQuote(quoteId!), [quoteId]);

  const [lineItems, setLineItems] = useState<LineItem[]>([]);
  const [status, setStatus] = useState('pending_approval');
  const [discountType, setDiscountType] = useState('fixed');
  const [discountAmount, setDiscountAmount] = useState('0');
  const [description, setDescription] = useState('');
  const [subject, setSubject] = useState('');
  const [internalNotes, setInternalNotes] = useState('');
  const [isDraft, setIsDraft] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');
  const [emailBusy, setEmailBusy] = useState(false);
  const [emailStatus, setEmailStatus] = useState('');

  useEffect(() => {
    if (!quote) return;
    let items: any[] = [];
    try {
      items = typeof quote.line_items_json === 'string' ? JSON.parse(quote.line_items_json) : quote.line_items_json || [];
    } catch {
      items = [];
    }
    setLineItems(items.map(normalizeLineItem));
    setDiscountType(quote.discount_type || 'fixed');
    setDiscountAmount(String(quote.discount_amount ?? '0'));
    setDescription(quote.description || '');
    setSubject(quote.subject || '');
    setInternalNotes(quote.internal_notes || '');
    // Derive from status alone, not the legacy is_draft column -- a quote that's already
    // converted/approved can have a stale is_draft=1 left over from before the backend
    // started forcing is_draft=0 on those transitions (see QuotesController::convertToInvoice/
    // approve). Trusting that stale flag here meant saving *any* edit on such a quote silently
    // reverted status back to 'draft' via handleSave's `status: isDraft ? 'draft' : status`.
    const initialDraft = quote.status === 'draft';
    setIsDraft(initialDraft);
    setStatus(quote.status === 'draft' ? 'pending_approval' : (quote.status || 'pending_approval'));
  }, [quote]);

  const handleDraftToggle = (checked: boolean) => {
    setIsDraft(checked);
    if (checked) {
      setStatus('draft');
    } else if (status === 'draft') {
      setStatus('pending_approval');
    }
  };

  // Groups line items by option_number -- with everything at option 1 (the common case, no
  // real choice being offered), this is just one group and the page behaves exactly as
  // before. 2+ groups means this is a genuine multi-choice quote: no single total until the
  // client picks one (see QuotesController::syncFromRepairs() for the matching server logic).
  const optionGroups: Record<number, LineItem[]> = {};
  lineItems.forEach((item) => {
    const opt = item.option_number || 1;
    (optionGroups[opt] = optionGroups[opt] || []).push(item);
  });
  const optionNumbers = Object.keys(optionGroups).map(Number).sort((a, b) => a - b);
  const isMultiOption = optionNumbers.length > 1;
  const nextOptionNumber = (optionNumbers[optionNumbers.length - 1] || 1) + 1;

  const updateOptionGroup = (optionNumber: number, newGroupItems: LineItem[]) => {
    const otherItems = lineItems.filter((item) => (item.option_number || 1) !== optionNumber);
    setLineItems([...otherItems, ...newGroupItems]);
  };
  const addAnotherOption = () => {
    setLineItems([...lineItems, { description: '', qty: 1, rate: 0, amount: 0, option_number: nextOptionNumber }]);
  };

  const subtotal = isMultiOption ? 0 : lineItems.reduce((sum, item) => sum + (item.amount || 0), 0);
  const discount = discountType === 'percentage' ? (subtotal * parseFloat(discountAmount || '0')) / 100 : parseFloat(discountAmount || '0');
  const total = subtotal - discount;

  const handleSave = async () => {
    setSubmitting(true);
    setError('');
    try {
      const payload: any = {
        line_items_json: lineItems.filter((i) => i.description.trim()),
        discount_type: discountType,
        discount_amount: parseFloat(discountAmount || '0'),
        description,
        subject,
        status: isDraft ? 'draft' : status,
        is_draft: isDraft ? 1 : 0,
      };
      // Only sent by someone who can actually see the current value -- a non-Technical
      // staff member's blank local state (field hidden from them) must never overwrite it.
      if (canSeeInternalNotes) {
        payload.internal_notes = internalNotes;
      }
      await apiClient.updateQuote(quoteId!, payload);
      navigate(-1);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save quote');
    } finally {
      setSubmitting(false);
    }
  };

  const handleEmail = async () => {
    if (emailBusy) return;
    setEmailBusy(true);
    setEmailStatus('');
    try {
      const res = await apiClient.sendQuoteEmail(quoteId!);
      setEmailStatus(`Emailed to ${res.data.data.sent_to}`);
    } catch (err: any) {
      setEmailStatus(err?.response?.data?.message || 'Failed to email quote');
    } finally {
      setEmailBusy(false);
    }
  };

  const handleDelete = async () => {
    if (!window.confirm(`Delete quote ${quote.quote_number}? This cannot be undone.`)) return;
    setSubmitting(true);
    setError('');
    try {
      await apiClient.deleteQuote(quoteId!);
      navigate(-1);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to delete quote');
      setSubmitting(false);
    }
  };

  if (isLoading || !quote) return <Layout><div>Loading...</div></Layout>;

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <div className="flex items-center justify-between mb-2">
          <h1 className="text-3xl font-bold">Edit Quote {quote.quote_number}</h1>
          <div className="flex items-center gap-2">
            <Button type="button" variant="primary" disabled={submitting} onClick={handleSave}>
              {submitting ? 'Saving...' : 'Save Changes'}
            </Button>
            <DocumentActions
              fetchPdf={() => apiClient.getQuotePdf(quoteId!)}
              pdfUrl={`/api/v4/quotes/${quoteId}/pdf?token=${localStorage.getItem('auth_token') || ''}`}
              filename={formatPdfFilename(quote.customer_name, quote.quote_number, quote.stock_code)}
              onEmail={quote.status === 'converted' ? undefined : handleEmail}
            />
          </div>
        </div>
        {(emailBusy || emailStatus) && (
          <p className="text-xs text-gray-500 mb-2 -mt-4">{emailBusy ? 'Sending...' : emailStatus}</p>
        )}
        <div className="mb-6">
          <p className="text-sm text-gray-600">{quote.customer_name}</p>
          <OwnerInfoToggle
            customerId={quote.customer_id}
            ownerCustomerId={quote.customer_owner_customer_id}
            ownerName={quote.owner_name}
            branchName={quote.branch_customer_name}
            initialValue={!!quote.customer_use_owner_info_on_documents}
          />
        </div>

        {(quote.device_brand || quote.device_model || quote.device_serial_number || quote.job_customer_complaint || quote.job_shop_recommendation) && (
          <div className="mb-6 bg-white p-4 rounded-lg shadow grid grid-cols-1 sm:grid-cols-3 gap-4 text-sm">
            <div>
              <p className="text-gray-600">Device</p>
              <p className="font-semibold">{quote.device_brand} {quote.device_model}</p>
              {quote.device_serial_number && <p className="text-gray-600">{quote.device_serial_number}</p>}
            </div>
            <div>
              <p className="text-gray-600">Customer Complaint</p>
              <p className="font-semibold whitespace-pre-wrap">{quote.job_customer_complaint || '—'}</p>
            </div>
            <div>
              <p className="text-gray-600">Shop Found</p>
              <p className="font-semibold whitespace-pre-wrap">{quote.job_shop_recommendation || '—'}</p>
            </div>
          </div>
        )}

        {error && <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>}

        <div className="bg-white p-6 rounded-lg shadow">
          <div className="mb-6 bg-amber-50 p-4 border border-amber-300 rounded-md">
            <label className="flex items-start gap-3 cursor-pointer">
              <input
                type="checkbox"
                checked={isDraft}
                onChange={(e) => handleDraftToggle(e.target.checked)}
                disabled={submitting}
                className="w-4 h-4 text-primary rounded mt-0.5"
              />
              <div>
                <span className="font-semibold text-amber-900 text-sm">Draft Quote (Requires Admin Review)</span>
                <p className="text-xs text-amber-700 mt-0.5">
                  {isDraft
                    ? 'Checked — quote is locked as draft, hidden from client, and job status stays "Being Diagnosed".'
                    : 'Unticked — quote will automatically reflect for client after 15 minutes as "Pending Decision".'}
                </p>
              </div>
            </label>
          </div>

          <div className="mb-6">
            <SelectField label="Status" value={isDraft ? 'draft' : status} onChange={(e) => setStatus(e.target.value)} disabled={submitting || isDraft}>
              <option value="draft">Draft</option>
              <option value="pending_approval">Pending Approval</option>
              <option value="sent">Sent</option>
              <option value="approved">Approved</option>
              <option value="declined">Declined</option>
              <option value="converted">Converted</option>
            </SelectField>
          </div>

          <div className="mb-6 border-t pt-4">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-semibold">Line Items</h2>
              {isMultiOption && (
                <span className="text-xs text-amber-700 bg-amber-50 border border-amber-300 px-2 py-1 rounded">
                  Multiple options -- client must choose one before this can be approved
                </span>
              )}
            </div>
            {optionNumbers.map((optionNumber) => (
              <div key={optionNumber} className={isMultiOption ? 'mb-4 border-2 border-primary/30 rounded-lg p-3' : ''}>
                {isMultiOption && (
                  <div className="flex items-center justify-between mb-2">
                    <h3 className="font-bold text-primary">Option {optionNumber}</h3>
                    <span className="text-sm font-semibold text-primary">
                      {formatCurrency(optionGroups[optionNumber].reduce((sum, item) => sum + (item.amount || 0), 0))}
                    </span>
                  </div>
                )}
                <LineItemsEditor
                  items={optionGroups[optionNumber]}
                  onChange={(items) => updateOptionGroup(optionNumber, items)}
                  optionNumber={optionNumber}
                  disabled={submitting}
                />
              </div>
            ))}
            <button type="button" onClick={addAnotherOption} disabled={submitting} className="mt-1 text-sm text-primary hover:underline">
              + Add Another Option
            </button>
          </div>

          <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 gap-4 border-t pt-4">
            <SelectField label="Discount Type" value={discountType} onChange={(e) => setDiscountType(e.target.value)} disabled={submitting}>
              <option value="fixed">Fixed Amount (R)</option>
              <option value="percentage">Percentage (%)</option>
            </SelectField>
            <TextField
              label="Discount Amount"
              type="number"
              step="0.01"
              value={discountAmount}
              onChange={(e) => setDiscountAmount(e.target.value)}
              disabled={submitting}
            />
          </div>
          {isMultiOption && (
            <p className="mb-6 -mt-3 text-xs text-gray-500">
              This discount applies to whichever option the client ends up choosing — each option above shows its own subtotal before discount.
            </p>
          )}

          {!isMultiOption && (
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
              </div>
            </div>
          )}

          <div className="mb-6">
            <TextField
              label="Subject (optional -- shown on the PDF only when filled in)"
              titleCase
              value={subject}
              onChange={(e) => setSubject(e.target.value)}
              disabled={submitting}
              placeholder="Leave blank to omit from the PDF"
            />
            <TextareaField label="Quote Notes" titleCase value={description} onChange={(e) => setDescription(e.target.value)} rows={3} disabled={submitting} />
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
            {quote.status !== 'converted' && (
              <Button type="button" variant="danger" onClick={handleDelete} disabled={submitting}>
                Delete Quote
              </Button>
            )}
          </div>
        </div>
      </div>
    </Layout>
  );
}
