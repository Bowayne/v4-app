import { useState, useRef } from 'react';
import { Link } from 'react-router-dom';
import { Layout } from '../../components/Layout';
import { Button } from '../../components/FormFields';
import { useQuery } from '../../hooks/useQuery';
import { apiClient } from '../../lib/api';
import { formatDate } from '../../lib/format';

const SECTIONS = [
  { href: '/accounting/transactions', title: 'Transactions', description: 'Browse every imported bank transaction, categorize, split, and explain each one.' },
  { href: '/accounting/rules', title: 'Rules & Categories', description: 'Manage the category tree and the rules that auto-categorize future imports.' },
  { href: '/accounting/summary', title: 'Summary', description: 'Business/personal income & expense breakdown, ready for your accountant. CSV export.' },
];

export function AccountingPage() {
  const { data: bankAccounts, refetch: refetchBankAccounts } = useQuery<any[]>(() => apiClient.getAccountingBankAccounts(), []);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const [uploading, setUploading] = useState(false);
  const [uploadResult, setUploadResult] = useState<any>(null);
  const [uploadError, setUploadError] = useState('');
  const [classifying, setClassifying] = useState(false);
  const [classifyResult, setClassifyResult] = useState<any>(null);

  const { data: imports, isLoading, refetch } = useQuery<any[]>(() => apiClient.getAccountingImports(), []);

  const handleFileChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    setUploading(true); setUploadError(''); setUploadResult(null);
    try {
      const res = await apiClient.importAccountingStatement(file);
      setUploadResult(res.data.data);
      refetch();
    } catch (err: any) {
      setUploadError(err?.response?.data?.message || 'Import failed');
    } finally {
      setUploading(false);
      if (fileInputRef.current) fileInputRef.current.value = '';
    }
  };

  const handleRunClassifier = async () => {
    setClassifying(true); setClassifyResult(null);
    try {
      const res = await apiClient.runAccountingClassifier();
      setClassifyResult(res.data.data);
    } finally {
      setClassifying(false);
    }
  };

  return (
    <Layout>
      <div className="max-w-4xl mx-auto space-y-6">
        <h1 className="text-3xl font-bold">Accounting</h1>

        <div className="bg-white p-5 rounded-lg shadow">
          <h2 className="text-lg font-semibold text-primary mb-1">Import a Bank Statement</h2>
          <p className="text-sm text-gray-500 mb-3">
            Capitec or FNB CSV export. For an FNB credit card (PDF only, no CSV option) -- this server can't read PDFs
            directly, so extract the text first with <code>pdftotext -table statement.pdf output.txt</code> and upload
            the resulting .txt file instead. Duplicate files and duplicate rows are detected automatically either way.
          </p>
          <input ref={fileInputRef} type="file" accept=".csv,.txt" onChange={handleFileChange} disabled={uploading} className="text-sm" />
          {uploading && <p className="text-sm text-gray-500 mt-2">Importing...</p>}
          {uploadError && <div className="mt-3 p-2 bg-red-100 text-red-700 rounded text-sm">{uploadError}</div>}
          {uploadResult && (
            <div className="mt-3 p-3 bg-green-50 border border-green-200 rounded text-sm">
              <strong>{uploadResult.bank}</strong> account {uploadResult.account_number}: {uploadResult.inserted} new transaction(s) imported
              {uploadResult.skipped_duplicates > 0 && `, ${uploadResult.skipped_duplicates} duplicate row(s) skipped`}.
            </div>
          )}
        </div>

        <div className="bg-white p-5 rounded-lg shadow">
          <div className="flex items-center justify-between mb-1">
            <h2 className="text-lg font-semibold text-primary">Run Classifier</h2>
            <Button type="button" variant="secondary" onClick={handleRunClassifier} disabled={classifying}>
              {classifying ? 'Running...' : 'Run Now'}
            </Button>
          </div>
          <p className="text-sm text-gray-500">
            Applies your active rules to unclassified transactions, and auto-links high-confidence internal transfers
            (both sides mention "transfer" or share the word "loan", same day, matching amount). Safe to run repeatedly.
          </p>
          {classifyResult && (
            <div className="mt-3 p-3 bg-green-50 border border-green-200 rounded text-sm">
              Classified {classifyResult.classified_by_rule} transaction(s) by rule, linked {classifyResult.transfers_linked} as internal transfers.
            </div>
          )}
        </div>

        <div className="bg-white p-5 rounded-lg shadow">
          <h2 className="text-lg font-semibold text-primary mb-1">Bank Accounts</h2>
          <p className="text-sm text-gray-500 mb-3">
            Mark which tracked accounts are the business account -- this drives how transfers between Capitec and FNB
            get auto-categorized (e.g. Burn Computers Loan vs. Loan Repay). Works automatically as you add more
            Capitec savings accounts or additional FNB accounts later, business or personal.
          </p>
          {!bankAccounts || bankAccounts.length === 0 ? (
            <p className="text-sm text-gray-500">No accounts yet -- import a statement first.</p>
          ) : (
            <table className="w-full text-sm">
              <tbody>
                {bankAccounts.map((ba: any) => (
                  <tr key={ba.id} className="border-b last:border-0">
                    <td className="p-2 capitalize">{ba.bank}</td>
                    <td className="p-2">{ba.nickname || ba.account_number}</td>
                    <td className="p-2 text-gray-500">{ba.account_number}</td>
                    <td className="p-2">
                      <label className="flex items-center gap-1.5">
                        <input
                          type="checkbox"
                          checked={!!ba.is_business}
                          onChange={async (e) => {
                            await apiClient.updateAccountingBankAccount(ba.id, { is_business: e.target.checked });
                            refetchBankAccounts();
                          }}
                        />
                        Business account
                      </label>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>

        <div className="grid gap-4">
          {SECTIONS.map((s) => (
            <Link key={s.href} to={s.href} className="block bg-white p-5 rounded-lg shadow hover:shadow-lg transition">
              <h2 className="text-lg font-semibold text-primary">{s.title}</h2>
              <p className="text-sm text-gray-600 mt-1">{s.description}</p>
            </Link>
          ))}
        </div>

        <div className="bg-white p-5 rounded-lg shadow">
          <h2 className="text-lg font-semibold text-primary mb-3">Import History</h2>
          {isLoading ? (
            <p className="text-sm text-gray-500">Loading...</p>
          ) : !imports || imports.length === 0 ? (
            <p className="text-sm text-gray-500">No statements imported yet.</p>
          ) : (
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b text-left text-gray-600">
                  <th className="p-2">Bank</th>
                  <th className="p-2">Account</th>
                  <th className="p-2">Filename</th>
                  <th className="p-2 text-right">Rows</th>
                  <th className="p-2">Imported</th>
                </tr>
              </thead>
              <tbody>
                {imports.map((imp: any) => (
                  <tr key={imp.id} className="border-b last:border-0">
                    <td className="p-2 capitalize">{imp.bank}</td>
                    <td className="p-2">{imp.nickname || imp.account_number}</td>
                    <td className="p-2 text-gray-500">{imp.filename}</td>
                    <td className="p-2 text-right">{imp.row_count}</td>
                    <td className="p-2 text-gray-500">{formatDate(imp.imported_at)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      </div>
    </Layout>
  );
}
