import { useMemo } from 'react';
import { Layout } from '../components/Layout';
import { useQuery } from '../hooks/useQuery';
import { usePreservedListState } from '../hooks/usePreservedListState';
import { apiClient } from '../lib/api';
import { formatCurrency, formatDate } from '../lib/format';

export function PaymentsListPage() {
  const { search, setSearch } = usePreservedListState();

  const { data: payments, isLoading, error } = useQuery<any[]>(() => apiClient.getPayments({ per_page: 100 }));

  const filtered = useMemo(() => {
    if (!payments) return [];
    if (!search) return payments;
    const term = search.toLowerCase();
    return payments.filter(
      (p: any) =>
        p.invoice_number?.toLowerCase().includes(term) ||
        p.customer_name?.toLowerCase().includes(term) ||
        p.reference?.toLowerCase().includes(term) ||
        p.job_number?.toLowerCase().includes(term) ||
        p.stock_code?.toLowerCase().includes(term) ||
        p.device_brand?.toLowerCase().includes(term) ||
        p.device_model?.toLowerCase().includes(term) ||
        p.device_serial_number?.toLowerCase().includes(term)
    );
  }, [payments, search]);

  const total = filtered.reduce((sum: number, p: any) => sum + (parseFloat(p.amount) || 0), 0);

  return (
    <Layout>
      <div className="space-y-6">
        <h1 className="text-3xl font-bold">Payments</h1>

        <div className="bg-white p-4 rounded-lg shadow">
          <input
            type="text"
            placeholder="Search by invoice #, customer, device, serial #, job #, or stock code..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
        </div>

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading payments...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : filtered.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {payments?.length === 0 ? 'No payments recorded yet' : 'No matching payments'}
          </div>
        ) : (
          <div className="bg-white rounded-lg shadow overflow-x-auto">
            <div className="min-w-[640px]">
              <div className="grid grid-cols-6 gap-4 px-6 py-3 bg-gray-50 text-xs font-semibold text-gray-600 uppercase">
                <div>Date</div>
                <div>Invoice #</div>
                <div className="col-span-2">Customer</div>
                <div>Method</div>
                <div className="text-right">Amount</div>
              </div>
              {filtered.map((p: any) => (
                <div key={p.id} className="grid grid-cols-6 gap-4 px-6 py-3 border-t items-center">
                  <div className="text-sm">{formatDate(p.payment_date)}</div>
                  <div className="text-sm font-semibold">{p.invoice_number}</div>
                  <div className="col-span-2 text-sm">{p.customer_name}</div>
                  <div className="text-sm capitalize">{p.payment_method}</div>
                  <div className="text-right font-semibold text-primary">{formatCurrency(p.amount)}</div>
                </div>
              ))}
              <div className="grid grid-cols-6 gap-4 px-6 py-3 border-t bg-gray-50 font-bold">
                <div className="col-span-5 text-right">Total</div>
                <div className="text-right text-primary">{formatCurrency(total)}</div>
              </div>
            </div>
          </div>
        )}
      </div>
    </Layout>
  );
}
