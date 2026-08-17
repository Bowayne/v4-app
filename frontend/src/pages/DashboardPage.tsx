import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, formatDate, jobStatusBadgeClass, jobStatusLabel } from '../lib/format';

export function DashboardPage() {
  const navigate = useNavigate();
  const [showAll, setShowAll] = useState(false);
  const [messagesDismissed, setMessagesDismissed] = useState(false);

  const { data: jobs, isLoading: jobsLoading, error: jobsError } = useQuery<any[]>(
    () => apiClient.getJobs({ show_all: showAll ? '1' : '0', per_page: 100 }),
    [showAll]
  );
  const { data: quotes } = useQuery<any[]>(() => apiClient.getQuotes({ per_page: 100 }));
  const { data: invoices } = useQuery<any[]>(() => apiClient.getInvoices({ per_page: 100 }));
  const { data: unread } = useQuery<any>(() => apiClient.getUnreadMessageCount(), []);
  const unreadJobs = unread?.jobs || [];

  const stats = useMemo(() => {
    const pendingQuotes = (quotes || []).filter((q: any) => ['draft', 'pending_approval', 'sent'].includes(q.status)).length;
    const unpaidInvoices = (invoices || []).filter((i: any) => i.status !== 'paid' && i.status !== 'void');
    const unpaidTotal = unpaidInvoices.reduce((sum: number, i: any) => sum + (parseFloat(i.amount_remaining) || 0), 0);
    return {
      activeJobs: (jobs || []).length,
      pendingQuotes,
      unpaidCount: unpaidInvoices.length,
      unpaidTotal,
    };
  }, [jobs, quotes, invoices]);

  const getStatusColor = jobStatusBadgeClass;

  return (
    <Layout>
      {unreadJobs.length > 0 && !messagesDismissed && (
        <NewMessagesPopup
          jobs={unreadJobs}
          onGoToJob={(jobId, messageId) => navigate(`/jobs/${jobId}${messageId ? `?msg=${messageId}` : ''}`)}
          onDismiss={() => setMessagesDismissed(true)}
        />
      )}
      <div className="space-y-6">
        <h1 className="text-3xl font-bold">Dashboard</h1>

        <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
          <StatCard label="Active Jobs" value={String(stats.activeJobs)} onClick={() => navigate('/jobs')} />
          <StatCard label="Quotes Awaiting Action" value={String(stats.pendingQuotes)} onClick={() => navigate('/quotes')} />
          <StatCard label="Unpaid Invoices" value={String(stats.unpaidCount)} onClick={() => navigate('/invoices')} />
          <StatCard label="Outstanding Balance" value={formatCurrency(stats.unpaidTotal)} onClick={() => navigate('/invoices')} />
        </div>

        <div className="flex items-center justify-between">
          <h2 className="text-xl font-bold">Jobs</h2>
          <label className="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" checked={showAll} onChange={(e) => setShowAll(e.target.checked)} />
            Show All (incl. completed/invoiced)
          </label>
        </div>

        {jobsLoading ? (
          <div className="text-center py-12 text-gray-600">Loading jobs...</div>
        ) : jobsError ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{jobsError}</div>
        ) : !jobs || jobs.length === 0 ? (
          <div className="text-center py-12 text-gray-600 bg-white rounded-lg shadow">
            {showAll ? 'No jobs yet' : 'No unfinished jobs — nice work!'}
          </div>
        ) : (
          <div className="grid gap-3">
            {jobs.map((job: any) => (
              <div
                key={job.id}
                onClick={() => navigate(`/jobs/${job.id}`)}
                className="bg-white p-4 rounded-lg shadow hover:shadow-lg transition cursor-pointer grid grid-cols-2 sm:grid-cols-5 gap-4 items-center"
              >
                <div>
                  <p className="text-xs text-gray-600 uppercase">Job #</p>
                  <p className="font-semibold">{job.job_number}</p>
                </div>
                <div>
                  <p className="text-xs text-gray-600 uppercase">Customer</p>
                  <p className="font-semibold">{job.customer_name}</p>
                </div>
                <div>
                  <p className="text-xs text-gray-600 uppercase">Device</p>
                  <p className="font-semibold">{job.device_brand} {job.device_model}</p>
                </div>
                <div>
                  <p className="text-xs text-gray-600 uppercase">Status</p>
                  <div className={`inline-block px-3 py-1 rounded-full text-sm font-semibold ${getStatusColor(job.status)}`}>
                    {jobStatusLabel(job.status)}
                  </div>
                </div>
                <div className="text-right">
                  <p className="text-xs text-gray-600 uppercase">Intake</p>
                  <p className="font-semibold">{formatDate(job.intake_date)}</p>
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    </Layout>
  );
}

// Mirrors PortalDashboardPage's NewMessagesPopup -- shown on login/dashboard load whenever a
// customer has sent a message staff hasn't opened yet. Reappears every dashboard load until
// the job is opened (which marks it read), same as the client-side version.
function NewMessagesPopup({
  jobs,
  onGoToJob,
  onDismiss,
}: {
  jobs: any[];
  onGoToJob: (jobId: number, messageId?: number) => void;
  onDismiss: () => void;
}) {
  return (
    <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
      <div className="bg-white rounded-lg shadow-lg w-full max-w-md p-6">
        <h2 className="text-lg font-bold mb-2 text-primary">New Message{jobs.length === 1 ? '' : 's'}</h2>
        <p className="text-sm text-gray-700 mb-4">
          {jobs.length === 1
            ? 'You have a new message from a customer on one of your jobs.'
            : `You have new messages from customers on ${jobs.length} of your jobs.`}
        </p>
        <div className="space-y-2 mb-4">
          {jobs.map((job) => (
            <button
              key={job.id}
              type="button"
              onClick={() => onGoToJob(job.id, job.first_unread_message_id)}
              className="w-full text-left px-4 py-3 border border-blue-300 bg-blue-50 rounded-md hover:bg-blue-100 flex items-center justify-between"
            >
              <span>
                <span className="font-semibold block">{job.device_brand} {job.device_model}</span>
                <span className="text-xs text-gray-600">{job.job_number}{job.customer_name && ` — ${job.customer_name}`}</span>
              </span>
              <span className="inline-flex items-center justify-center min-w-[20px] h-[20px] px-1 text-xs font-bold bg-red-600 text-white rounded-full">
                {job.unread_messages}
              </span>
            </button>
          ))}
        </div>
        <button type="button" onClick={onDismiss} className="text-sm text-gray-500 hover:underline">
          Remind Me Later
        </button>
      </div>
    </div>
  );
}

function StatCard({ label, value, onClick }: { label: string; value: string; onClick: () => void }) {
  return (
    <button
      onClick={onClick}
      className="bg-white p-5 rounded-lg shadow text-left hover:shadow-lg transition"
    >
      <p className="text-xs text-gray-600 uppercase tracking-wider mb-1">{label}</p>
      <p className="text-2xl font-bold text-primary">{value}</p>
    </button>
  );
}
