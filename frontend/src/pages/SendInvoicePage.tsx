import { useState, useEffect } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, formatDate, normalizeLineItem, invoiceStatusLabel } from '../lib/format';

export function SendInvoicePage() {
  const { invoiceId } = useParams<{ invoiceId: string }>();
  const navigate = useNavigate();
  const [marking, setMarking] = useState(false);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState('');
  const [sendResult, setSendResult] = useState<{ sent_to: string[] } | null>(null);
  const [customEmail, setCustomEmail] = useState('');
  const [checkedEmails, setCheckedEmails] = useState<Record<string, boolean>>({});

  const { data: invoice, isLoading, error: invoiceError, refetch } = useQuery<any>(() => apiClient.getInvoice(invoiceId!), [invoiceId]);
  const { data: customerEmails } = useQuery<any[]>(
    () => apiClient.getCustomerEmails(invoice.customer_id),
    [invoice?.customer_id],
    { skip: !invoice?.customer_id }
  );

  // Default each recipient checkbox to that email's saved include/exclude state
  useEffect(() => {
    if (!customerEmails) return;
    setCheckedEmails((prev) => {
      const next = { ...prev };
      customerEmails.forEach((e: any) => {
        if (!(e.email in next)) next[e.email] = !!e.is_active;
      });
      return next;
    });
  }, [customerEmails]);

  const lineItems = (() => {
    if (!invoice?.line_items_json) return [];
    try {
      const items = typeof invoice.line_items_json === 'string'
        ? JSON.parse(invoice.line_items_json)
        : invoice.line_items_json;
      return items.map(normalizeLineItem);
    } catch {
      return [];
    }
  })();

  const handleMarkSent = async () => {
    setMarking(true);
    setError('');
    try {
      await apiClient.updateInvoice(invoiceId!, { status: invoice.amount_paid > 0 ? invoice.status : 'sent' });
      navigate(-1);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to update invoice');
    } finally {
      setMarking(false);
    }
  };

  const selectedEmails = Object.entries(checkedEmails)
    .filter(([, checked]) => checked)
    .map(([email]) => email);
  const allRecipients = customEmail.trim() ? [...selectedEmails, customEmail.trim()] : selectedEmails;

  const toggleEmail = async (email: string, emailId: number, currentlyChecked: boolean) => {
    const next = !currentlyChecked;
    setCheckedEmails((prev) => ({ ...prev, [email]: next }));
    // Remember this include/exclude choice on the customer's profile for next time
    try {
      await apiClient.toggleCustomerEmail(invoice.customer_id, emailId, next);
    } catch {
      // Non-fatal — sending still works even if the preference fails to save
    }
  };

  const handleSendEmail = async () => {
    setSending(true);
    setError('');
    setSendResult(null);
    try {
      const res = await apiClient.sendInvoiceEmail(invoiceId!, allRecipients.length ? allRecipients : undefined);
      setSendResult({ sent_to: res.data.data.sent_to });
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to send email');
    } finally {
      setSending(false);
    }
  };

  if (isLoading) return <Layout><div>Loading...</div></Layout>;
  if (!invoice) {
    return (
      <Layout>
        <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">
          {invoiceError || 'Invoice not found.'}
        </div>
      </Layout>
    );
  }

  const docLabel = invoice?.vat_enabled ? 'Invoice' : 'Non-VAT Invoice';
  const mailtoHref = `mailto:?subject=${encodeURIComponent(
    `${docLabel} ${invoice?.invoice_number} - Burn Computers`
  )}&body=${encodeURIComponent(
    `Hi ${invoice?.customer_name || ''},\n\nPlease find your invoice ${invoice?.invoice_number} for ${formatCurrency(
      invoice?.total_amount
    )}, due ${formatDate(invoice?.due_date)}.\n\nThank you.`
  )}`;

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">{invoice?.vat_enabled ? 'Invoice' : 'Non-VAT Invoice'}</h1>

        {error && <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>}

        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
          <div className="lg:col-span-2 bg-white p-6 rounded-lg shadow">
            <div className="mb-6 pb-6 border-b">
              <h2 className="text-sm text-gray-600 uppercase tracking-wider mb-2">
                {invoice?.vat_enabled ? 'Invoice' : 'Non-VAT Invoice'}
              </h2>
              <p className="text-3xl font-bold">{invoice?.invoice_number}</p>
              <p className="text-sm text-gray-600">{formatDate(invoice?.invoice_date)}</p>
            </div>

            <div className="mb-6">
              <p className="text-sm text-gray-600 uppercase tracking-wider mb-2">Bill To</p>
              <p className="font-semibold">{invoice?.customer_name}</p>
              <p className="text-sm text-gray-600">{invoice?.customer_phone}</p>
            </div>

            <div className="mb-6 overflow-x-auto">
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
                  {lineItems.map((item: any, idx: number) => (
                    <tr key={idx} className="border-b">
                      <td className="py-2">{item.description}</td>
                      <td className="text-right">{item.qty}</td>
                      <td className="text-right">{formatCurrency(item.rate)}</td>
                      <td className="text-right font-semibold">{formatCurrency(item.amount)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="flex justify-end mb-6">
              <div className="w-64 space-y-1 text-sm">
                <div className="flex justify-between">
                  <span>Subtotal</span>
                  <span>{formatCurrency(invoice?.subtotal_after_discount)}</span>
                </div>
                {invoice?.discount_amount > 0 && (
                  <div className="flex justify-between text-red-600">
                    <span>Discount</span>
                    <span>-{formatCurrency(invoice?.discount_amount)}</span>
                  </div>
                )}
                {!!invoice?.vat_enabled && (
                  <div className="flex justify-between">
                    <span>VAT (15%)</span>
                    <span>{formatCurrency(invoice?.tax_amount)}</span>
                  </div>
                )}
                <div className="border-t-2 border-gray-300 pt-1 flex justify-between font-bold text-lg">
                  <span>Total Due</span>
                  <span>{formatCurrency(invoice?.total_amount)}</span>
                </div>
              </div>
            </div>

            <div className="bg-gray-50 p-4 rounded">
              <p className="text-sm font-semibold mb-2">Payment Details</p>
              <p className="text-sm text-gray-600">Due Date: {formatDate(invoice?.due_date)}</p>
            </div>
          </div>

          <div className="bg-white p-6 rounded-lg shadow h-fit">
            <h2 className="text-lg font-bold mb-4">Send to Customer</h2>

            {sendResult && (
              <div className="mb-4 p-3 bg-green-100 border border-green-400 text-green-700 rounded text-sm">
                Sent to: {sendResult.sent_to.join(', ')}
              </div>
            )}

            <div className="mb-4">
              <p className="text-sm text-gray-600 mb-2">Send to (toggle to include/exclude):</p>
              {(customerEmails || []).length > 0 ? (
                <ul className="text-sm mb-2 space-y-1">
                  {(customerEmails || []).map((e: any) => (
                    <li key={e.id} className="flex items-center gap-2">
                      <input
                        type="checkbox"
                        checked={!!checkedEmails[e.email]}
                        onChange={() => toggleEmail(e.email, e.id, !!checkedEmails[e.email])}
                      />
                      <span className="font-medium">{e.email}</span>
                      {e.label && <span className="text-gray-500 text-xs">({e.label})</span>}
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="text-sm text-orange-600 mb-2">No email on file — enter one below or add one on the customer's profile.</p>
              )}
              <input
                type="email"
                value={customEmail}
                onChange={(e) => setCustomEmail(e.target.value)}
                placeholder="Add a one-off recipient"
                className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm"
              />
            </div>

            <Button
              type="button"
              variant="primary"
              className="w-full mb-2"
              onClick={handleSendEmail}
              disabled={sending || allRecipients.length === 0}
            >
              {sending ? 'Sending...' : `Send Email (${allRecipients.length} recipient${allRecipients.length === 1 ? '' : 's'})`}
            </Button>

            <a
              href={mailtoHref}
              className="block w-full text-center px-4 py-2 rounded-md font-medium text-sm bg-gray-200 text-gray-800 hover:bg-gray-300 mb-2"
            >
              Open in Email Client Instead
            </a>

            <Button type="button" variant="secondary" className="w-full mb-2" onClick={handleMarkSent} disabled={marking}>
              {marking ? 'Saving...' : 'Mark as Sent (no email)'}
            </Button>

            {invoice?.status !== 'void' && invoice?.status !== 'paid' && (
              <Button
                type="button"
                variant="primary"
                className="w-full mb-2"
                onClick={() => navigate(`/invoices/${invoiceId}/payment`)}
              >
                Record Payment
              </Button>
            )}

            <Button type="button" variant="secondary" className="w-full" onClick={() => navigate(-1)}>
              Back to Invoices
            </Button>

            <div className="mt-6 pt-6 border-t">
              <p className="text-xs text-gray-600 uppercase tracking-wider mb-2">Status</p>
              <div className="inline-block px-3 py-1 bg-gray-100 text-gray-800 rounded-full text-sm">
                {invoiceStatusLabel(invoice?.status || '').toUpperCase()}
              </div>
            </div>
          </div>
        </div>
      </div>
    </Layout>
  );
}
