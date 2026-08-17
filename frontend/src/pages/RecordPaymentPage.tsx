import { useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { z } from 'zod';
import { Layout } from '../components/Layout';
import { TextField, SelectField, TextareaField, Button } from '../components/FormFields';
import { useForm } from '../hooks/useForm';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency } from '../lib/format';

const paymentSchema = z.object({
  payment_amount: z.string().min(1, 'Payment amount is required'),
  payment_method: z.string().min(1, 'Payment method is required'),
  payment_date: z.string().min(1, 'Payment date is required'),
  reference: z.string().optional(),
});

export function RecordPaymentPage() {
  const { invoiceId } = useParams<{ invoiceId: string }>();
  const navigate = useNavigate();

  const { data: invoice, isLoading: invoiceLoading, error: invoiceError } = useQuery<any>(
    () => apiClient.getInvoice(invoiceId!),
    [invoiceId]
  );

  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit } = useForm(
    paymentSchema,
    async (data) => {
      const result = await apiClient.createPayment({
        invoice_id: invoiceId,
        amount: parseFloat(data.payment_amount),
        payment_method: data.payment_method,
        payment_date: data.payment_date,
        reference: data.reference,
      });
      const creditIssued = result.data?.data?.credit_issued;
      if (creditIssued) {
        window.alert(`Payment exceeded the balance due. ${formatCurrency(creditIssued)} was added as customer credit.`);
      }
      navigate(-1);
    }
  );

  const remainingBalance = invoice ? invoice.total_amount - (invoice.amount_paid || 0) : 0;

  const handleQuickFill = (amount: number) => {
    handleChange({ target: { name: 'payment_amount', value: amount.toFixed(2) } } as any);
  };

  const todayStr = new Date().toISOString().split('T')[0];
  // Default to the invoice's own date rather than "whenever staff happened to click Record
  // Payment" -- most payments get logged a few days after the fact, so defaulting to today
  // silently backdated nothing and made every payment look like it happened on data-entry
  // day. Staff can still click "Today" if it really was paid the moment they're recording it,
  // or pick any other date with the native calendar picker.
  const invoiceDateStr = invoice?.invoice_date || (invoice?.created_at ? String(invoice.created_at).split(' ')[0] : todayStr);
  const setPaymentDate = (date: string) => handleChange({ target: { name: 'payment_date', value: date } } as any);

  if (invoiceLoading) return <Layout><div>Loading...</div></Layout>;
  if (!invoice) {
    return (
      <Layout>
        <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">
          {invoiceError || 'Invoice not found.'}
        </div>
      </Layout>
    );
  }

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">Record Payment</h1>

        {submitError && (
          <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{submitError}</div>
        )}

        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
          <div className="lg:col-span-2 space-y-4">
            <div className="bg-white p-6 rounded-lg shadow">
              <h2 className="text-lg font-semibold mb-4">Invoice Summary</h2>
              <div className="space-y-2 text-sm">
                <div className="flex justify-between">
                  <span className="text-gray-600">Invoice Number</span>
                  <span className="font-semibold">{invoice?.invoice_number}</span>
                </div>
                <div className="flex justify-between">
                  <span className="text-gray-600">Customer</span>
                  <span className="font-semibold">{invoice?.customer_name}</span>
                </div>
                <div className="flex justify-between pt-2 border-t">
                  <span className="text-gray-600">Invoice Total</span>
                  <span className="font-semibold">{formatCurrency(invoice?.total_amount)}</span>
                </div>
                <div className="flex justify-between">
                  <span className="text-gray-600">Already Paid</span>
                  <span className="font-semibold">{formatCurrency(invoice?.amount_paid || 0)}</span>
                </div>
                <div className="flex justify-between pb-2 border-b-2">
                  <span className="text-gray-600">Remaining</span>
                  <span className="font-bold text-primary">{formatCurrency(remainingBalance)}</span>
                </div>
              </div>
            </div>
          </div>

          <div className="bg-white p-6 rounded-lg shadow h-fit">
            <h2 className="text-lg font-bold mb-4">Record Payment</h2>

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

              <div className="mb-4 flex gap-2">
                <button
                  type="button"
                  onClick={() => handleQuickFill(remainingBalance)}
                  className="text-xs px-2 py-1 bg-gray-100 hover:bg-gray-200 rounded"
                >
                  Full ({formatCurrency(remainingBalance)})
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
                <option value="cheque">Cheque</option>
                <option value="credit-note">Credit Note</option>
              </SelectField>

              <TextField
                label="Payment Date"
                name="payment_date"
                type="date"
                value={values.payment_date ?? invoiceDateStr}
                onChange={handleChange}
                error={errors.payment_date}
                disabled={isSubmitting}
              />
              {(values.payment_date ?? invoiceDateStr) !== todayStr && (
                <div className="mb-4 -mt-2">
                  <button
                    type="button"
                    onClick={() => setPaymentDate(todayStr)}
                    className="text-xs px-2 py-1 bg-gray-100 hover:bg-gray-200 rounded"
                  >
                    Today ({todayStr})
                  </button>
                </div>
              )}

              <TextareaField
                label="Reference / Notes"
                name="reference"
                value={values.reference || ''}
                onChange={handleChange}
                rows={2}
                placeholder="Invoice ref, receipt no., etc."
                disabled={isSubmitting}
              />

              <Button type="submit" variant="primary" className="w-full" disabled={isSubmitting}>
                {isSubmitting ? 'Recording...' : 'Record Payment'}
              </Button>

              <Button
                type="button"
                variant="secondary"
                className="w-full mt-2"
                onClick={() => navigate(-1)}
                disabled={isSubmitting}
              >
                Cancel
              </Button>
            </form>

            <div className="mt-6 pt-6 border-t">
              <div className="inline-block px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-sm">
                Status: {invoice?.status?.toUpperCase()}
              </div>
            </div>
          </div>
        </div>
      </div>
    </Layout>
  );
}
