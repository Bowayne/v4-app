import { useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { z } from 'zod';
import { Layout } from '../components/Layout';
import { TextField, SelectField, TextareaField, Button } from '../components/FormFields';
import { useForm } from '../hooks/useForm';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

const paymentSchema = z.object({
  payment_amount: z.string().min(1, 'Payment amount is required'),
  payment_method: z.string().min(1, 'Payment method is required'),
  payment_date: z.string().min(1, 'Payment date is required'),
  reference: z.string().optional(),
});

export function RecordPaymentPage() {
  const { invoiceId } = useParams<{ invoiceId: string }>();
  const navigate = useNavigate();
  const [cardDetails, setCardDetails] = useState('');

  const { data: invoice, isLoading: invoiceLoading } = useQuery(() =>
    apiClient.getInvoice(invoiceId!)
  );

  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit } = useForm(
    paymentSchema,
    async (data) => {
      const paymentData = {
        invoice: invoiceId,
        payment_amount: parseFloat(data.payment_amount),
        payment_method: data.payment_method,
        payment_date: data.payment_date,
        payment_reference: data.reference,
        card_details_masked: values.payment_method === 'card' ? cardDetails : undefined,
      };
      await apiClient.createPayment(paymentData);
      navigate('/invoices');
    }
  );

  const remainingBalance = invoice
    ? invoice.invoice_total - (invoice.amount_paid || 0)
    : 0;

  const handleQuickFill = (amount: number) => {
    handleChange({
      target: {
        name: 'payment_amount',
        value: amount.toString(),
      },
    } as any);
  };

  if (invoiceLoading) return <Layout><div>Loading...</div></Layout>;

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">Record Payment</h1>

        {submitError && (
          <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">
            {submitError}
          </div>
        )}

        <div className="grid grid-cols-3 gap-6">
          {/* Invoice Summary */}
          <div className="col-span-2 space-y-4">
            <div className="bg-white p-6 rounded-lg shadow">
              <h2 className="text-lg font-semibold mb-4">Invoice Summary</h2>
              <div className="space-y-2 text-sm">
                <div className="flex justify-between">
                  <span className="text-gray-600">Invoice Number</span>
                  <span className="font-semibold">{invoice?.invoice_number}</span>
                </div>
                <div className="flex justify-between">
                  <span className="text-gray-600">Customer</span>
                  <span className="font-semibold">{invoice?.customer?.name}</span>
                </div>
                <div className="flex justify-between pt-2 border-t">
                  <span className="text-gray-600">Invoice Total</span>
                  <span className="font-semibold">R {invoice?.invoice_total?.toFixed(2)}</span>
                </div>
                <div className="flex justify-between">
                  <span className="text-gray-600">Already Paid</span>
                  <span className="font-semibold">R {(invoice?.amount_paid || 0).toFixed(2)}</span>
                </div>
                <div className="flex justify-between pb-2 border-b-2">
                  <span className="text-gray-600">Remaining</span>
                  <span className="font-bold text-primary">R {remainingBalance.toFixed(2)}</span>
                </div>
              </div>
            </div>

            {/* Line Items */}
            <div className="bg-white p-6 rounded-lg shadow">
              <h2 className="text-lg font-semibold mb-4">Items</h2>
              <div className="space-y-2 text-sm">
                {invoice?.line_items_json?.map((item: any, idx: number) => (
                  <div key={idx} className="flex justify-between">
                    <span className="text-gray-600">{item.description}</span>
                    <span className="font-semibold">R {item.amount?.toFixed(2)}</span>
                  </div>
                ))}
              </div>
            </div>
          </div>

          {/* Payment Form */}
          <div className="bg-white p-6 rounded-lg shadow h-fit">
            <h2 className="text-lg font-bold mb-4">Record Payment</h2>

            {submitError && (
              <div className="mb-4 p-3 bg-red-100 border border-red-400 text-red-700 rounded text-sm">
                {submitError}
              </div>
            )}

            <form onSubmit={handleSubmit}>
              <TextField
                label="Payment Amount (ZAR)"
                name="payment_amount"
                type="number"
                step="0.01"
                min="0"
                value={values.payment_amount || ''}
                onChange={handleChange}
                error={errors.payment_amount}
                disabled={isSubmitting}
              />

              {/* Quick fill buttons */}
              <div className="mb-4 flex gap-2">
                <button
                  type="button"
                  onClick={() => handleQuickFill(remainingBalance)}
                  className="text-xs px-2 py-1 bg-gray-100 hover:bg-gray-200 rounded"
                >
                  Full (R {remainingBalance.toFixed(2)})
                </button>
                <button
                  type="button"
                  onClick={() => handleQuickFill(remainingBalance / 2)}
                  className="text-xs px-2 py-1 bg-gray-100 hover:bg-gray-200 rounded"
                >
                  Half
                </button>
              </div>

              <SelectField
                label="Payment Method"
                name="payment_method"
                value={values.payment_method || ''}
                onChange={handleChange}
                error={errors.payment_method}
                disabled={isSubmitting}
              >
                <option value="">-- Select Method --</option>
                <option value="cash">Cash</option>
                <option value="card">Card</option>
                <option value="eft">Bank Transfer (EFT)</option>
                <option value="check">Cheque</option>
                <option value="credit-note">Credit Note</option>
              </SelectField>

              {values.payment_method === 'card' && (
                <TextareaField
                  label="Card Details (masked)"
                  value={cardDetails}
                  onChange={(e) => setCardDetails(e.target.value)}
                  rows={2}
                  placeholder="e.g., VISA ending in 4242"
                  disabled={isSubmitting}
                />
              )}

              <TextField
                label="Payment Date"
                name="payment_date"
                type="date"
                value={values.payment_date || new Date().toISOString().split('T')[0]}
                onChange={handleChange}
                error={errors.payment_date}
                disabled={isSubmitting}
              />

              <TextareaField
                label="Reference / Notes"
                name="reference"
                value={values.reference || ''}
                onChange={handleChange}
                rows={2}
                placeholder="Invoice ref, receipt no., etc."
                disabled={isSubmitting}
              />

              <Button
                type="submit"
                variant="primary"
                className="w-full"
                disabled={isSubmitting}
              >
                {isSubmitting ? 'Recording...' : 'Record Payment'}
              </Button>

              <Button
                type="button"
                variant="secondary"
                className="w-full mt-2"
                onClick={() => navigate('/invoices')}
                disabled={isSubmitting}
              >
                Cancel
              </Button>
            </form>

            {/* Status Badge */}
            <div className="mt-6 pt-6 border-t">
              <div className="inline-block px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-sm">
                Status: {invoice?.invoice_status?.toUpperCase()}
              </div>
            </div>
          </div>
        </div>
      </div>
    </Layout>
  );
}
