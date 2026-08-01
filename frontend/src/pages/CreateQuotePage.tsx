import { useState, useEffect } from 'react';
import { useParams, useSearchParams, useNavigate } from 'react-router-dom';
import { z } from 'zod';
import { Layout } from '../components/Layout';
import { TextField, SelectField, TextareaField, Button } from '../components/FormFields';
import { useForm } from '../hooks/useForm';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

const quoteSchema = z.object({
  job_uuid: z.string().min(1, 'Job is required'),
  discount_type: z.string().optional(),
  discount_amount: z.string().optional(),
  vat_enabled: z.string().optional(),
  notes: z.string().optional(),
});

export function CreateQuotePage() {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const jobId = searchParams.get('jobId');

  const [lineItems, setLineItems] = useState<any[]>([]);
  const [totals, setTotals] = useState({
    subtotal: 0,
    discount: 0,
    tax: 0,
    total: 0,
  });

  const { data: job, isLoading: jobLoading } = useQuery(() =>
    apiClient.getJob(jobId || ''),
    { skip: !jobId }
  );

  const { data: repairs, isLoading: repairsLoading } = useQuery(() =>
    apiClient.getJobRepairs(jobId || ''),
    { skip: !jobId }
  );

  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit } = useForm(
    quoteSchema,
    async (data) => {
      const quoteData = {
        job: jobId,
        customer: job?.customer?.customer_uuid,
        line_items_json: lineItems,
        discount_type: data.discount_type || 'fixed',
        discount_amount: data.discount_amount ? parseFloat(data.discount_amount) : 0,
        vat_enabled: data.vat_enabled === 'true',
        notes: data.notes,
        quote_status: 'draft',
      };
      await apiClient.createQuote(quoteData);
      navigate('/quotes');
    }
  );

  // Initialize line items from repairs when job loads
  useEffect(() => {
    if (repairs && repairs.length > 0) {
      const items = repairs.map((repair: any) => ({
        description: repair.fault_description,
        quantity: 1,
        rate: repair.estimated_cost,
        amount: repair.estimated_cost,
      }));
      setLineItems(items);
      calculateTotals(items, parseFloat(values.discount_amount || '0'));
    }
  }, [repairs]);

  // Recalculate totals when discount changes
  useEffect(() => {
    calculateTotals(lineItems, parseFloat(values.discount_amount || '0'));
  }, [values.discount_amount, values.vat_enabled]);

  const calculateTotals = (items: any[], discount: number) => {
    const subtotal = items.reduce((sum, item) => sum + (item.amount || 0), 0);
    const discountAmount = values.discount_type === 'percentage'
      ? (subtotal * discount) / 100
      : discount;
    const afterDiscount = subtotal - discountAmount;
    const tax = values.vat_enabled === 'true' ? afterDiscount * 0.15 : 0;
    const total = afterDiscount + tax;

    setTotals({
      subtotal,
      discount: discountAmount,
      tax,
      total,
    });
  };

  if (jobLoading) return <Layout><div>Loading...</div></Layout>;

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">Create Quote</h1>

        {submitError && (
          <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">
            {submitError}
          </div>
        )}

        <form onSubmit={handleSubmit} className="bg-white p-6 rounded-lg shadow">
          {/* Quote Summary */}
          <div className="mb-6 p-4 bg-gray-50 rounded">
            <h2 className="text-lg font-semibold mb-3">Quote for</h2>
            <p className="text-gray-800">
              <span className="font-semibold">{job?.customer?.name}</span> •{' '}
              <span>{job?.device?.brand} {job?.device?.model}</span>
            </p>
          </div>

          {/* Line Items */}
          <div className="mb-6 border-t pt-4">
            <h2 className="text-lg font-semibold mb-4">Repair Items</h2>
            <div className="space-y-2">
              {lineItems.map((item, idx) => (
                <div key={idx} className="flex items-center justify-between p-3 bg-gray-50 rounded">
                  <div className="flex-1">
                    <p className="font-medium">{item.description}</p>
                    <p className="text-sm text-gray-600">
                      {item.quantity} × R {item.rate?.toFixed(2)}
                    </p>
                  </div>
                  <p className="font-semibold text-primary">
                    R {item.amount?.toFixed(2)}
                  </p>
                </div>
              ))}
            </div>
          </div>

          {/* Discount */}
          <div className="mb-6 grid grid-cols-2 gap-4 border-t pt-4">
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

          {/* VAT */}
          <div className="mb-6">
            <label className="flex items-center gap-2">
              <input
                type="checkbox"
                name="vat_enabled"
                checked={values.vat_enabled === 'true'}
                onChange={(e) =>
                  handleChange({
                    target: {
                      name: 'vat_enabled',
                      value: e.target.checked ? 'true' : 'false',
                    },
                  } as any)
                }
                disabled={isSubmitting}
                className="rounded"
              />
              <span className="text-sm font-medium text-gray-700">
                Apply VAT (15%)
              </span>
            </label>
          </div>

          {/* Totals */}
          <div className="mb-6 p-4 bg-blue-50 rounded border-2 border-primary">
            <div className="space-y-2 text-sm">
              <div className="flex justify-between">
                <span className="text-gray-600">Subtotal</span>
                <span className="font-semibold">R {totals.subtotal.toFixed(2)}</span>
              </div>
              {totals.discount > 0 && (
                <div className="flex justify-between text-red-600">
                  <span>Discount</span>
                  <span>-R {totals.discount.toFixed(2)}</span>
                </div>
              )}
              {totals.tax > 0 && (
                <div className="flex justify-between">
                  <span className="text-gray-600">VAT (15%)</span>
                  <span className="font-semibold">R {totals.tax.toFixed(2)}</span>
                </div>
              )}
              <div className="pt-2 border-t-2 border-primary flex justify-between text-lg">
                <span className="font-bold">Total</span>
                <span className="font-bold text-primary">R {totals.total.toFixed(2)}</span>
              </div>
            </div>
          </div>

          {/* Notes */}
          <div className="mb-6">
            <TextareaField
              label="Quote Notes"
              name="notes"
              value={values.notes || ''}
              onChange={handleChange}
              rows={3}
              placeholder="Additional notes for the customer..."
              disabled={isSubmitting}
            />
          </div>

          {/* Actions */}
          <div className="flex gap-3 border-t pt-4">
            <Button
              type="submit"
              variant="primary"
              disabled={isSubmitting}
              className="flex-1"
            >
              {isSubmitting ? 'Creating Quote...' : 'Create Quote'}
            </Button>
            <Button
              type="button"
              variant="secondary"
              onClick={() => navigate('/jobs')}
              disabled={isSubmitting}
            >
              Cancel
            </Button>
          </div>
        </form>
      </div>
    </Layout>
  );
}
