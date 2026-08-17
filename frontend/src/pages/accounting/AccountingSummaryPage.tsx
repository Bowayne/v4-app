import { useState } from 'react';
import { Layout } from '../../components/Layout';
import { Button } from '../../components/FormFields';
import { useQuery } from '../../hooks/useQuery';
import { apiClient } from '../../lib/api';
import { formatCurrency } from '../../lib/format';

function StatTile({ label, value, tone }: { label: string; value: string; tone?: 'green' | 'red' | 'purple' | 'gray' }) {
  const toneClass = {
    green: 'text-green-700',
    red: 'text-red-700',
    purple: 'text-purple-700',
    gray: 'text-gray-700',
  }[tone || 'gray'];
  return (
    <div className="bg-white p-4 rounded-lg shadow">
      <p className="text-xs text-gray-600 uppercase">{label}</p>
      <p className={`text-xl font-bold ${toneClass}`}>{value}</p>
    </div>
  );
}

function downloadCsv(filename: string, rows: (string | number)[][]) {
  const csv = rows.map((r) => r.map((cell) => {
    const s = String(cell ?? '');
    return /[",\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
  }).join(',')).join('\r\n');
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  a.click();
  URL.revokeObjectURL(url);
}

export function AccountingSummaryPage() {
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');

  const { data, isLoading } = useQuery<any>(
    () => apiClient.getAccountingSummary({ date_from: dateFrom || undefined, date_to: dateTo || undefined }),
    [dateFrom, dateTo]
  );

  const totals = data?.totals;
  const byCategory = data?.by_category || [];

  const handleExport = () => {
    const rows: (string | number)[][] = [
      ['Category', 'Type', 'Tax Treatment', 'Business Amount', 'Personal Amount', 'Transaction Count'],
      ...byCategory.map((c: any) => [
        c.category_name, c.business_personal, c.tax_category || '',
        Number(c.business_amount || 0).toFixed(2), Number(c.personal_amount || 0).toFixed(2), c.txn_count,
      ]),
      [],
      ['Business Income', '', '', Number(totals?.business_income || 0).toFixed(2), '', ''],
      ['Business Expense', '', '', Number(totals?.business_expense || 0).toFixed(2), '', ''],
      ['Personal Income', '', '', '', Number(totals?.personal_income || 0).toFixed(2), ''],
      ['Personal Expense', '', '', '', Number(totals?.personal_expense || 0).toFixed(2), ''],
      ['Loan Movement (net, excluded from P&L)', '', '', Number(totals?.loan_movement_net || 0).toFixed(2), '', ''],
      ['Unclassified transactions', '', '', '', '', totals?.unclassified_count || 0],
    ];
    const range = dateFrom || dateTo ? `_${dateFrom || 'start'}_to_${dateTo || 'now'}` : '';
    downloadCsv(`Burn_Accounting_Summary${range}.csv`, rows);
  };

  return (
    <Layout>
      <div className="max-w-5xl mx-auto space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Accounting Summary</h1>
          <Button type="button" variant="primary" onClick={handleExport} disabled={!data}>Export CSV</Button>
        </div>

        <div className="bg-white p-4 rounded-lg shadow flex flex-wrap items-end gap-3">
          <div>
            <label className="block text-xs font-medium text-gray-600 mb-1">From</label>
            <input type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} className="px-2 py-1.5 border border-gray-300 rounded text-sm" />
          </div>
          <div>
            <label className="block text-xs font-medium text-gray-600 mb-1">To</label>
            <input type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} className="px-2 py-1.5 border border-gray-300 rounded text-sm" />
          </div>
        </div>

        {isLoading || !totals ? (
          <div className="text-center py-12 text-gray-600">Loading...</div>
        ) : (
          <>
            <div className="grid grid-cols-2 sm:grid-cols-3 gap-4">
              <StatTile label="Business Income" value={formatCurrency(totals.business_income)} tone="green" />
              <StatTile label="Business Expense" value={formatCurrency(totals.business_expense)} tone="red" />
              <StatTile label="Personal Income" value={formatCurrency(totals.personal_income)} tone="green" />
              <StatTile label="Personal Expense" value={formatCurrency(totals.personal_expense)} tone="red" />
              <StatTile label="Loan Movement (net)" value={formatCurrency(totals.loan_movement_net)} tone="purple" />
              <StatTile label="Needs Review" value={String(totals.unclassified_count)} tone="gray" />
            </div>
            <p className="text-xs text-gray-500 -mt-2">
              Internal transfers and loan movements are excluded from Business/Personal Income &amp; Expense above --
              they're capital movements, not real income or expenses.
            </p>

            <div className="bg-white rounded-lg shadow overflow-x-auto">
              {byCategory.length === 0 ? (
                <div className="text-center py-12 text-gray-600">No categorized transactions in this date range yet.</div>
              ) : (
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b text-left text-gray-600">
                      <th className="p-2">Category</th>
                      <th className="p-2">Type</th>
                      <th className="p-2 text-right">Business</th>
                      <th className="p-2 text-right">Personal</th>
                      <th className="p-2 text-right"># Txns</th>
                    </tr>
                  </thead>
                  <tbody>
                    {byCategory.map((c: any) => (
                      <tr key={c.category_id} className="border-b last:border-0">
                        <td className="p-2">{c.category_name}</td>
                        <td className="p-2 text-gray-500 capitalize">{c.business_personal}</td>
                        <td className="p-2 text-right">{formatCurrency(c.business_amount)}</td>
                        <td className="p-2 text-right">{formatCurrency(c.personal_amount)}</td>
                        <td className="p-2 text-right">{c.txn_count}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
            </div>
          </>
        )}
      </div>
    </Layout>
  );
}
