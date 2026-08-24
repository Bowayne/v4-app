import { useState, useEffect } from 'react';
import { useSearchParams, useNavigate } from 'react-router-dom';
import { z } from 'zod';
import { Layout } from '../components/Layout';
import { SelectField, TextField, TextareaField, Button } from '../components/FormFields';
import { CustomerPicker } from '../components/CustomerPicker';
import { LineItemsEditor, LineItem } from '../components/LineItemsEditor';
import { useForm } from '../hooks/useForm';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, toTitleCase } from '../lib/format';

const quoteSchema = z.object({
  customer_id: z.string().optional(),
  discount_type: z.string().optional(),
  discount_amount: z.string().optional(),
  notes: z.string().optional(),
  subject: z.string().optional(),
});

export function CreateQuotePage() {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const jobId = searchParams.get('jobId');
  const isJobQuote = !!jobId;

  const [lineItems, setLineItems] = useState<LineItem[]>(isJobQuote ? [] : [{ description: '', qty: 1, rate: 0, amount: 0 }]);
  const [totals, setTotals] = useState({ subtotal: 0, discount: 0, tax: 0, total: 0 });

  // Groups line items by option_number -- same pattern as EditQuotePage, so a brand-new quote
  // can be created multi-option from the start instead of needing a follow-up edit. With
  // everything at option 1 (the common case), this is just one group and the page behaves
  // exactly as before.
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

  const { data: job, isLoading: jobLoading } = useQuery<any>(
    () => apiClient.getJob(jobId || ''),
    [jobId],
    { skip: !isJobQuote }
  );

  const { data: repairs } = useQuery<any[]>(
    () => apiClient.getJobRepairs(jobId || ''),
    [jobId],
    { skip: !isJobQuote }
  );

  const [isDraft, setIsDraft] = useState(false);

  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit } = useForm(
    quoteSchema,
    async (data) => {
      const customerId = isJobQuote ? job?.customer_id : data.customer_id;
      if (!customerId) return;
      const cleanItems = lineItems.filter((i) => i.description.trim() && i.amount > 0);
      const quoteData = {
        job_id: isJobQuote ? jobId : null,
        customer_id: customerId,
        line_items_json: cleanItems,
        discount_type: data.discount_type || 'fixed',
        discount_amount: data.discount_amount ? parseFloat(data.discount_amount) : 0,
        description: data.notes,
        subject: data.subject || null,
        is_draft: isDraft ? 1 : 0,
        status: isDraft ? 'draft' : 'pending_approval',
      };
      await apiClient.createQuote(quoteData);
      if (isJobQuote && jobId && !isDraft) {
        await apiClient.updateJob(jobId, { status: 'pending_approval' });
      }
      navigate(-1);
    }
  );

  useEffect(() => {
    if (isJobQuote && repairs && repairs.length > 0) {
      const items = repairs.map((repair: any) => ({
        description: toTitleCase(repair.fault_description),
        qty: 1,
        rate: parseFloat(repair.estimated_cost) || 0,
        amount: parseFloat(repair.estimated_cost) || 0,
      }));
      setLineItems(items);
    }
  }, [repairs, isJobQuote]);

  useEffect(() => {
    const subtotal = lineItems.reduce((sum, item) => sum + (item.amount || 0), 0);
    const discount = parseFloat(values.discount_amount || '0');
    const discountAmount = values.discount_type === 'percentage' ? (subtotal * discount) / 100 : discount;
    const total = subtotal - discountAmount; // VAT disabled — not yet VAT registered
    setTotals({ subtotal, discount: discountAmount, tax: 0, total });
  }, [lineItems, values.discount_amount, values.discount_type]);

  if (jobLoading) return <Layout><div>Loading...</div></Layout>;

  const canSubmit = isJobQuote
    ? lineItems.some((i) => i.description.trim() && i.amount > 0)
    : !!values.customer_id && lineItems.some((i) => i.description.trim() && i.amount > 0);

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <div className="flex items-center justify-between mb-6">
          <h1 className="text-3xl font-bold">
            {isJobQuote ? 'Create Quote (Job)' : 'Create Quote (General)'}
          </h1>
          <Button type="button" variant="secondary" onClick={() => navigate(-1)}>
            ← Back
          </Button>
        </div>

        {submitError && (
          <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{submitError}</div>
        )}

        <form onSubmit={handleSubmit} className="bg-white p-6 rounded-lg shadow">
          {isJobQuote ? (
            <div className="mb-6 p-4 bg-gray-50 rounded">
              <h2 className="text-lg font-semibold mb-3">Quote for</h2>
              <p className="text-gray-800">
                <span className="font-semibold">{job?.customer_name}</span> •{' '}
                <span>{job?.device_brand} {job?.device_model}</span>
              </p>
            </div>
          ) : (
            <div className="mb-6">
              <CustomerPicker
                value={values.customer_id || ''}
                onChange={(id) => handleChange({ target: { name: 'customer_id', value: id } } as any)}
                disabled={isSubmitting}
              />
              <p className="text-xs text-gray-500 mt-2">
                General quote — not linked to any job (e.g. office equipment, networking, call-outs).
              </p>
            </div>
          )}

          <div className="mb-6 bg-amber-50 p-4 border border-amber-300 rounded-md">
            <label className="flex items-start gap-3 cursor-pointer">
              <input
                type="checkbox"
                checked={isDraft}
                onChange={(e) => setIsDraft(e.target.checked)}
                disabled={isSubmitting}
                className="w-4 h-4 text-primary rounded mt-0.5"
              />
              <div>
                <span className="font-semibold text-amber-900 text-sm">Draft Quote (Requires Admin Review)</span>
                <p className="text-xs text-amber-700 mt-0.5">
                  {isDraft
                    ? 'Checked — locked as draft, hidden from client, and job status stays "Being Diagnosed".'
                    : 'Unticked — quote will automatically reflect for client after 15 minutes as "Pending Decision".'}
                </p>
              </div>
            </label>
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
            {isJobQuote && lineItems.length === 0 && (
              <p className="text-sm text-gray-600 mb-2">
                No identified repairs on this job yet — add them below, or from the job details page.
              </p>
            )}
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
                  disabled={isSubmitting}
                />
              </div>
            ))}
            <button type="button" onClick={addAnotherOption} disabled={isSubmitting} className="mt-1 text-sm text-primary hover:underline">
              + Add Another Option
            </button>
          </div>

          <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 gap-4 border-t pt-4">
            <SelectField
              label="Discount Type"
              name="discount_type"
              value={values.discount_type || 'fixed'}
              onChange={handleChange}
              disabled={isSubmitting}
            >
              <option value="fixed">Fixed Amount (R)</option>
              <option value="percentage">Percentage (%)</option>
            </SelectField>

            <TextField
              label="Discount Amount"
              name="discount_amount"
              type="number"
              step="0.01"
              value={values.discount_amount || '0'}
              onChange={handleChange}
              disabled={isSubmitting}
            />
          </div>

          <div className="mb-6 p-3 bg-orange-50 border border-orange-200 rounded text-sm text-orange-800">
            VAT is currently disabled — not yet VAT registered. This will be a <strong>Non-VAT Quote</strong>.
          </div>

          {isMultiOption && (
            <p className="mb-6 -mt-3 text-xs text-gray-500">
              This discount applies to whichever option the client ends up choosing — each option above shows its own subtotal before discount.
            </p>
          )}

          {!isMultiOption && (
            <div className="mb-6 p-4 bg-blue-50 rounded border-2 border-primary">
              <div className="space-y-2 text-sm">
                <div className="flex justify-between">
                  <span className="text-gray-600">Subtotal</span>
                  <span className="font-semibold">{formatCurrency(totals.subtotal)}</span>
                </div>
                {totals.discount > 0 && (
                  <div className="flex justify-between text-red-600">
                    <span>Discount</span>
                    <span>-{formatCurrency(totals.discount)}</span>
                  </div>
                )}
                <div className="pt-2 border-t-2 border-primary flex justify-between text-lg">
                  <span className="font-bold">Total</span>
                  <span className="font-bold text-primary">{formatCurrency(totals.total)}</span>
                </div>
              </div>
            </div>
          )}

          <div className="mb-6">
            <TextField
              label="Subject (optional -- shown on the PDF only when filled in)"
              titleCase
              name="subject"
              value={values.subject || ''}
              onChange={handleChange}
              placeholder="Leave blank to omit from the PDF"
              disabled={isSubmitting}
            />
            <TextareaField
              label="Quote Notes"
              titleCase
              name="notes"
              value={values.notes || ''}
              onChange={handleChange}
              rows={3}
              placeholder="Additional notes for the customer..."
              disabled={isSubmitting}
            />
          </div>

          <div className="flex gap-3 border-t pt-4">
            <Button type="submit" variant="primary" disabled={isSubmitting || !canSubmit} className="flex-1">
              {isSubmitting ? 'Creating Quote...' : 'Create Quote'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => navigate(-1)} disabled={isSubmitting}>
              Cancel
            </Button>
          </div>
        </form>
      </div>
    </Layout>
  );
}
