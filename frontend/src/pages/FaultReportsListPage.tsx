import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { usePreservedListState } from '../hooks/usePreservedListState';
import { apiClient } from '../lib/api';
import { formatDate, formatPdfFilename } from '../lib/format';
import { DocumentActions } from '../components/DocumentActions';

const CAUSE_LABELS: Record<string, string> = {
  accidental_damage: 'Accidental Damage',
  manufacturing_defect: 'Manufacturing Defect',
  wear_and_tear: 'Wear and Tear',
  liquid_damage: 'Liquid Damage',
  power_surge: 'Power Surge',
  misuse: 'Misuse',
  undetermined: 'Undetermined',
  other: 'Other',
};

export function FaultReportsListPage() {
  const navigate = useNavigate();
  const { search, setSearch } = usePreservedListState();
  const [busyId, setBusyId] = useState<number | null>(null);
  const [sentInfo, setSentInfo] = useState<{ id: number; to: string[] } | null>(null);
  const [actionError, setActionError] = useState('');

  const { data: reports, isLoading, error } = useQuery<any[]>(() => apiClient.getFaultReports({ per_page: 100 }));

  const filtered = useMemo(() => {
    if (!reports) return [];
    if (!search) return reports;
    const term = search.toLowerCase();
    return reports.filter(
      (r: any) =>
        r.report_number?.toLowerCase().includes(term) ||
        r.customer_name?.toLowerCase().includes(term) ||
        r.job_number?.toLowerCase().includes(term) ||
        r.stock_code?.toLowerCase().includes(term) ||
        r.device_brand?.toLowerCase().includes(term) ||
        r.device_model?.toLowerCase().includes(term) ||
        r.device_serial_number?.toLowerCase().includes(term)
    );
  }, [reports, search]);

  const handleEmail = async (id: number) => {
    setBusyId(id); setActionError(''); setSentInfo(null);
    try {
      const res = await apiClient.sendFaultReportEmail(id);
      setSentInfo({ id, to: res.data.data.sent_to });
    } catch (err: any) {
      setActionError(err?.response?.data?.message || 'Failed to email fault report');
    } finally {
      setBusyId(null);
    }
  };

  return (
    <Layout>
      <div className="space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Fault Reports</h1>
          <Button type="button" variant="primary" onClick={() => navigate('/fault-reports/new')}>
            + New Report
          </Button>
        </div>
        <p className="text-sm text-gray-600 -mt-4">
          Used for insurance claims and formal assessments. Find the job by number, or by a linked quote/invoice number.
        </p>

        <div className="bg-white p-4 rounded-lg shadow">
          <input
            type="text"
            placeholder="Search by report #, customer, device, serial #, job #, or stock code..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
        </div>

        {actionError && (
          <div className="p-3 bg-red-100 border border-red-400 text-red-700 rounded">{actionError}</div>
        )}

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading fault reports...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : filtered.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {reports?.length === 0 ? 'No fault reports yet' : 'No matching fault reports'}
          </div>
        ) : (
          <div className="grid gap-4">
            {filtered.map((report: any) => (
              <div
                key={report.id}
                onClick={() => navigate(`/fault-reports/${report.id}/edit`)}
                className="bg-white p-6 rounded-lg shadow hover:shadow-lg transition cursor-pointer"
              >
                <div className="grid grid-cols-2 sm:grid-cols-5 gap-4 items-center mb-3">
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Report #</p>
                    <p className="font-semibold text-lg">{report.report_number}</p>
                    {!!report.is_netr && (
                      <span className="inline-block text-[10px] font-semibold text-red-700 bg-red-100 px-1.5 py-0.5 rounded mt-1">
                        NETR
                      </span>
                    )}
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Customer</p>
                    <p className="font-semibold">{report.customer_name}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Job #</p>
                    <p className="font-semibold">{report.job_number}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Cause</p>
                    <p className="font-semibold">{CAUSE_LABELS[report.cause_assessment] || '-'}</p>
                  </div>
                  <div className="text-right">
                    <p className="text-xs text-gray-600 uppercase">Date</p>
                    <p className="font-semibold">{formatDate(report.report_date)}</p>
                  </div>
                </div>

                {sentInfo?.id === report.id && (
                  <div className="mb-2 p-2 bg-green-100 border border-green-400 text-green-700 rounded text-xs">
                    Emailed to: {sentInfo.to.join(', ')}
                  </div>
                )}

                <div className="flex items-center gap-2 pt-3 border-t" onClick={(e) => e.stopPropagation()}>
                  <button
                    onClick={() => handleEmail(report.id)}
                    disabled={busyId === report.id}
                    className="text-xs px-3 py-1 bg-purple-100 text-purple-800 rounded hover:bg-purple-200"
                  >
                    {busyId === report.id ? 'Sending...' : 'Email Fault Report'}
                  </button>
                  <DocumentActions
                    compact
                    fetchPdf={() => apiClient.getFaultReportPdf(report.id)}
                    pdfUrl={`/api/v4/fault_reports/${report.id}/pdf?token=${localStorage.getItem('auth_token') || ''}`}
                    filename={formatPdfFilename(report.customer_name, report.report_number, report.stock_code)}
                  />
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    </Layout>
  );
}
