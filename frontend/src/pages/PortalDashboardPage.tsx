import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { PortalLayout } from '../components/PortalLayout';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatDate, jobStatusLabel, JOB_STATUS_ARCHIVED, daysSince } from '../lib/format';

const STATUS_COLORS: Record<string, string> = {
  pending_collection: 'bg-purple-100 text-purple-800',
  intake: 'bg-yellow-100 text-yellow-800',
  pending_approval: 'bg-amber-100 text-amber-800',
  approved_admin: 'bg-emerald-100 text-emerald-800',
  diagnosis: 'bg-blue-100 text-blue-800',
  'in-progress': 'bg-orange-100 text-orange-800',
  re_quote_pending: 'bg-red-100 text-red-800',
  preparing_checklist: 'bg-pink-100 text-pink-800',
  ready_for_collection: 'bg-teal-100 text-teal-800',
  returned: 'bg-cyan-100 text-cyan-800',
  completed: 'bg-green-100 text-green-800',
  paid: 'bg-green-100 text-green-800',
  void: 'bg-red-100 text-red-800',
};

export function PortalDashboardPage() {
  const navigate = useNavigate();
  const { data: jobs, isLoading, error } = useQuery<any[]>(() => apiClient.getPortalJobs(), []);

  const activeJobs = (jobs || []).filter((j) => !JOB_STATUS_ARCHIVED.includes(j.status));
  const pastJobs = (jobs || []).filter((j) => JOB_STATUS_ARCHIVED.includes(j.status));
  // Deliberately not dismissible/persisted -- keeps reappearing every login until the client
  // actually re-approves or denies each one (that's what moves the job off this status).
  const reapprovalJobs = (jobs || []).filter((j) => j.status === 're_quote_pending');
  const unreadMessageJobs = (jobs || []).filter((j) => (j.unread_messages || 0) > 0);
  const [messagesDismissed, setMessagesDismissed] = useState(false);

  return (
    <PortalLayout>
      {reapprovalJobs.length > 0 ? (
        <ReapprovalPopup jobs={reapprovalJobs} onGoToJob={(jobId) => navigate(`/portal/jobs/${jobId}`)} />
      ) : unreadMessageJobs.length > 0 && !messagesDismissed ? (
        <NewMessagesPopup
          jobs={unreadMessageJobs}
          onGoToJob={(jobId, messageId) => navigate(`/portal/jobs/${jobId}${messageId ? `?msg=${messageId}` : ''}`)}
          onDismiss={() => setMessagesDismissed(true)}
        />
      ) : null}
      <h1 className="text-2xl font-bold mb-6">Your Devices</h1>

      {isLoading ? (
        <p className="text-gray-600">Loading...</p>
      ) : error ? (
        <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
      ) : !jobs || jobs.length === 0 ? (
        <p className="text-gray-600">No jobs on file yet.</p>
      ) : (
        <>
          <h2 className="text-sm font-semibold uppercase text-gray-500 mb-2">Current</h2>
          <div className="space-y-3 mb-8">
            {activeJobs.length === 0 && <p className="text-gray-500 text-sm">Nothing currently in for repair.</p>}
            {activeJobs.map((job) => (
              <JobRow key={job.id} job={job} onClick={() => navigate(`/portal/jobs/${job.id}`)} />
            ))}
          </div>

          <h2 className="text-sm font-semibold uppercase text-gray-500 mb-2">History</h2>
          <div className="space-y-3">
            {pastJobs.length === 0 && <p className="text-gray-500 text-sm">No completed jobs yet.</p>}
            {pastJobs.map((job) => (
              <JobRow key={job.id} job={job} onClick={() => navigate(`/portal/jobs/${job.id}`)} />
            ))}
          </div>
        </>
      )}
    </PortalLayout>
  );
}

// Not dismissible in any way that persists -- closing with "Remind Me Later" only hides it for
// this page view; it reappears on the next login/dashboard load until each job is actually
// re-approved or denied (that's what removes it from `jobs`, since the job's status changes).
function ReapprovalPopup({ jobs, onGoToJob }: { jobs: any[]; onGoToJob: (jobId: number) => void }) {
  const [dismissed, setDismissed] = useState(false);
  if (dismissed) return null;

  return (
    <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
      <div className="bg-white rounded-lg shadow-lg w-full max-w-md p-6">
        <h2 className="text-lg font-bold mb-2 text-amber-700">Pending Re-Approval</h2>
        <p className="text-sm text-gray-700 mb-4">
          {jobs.length === 1
            ? 'One of your repairs was re-quoted after you already approved it, and needs your approval again.'
            : `${jobs.length} of your repairs were re-quoted after you already approved them, and need your approval again.`}
        </p>
        <div className="space-y-2 mb-4">
          {jobs.map((job) => (
            <button
              key={job.id}
              type="button"
              onClick={() => onGoToJob(job.id)}
              className="w-full text-left px-4 py-3 border border-amber-300 bg-amber-50 rounded-md hover:bg-amber-100"
            >
              <span className="font-semibold block">{job.device_brand} {job.device_model}</span>
              <span className="text-xs text-gray-600">{job.job_number}</span>
            </button>
          ))}
        </div>
        <button type="button" onClick={() => setDismissed(true)} className="text-sm text-gray-500 hover:underline">
          Remind Me Later
        </button>
      </div>
    </div>
  );
}

// Only shown when there's nothing needing re-approval (that popup takes priority). Reappears
// on the next login/dashboard load until the client opens the job and its messages get marked read.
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
        <h2 className="text-lg font-bold mb-2 text-teal-700">New Message{jobs.length === 1 ? '' : 's'}</h2>
        <p className="text-sm text-gray-700 mb-4">
          {jobs.length === 1
            ? 'You have a new message from us about one of your repairs.'
            : `You have new messages from us on ${jobs.length} of your repairs.`}
        </p>
        <div className="space-y-2 mb-4">
          {jobs.map((job) => (
            <button
              key={job.id}
              type="button"
              onClick={() => onGoToJob(job.id, job.first_unread_message_id)}
              className="w-full text-left px-4 py-3 border border-teal-300 bg-teal-50 rounded-md hover:bg-teal-100 flex items-center justify-between"
            >
              <span>
                <span className="font-semibold block">{job.device_brand} {job.device_model}</span>
                <span className="text-xs text-gray-600">{job.job_number}</span>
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

function JobRow({ job, onClick }: { job: any; onClick: () => void }) {
  return (
    <div
      onClick={onClick}
      className="bg-white p-4 rounded-lg shadow hover:shadow-lg transition cursor-pointer flex items-center justify-between"
    >
      <div>
        <p className="font-semibold flex items-center gap-1.5">
          {job.device_brand} {job.device_model}
          {job.customer_name && <span className="text-gray-500 font-normal"> — {job.customer_name}</span>}
          {job.unread_messages > 0 && (
            <span className="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 text-[10px] font-bold bg-red-600 text-white rounded-full">
              {job.unread_messages}
            </span>
          )}
        </p>
        <p className="text-sm text-gray-500">
          {job.job_number}
          {job.stock_code && <> • Stock: {job.stock_code}</>}
          {' '}• Received {formatDate(job.intake_date)}
        </p>
      </div>
      <div className="text-right">
        <span className={`px-3 py-1 rounded-full text-sm font-semibold ${STATUS_COLORS[job.status] || 'bg-gray-100 text-gray-800'}`}>
          {jobStatusLabel(job.status)}
        </span>
        {job.status === 'in-progress' && job.in_progress_since && (
          <p className="text-xs text-gray-500 mt-1">Day {daysSince(job.in_progress_since)}</p>
        )}
        {job.approved_by && (
          <p className="text-xs text-gray-500 mt-1">Approved by {job.approved_by}</p>
        )}
      </div>
    </div>
  );
}
