import { useState, useEffect } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { z } from 'zod';
import { Layout } from '../components/Layout';
import { SelectField, TextField, TextareaField, Button } from '../components/FormFields';
import { CustomerPicker } from '../components/CustomerPicker';
import { LineItemsEditor, LineItem } from '../components/LineItemsEditor';
import { InvoiceResultPopup } from '../components/InvoiceResultPopup';
import { useForm } from '../hooks/useForm';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, normalizeLineItem } from '../lib/format';

const invoiceSchema = z.object({
  customer_id: z.string().optional(),
  due_date: z.string().optional(),
  discount_type: z.string().optional(),
  discount_amount: z.string().optional(),
  notes: z.string().optional(),
  subject: z.string().optional(),
});

export function CreateInvoicePage() {
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const jobId = searchParams.get('jobId');
  const isJobInvoice = !!jobId;

  const [lineItems, setLineItems] = useState<LineItem[]>(isJobInvoice ? [] : [{ description: '', qty: 1, rate: 0, amount: 0 }]);
  const [totals, setTotals] = useState({ subtotal: 0, discount: 0, total: 0 });
  const [newInvoice, setNewInvoice] = useState<{ id: number; job_id: number; total_amount: number } | null>(null);

  const { data: job, isLoading: jobLoading } = useQuery<any>(
    () => apiClient.getJob(jobId || ''),
    [jobId],
    { skip: !isJobInvoice }
  );

  const { data: repairs } = useQuery<any[]>(
    () => apiClient.getJobRepairs(jobId || ''),
    [jobId],
    { skip: !isJobInvoice }
  );

  // A job's repairs keep their original estimated_cost even after staff correct the price
  // on the job's quote (quote edits only ever touch the quote's own line_items_json, see
  // QuotesController::create()/update()) -- so invoicing straight from repairs can silently
  // show R0 (or whatever the repair's stale estimate was) instead of what was actually quoted
  // and agreed to. Prefer the job's linked quote as the source of truth when one exists.
  const { data: jobQuotes } = useQuery<any[]>(
    () => apiClient.getQuotes({ job_id: jobId || '' }),
    [jobId],
    { skip: !isJobInvoice }
  );
  const linkedQuote = jobQuotes?.[0];

  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit } = useForm(
    invoiceSchema,
    async (data) => {
      const customerId = isJobInvoice ? job?.customer_id : data.customer_id;
      if (!customerId) return;
      const cleanItems = lineItems.filter((i) => i.description.trim() && i.amount > 0);
      const today = new Date().toISOString().split('T')[0];
      const invoiceData = {
        job_id: isJobInvoice ? jobId : null,
        quote_id: isJobInvoice ? (linkedQuote?.id ?? null) : null,
        customer_id: customerId,
        invoice_date: today,
        due_date: data.due_date || today,
        line_items_json: cleanItems,
        discount_type: data.discount_type || 'fixed',
        discount_amount: data.discount_amount ? parseFloat(data.discount_amount) : 0,
        notes: data.notes,
        subject: data.subject || null,
        status: 'sent',
      };
      const res = await apiClient.createInvoice(invoiceData);
      const invoice = res.data.data;
      // Only pops the Repair Status/Payment popup for a job-linked invoice -- an ad-hoc
      // (non-job) invoice has no job.result to set, so it just navigates away as before.
      if (isJobInvoice && invoice?.job_id) {
        setNewInvoice({ id: invoice.id, job_id: invoice.job_id, total_amount: invoice.total_amount });
      } else {
        navigate(-1);
      }
    }
  );

  useEffect(() => {
    if (!isJobInvoice) return;

    if (linkedQuote) {
      let quoteItems: any[] = [];
      try {
        quoteItems = typeof linkedQuote.line_items_json === 'string'
          ? JSON.parse(linkedQuote.line_items_json)
          : linkedQuote.line_items_json || [];
      } catch {
        quoteItems = [];
      }
      if (quoteItems.length > 0) {
        setLineItems(quoteItems.map(normalizeLineItem));
        return;
      }
    }

    if (repairs && repairs.length > 0) {
      const items = repairs.map((repair: any) => ({
        description: repair.fault_description,
        qty: 1,
        rate: parseFloat(repair.estimated_cost) || 0,
        amount: parseFloat(repair.estimated_cost) || 0,
      }));
      setLineItems(items);
    }
  }, [repairs, linkedQuote, isJobInvoice]);

  useEffect(() => {
    const subtotal = lineItems.reduce((sum, item) => sum + (item.amount || 0), 0);
    const discount = parseFloat(values.discount_amount || '0');
    const discountAmount = values.discount_type === 'percentage' ? (subtotal * discount) / 100 : discount;
    const total = subtotal - discountAmount; // VAT disabled — not yet VAT registered
    setTotals({ subtotal, discount: discountAmount, total });
  }, [lineItems, values.discount_amount, values.discount_type]);

  if (jobLoading) return <Layout><div>Loading...</div></Layout>;

  const canSubmit = isJobInvoice
    ? lineItems.some((i) => i.description.trim() && i.amount > 0)
    : !!values.customer_id && lineItems.some((i) => i.description.trim() && i.amount > 0);

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">
          {isJobInvoice ? 'Create Invoice (Job)' : 'Create Invoice (General)'}
        </h1>

        {submitError && (
          <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{submitError}</div>
        )}

        <form onSubmit={handleSubmit} className="bg-white p-6 rounded-lg shadow">
          {isJobInvoice ? (
            <div className="mb-6 p-4 bg-gray-50 rounded">
              <h2 className="text-lg font-semibold mb-3">Invoice for</h2>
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
                error={errors.customer_id}
              />
              <p className="text-xs text-gray-500 mt-2">
                General invoice — not linked to any job (e.g. product sale, call-out, standalone work).
              </p>
            </div>
          )}

          <div className="mb-6 border-t pt-4">
            <h2 className="text-lg font-semibold mb-4">{isJobInvoice ? 'Repair Items' : 'Line Items'}</h2>
            {isJobInvoice && lineItems.length === 0 && (
              <p className="text-sm text-gray-600 mb-2">No identified repairs on this job yet — add them below, or from the job details page.</p>
            )}
            <LineItemsEditor items={lineItems} onChange={setLineItems} disabled={isSubmitting} />
          </div>

          <div className="mb-6 grid grid-cols-1 sm:grid-cols-3 gap-4 border-t pt-4">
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

            <TextField
              label="Due Date"
              name="due_date"
              type="date"
              value={values.due_date || new Date().toISOString().split('T')[0]}
              onChange={handleChange}
              disabled={isSubmitting}
            />
          </div>

          <div className="mb-6 p-3 bg-orange-50 border border-orange-200 rounded text-sm text-orange-800">
            VAT is currently disabled — not yet VAT registered. This will be a <strong>Non-VAT Invoice</strong>.
          </div>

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
                <span className="font-bold">Total Due</span>
                <span className="font-bold text-primary">{formatCurrency(totals.total)}</span>
              </div>
            </div>
          </div>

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
              label="Invoice Notes"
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
              {isSubmitting ? 'Creating Invoice...' : 'Create Invoice'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => navigate(-1)} disabled={isSubmitting}>
              Cancel
            </Button>
          </div>
        </form>
      </div>
      {newInvoice && (
        <InvoiceResultPopup
          invoice={newInvoice}
          onDone={() => { setNewInvoice(null); navigate(-1); }}
        />
      )}
    </Layout>
  );
}
