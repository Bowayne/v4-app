import { useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { z } from 'zod';
import { Layout } from '../components/Layout';
import { TextField, Button } from '../components/FormFields';
import { useForm } from '../hooks/useForm';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

const sendInvoiceSchema = z.object({
  customer_email: z.string().email('Invalid email address'),
});

export function SendInvoicePage() {
  const { invoiceId } = useParams<{ invoiceId: string }>();
  const navigate = useNavigate();
  const [showPreview, setShowPreview] = useState(true);

  const { data: invoice, isLoading: invoiceLoading } = useQuery(() =>
    apiClient.getInvoice(invoiceId!)
  );

  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit } = useForm(
    sendInvoiceSchema,
    async (data) => {
      await apiClient.sendInvoiceToCustomer(invoiceId!, {
        customer_email: data.customer_email,
      });
      navigate('/invoices');
    }
  );

  if (invoiceLoading) return <Layout><div>Loading...</div></Layout>;

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">Send Invoice</h1>

        {submitError && (
          <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">
            {submitError}
          </div>
        )}

        <div className="grid grid-cols-3 gap-6">
          {/* Invoice Preview */}
          <div className="col-span-2 bg-white p-6 rounded-lg shadow">
            <div className="mb-6 pb-6 border-b">
              <h2 className="text-sm text-gray-600 uppercase tracking-wider mb-2">
                Invoice
              </h2>
              <p className="text-3xl font-bold">{invoice?.invoice_number}</p>
              <p className="text-sm text-gray-600">
                {invoice?.invoice_date
                  ? new Date(invoice.invoice_date).toLocaleDateString()
                  : '-'}
              </p>
            </div>

            {/* Bill To */}
            <div className="mb-6">
              <p className="text-sm text-gray-600 uppercase tracking-wider mb-2">
                Bill To
              </p>
              <p className="font-semibold">{invoice?.customer?.name}</p>
              <p className="text-sm text-gray-600">{invoice?.customer?.email}</p>
              <p className="text-sm text-gray-600">{invoice?.customer?.phone}</p>
            </div>

            {/* Line Items */}
            <div className="mb-6">
              <table className="w-full text-sm">
                <thead className="border-b-2 border-gray-300">
                  <tr>
                    <th className="text-left font-semibold py-2">Description</th>
                    <th className="text-right font-semibold py-2 w-20">Qty</th>
                    <th className="text-right font-semibold py-2 w-24">Rate</th>
                    <th className="text-right font-semibold py-2 w-28">Amount</th>
                  </tr>
                </thead>
                <tbody>
                  {invoice?.line_items_json?.map((item: any, idx: number) => (
                    <tr key={idx} className="border-b">
                      <td className="py-2">{item.description}</td>
                      <td className="text-right">{item.quantity}</td>
                      <td className="text-right">R {item.rate?.toFixed(2)}</td>
                      <td className="text-right font-semibold">
                        R {item.amount?.toFixed(2)}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            {/* Totals */}
            <div className="flex justify-end mb-6">
              <div className="w-64 space-y-1 text-sm">
                <div className="flex justify-between">
                  <span>Subtotal</span>
                  <span>R {invoice?.subtotal_after_discount?.toFixed(2)}</span>
                </div>
                {invoice?.discount_amount > 0 && (
                  <div className="flex justify-between text-red-600">
                    <span>Discount</span>
                    <span>-R {invoice?.discount_amount?.toFixed(2)}</span>
                  </div>
                )}
                {invoice?.vat_enabled && (
                  <div className="flex justify-between">
                    <span>VAT (15%)</span>
                    <span>R {invoice?.tax_amount?.toFixed(2)}</span>
                  </div>
                )}
                <div className="border-t-2 border-gray-300 pt-1 flex justify-between font-bold text-lg">
                  <span>Total Due</span>
                  <span>R {invoice?.invoice_total?.toFixed(2)}</span>
                </div>
              </div>
            </div>

            {/* Payment Details */}
            <div className="bg-gray-50 p-4 rounded">
              <p className="text-sm font-semibold mb-2">Payment Details</p>
              <p className="text-sm text-gray-600">
                Due Date: {invoice?.due_date
                  ? new Date(invoice.due_date).toLocaleDateString()
                  : '-'}
              </p>
            </div>
          </div>

          {/* Send Form */}
          <div className="bg-white p-6 rounded-lg shadow h-fit">
            <h2 className="text-lg font-bold mb-4">Send Invoice</h2>

            <form onSubmit={handleSubmit}>
              <div className="mb-6">
                <p className="text-sm text-gray-600 mb-2">Current Email</p>
                <p className="text-lg font-semibold">
                  {invoice?.customer?.email || 'No email'}
                </p>
              </div>

              <TextField
                label="Send To"
                name="customer_email"
                type="email"
                value={values.customer_email || invoice?.customer?.email || ''}
                onChange={handleChange}
                error={errors.customer_email}
                disabled={isSubmitting}
              />

              <div className="mb-6 p-3 bg-blue-50 border border-blue-200 rounded text-sm text-blue-800">
                Invoice will be sent to the email address above with a PDF attachment.
              </div>

              <Button
                type="submit"
                variant="primary"
                className="w-full mb-2"
                disabled={isSubmitting}
              >
                {isSubmitting ? 'Sending...' : 'Send Invoice'}
              </Button>

              <Button
                type="button"
                variant="secondary"
                className="w-full"
                onClick={() => navigate('/invoices')}
                disabled={isSubmitting}
              >
                Cancel
              </Button>
            </form>

            {/* Status */}
            <div className="mt-6 pt-6 border-t">
              <p className="text-xs text-gray-600 uppercase tracking-wider mb-2">
                Status
              </p>
              <div className="inline-block px-3 py-1 bg-gray-100 text-gray-800 rounded-full text-sm">
                {invoice?.invoice_status?.toUpperCase()}
              </div>
            </div>
          </div>
        </div>
      </div>
    </Layout>
  );
}
