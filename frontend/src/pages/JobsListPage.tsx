import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { PermissionGate } from '../components/PermissionGate';
import { PaymentStatusControl } from '../components/PaymentStatusControl';
import { StatusFilterChips } from '../components/StatusFilterChips';
import { useQuery } from '../hooks/useQuery';
import { usePreservedListState } from '../hooks/usePreservedListState';
import { usePersistedToggle } from '../hooks/usePersistedToggle';
import { apiClient } from '../lib/api';
import { formatDate, jobStatusLabel, statusLabelMatches, JOB_STATUS_OPTIONS, daysSince } from '../lib/format';

export function JobsListPage() {
  const navigate = useNavigate();
  const { search, setSearch } = usePreservedListState();
  const [showAll, setShowAll] = usePersistedToggle('jobs');
  const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set());
  const [statusFilter, setStatusFilter] = useState('');

  // Opens the direct PDF endpoint URL (not a manually-fetched blob) and tries to
  // auto-trigger its print dialog -- see DocumentActions.tsx's handleQuickPrint for the
  // full explanation. Confirmed live 2026-08-10 that fetching a blob and creating our own
  // object URL loses the filename entirely (Chrome falls back to a random UUID.pdf when its
  // PDF setting is "always download") on top of the iframe-print SecurityError; the direct
  // URL carries the server's real "{Customer} {JobNumber}.pdf" Content-Disposition filename
  // and needs no `await` before opening it, so there's no popup-block risk either.
  const handleQuickPrint = (job: any, e: React.MouseEvent) => {
    e.stopPropagation();
    const url = `/api/v4/jobs/${job.id}/pdf?token=${localStorage.getItem('auth_token') || ''}`;
    const win = window.open(url, '_blank');
    win?.addEventListener('load', () => {
      try { win.print(); } catch { /* PDF is still open for the user to print manually */ }
    });
  };

  const { data: jobs, isLoading, refetch } = useQuery<any[]>(
    () => apiClient.getJobs({ show_all: showAll ? '1' : '0', per_page: 100 }),
    [showAll]
  );

  const handleStatusChange = async (jobId: number, newStatus: string) => {
    await apiClient.updateJob(jobId, { status: newStatus });
    refetch();
  };

  // Empty string, not null -- JobsController::update() filters out null values, so an empty
  // string is how "clear it back to Pending" actually survives the round trip.
  const handleResultChange = async (jobId: number, newResult: string) => {
    await apiClient.updateJob(jobId, { result: newResult });
    refetch();
  };

  const statusCounts = useMemo(() => {
    const counts: Record<string, number> = {};
    for (const job of jobs || []) {
      counts[job.status] = (counts[job.status] || 0) + 1;
    }
    return counts;
  }, [jobs]);

  const filteredJobs = useMemo(() => {
    if (!jobs) return [];
    let result = jobs;
    if (statusFilter) {
      result = result.filter((job: any) => job.status === statusFilter);
    } else if (!search) {
      // Returned jobs are done and no longer actionable -- high volume and rarely useful to
      // browse, so hidden from the general "All" view by default even with Show All ticked.
      // Still reachable via the Returned chip, and via search (a specific job/customer lookup
      // shouldn't come up empty just because that job's since been returned).
      result = result.filter((job: any) => job.status !== 'returned');
    }
    if (search) {
      const term = search.toLowerCase();
      result = result.filter(
        (job: any) =>
          job.job_number?.toLowerCase().includes(term) ||
          job.stock_code?.toLowerCase().includes(term) ||
          job.customer_name?.toLowerCase().includes(term) ||
          job.customer_phone?.toLowerCase().includes(term) ||
          job.device_brand?.toLowerCase().includes(term) ||
          job.device_model?.toLowerCase().includes(term) ||
          job.device_serial_number?.toLowerCase().includes(term) ||
          statusLabelMatches(jobStatusLabel(job.status), search)
      );
    }
    return result;
  }, [jobs, search, statusFilter]);

  const selectedJobs = useMemo(
    () => (jobs || []).filter((j: any) => selectedIds.has(j.id)),
    [jobs, selectedIds]
  );
  const distinctCustomers = useMemo(
    () => new Set(selectedJobs.map((j: any) => j.customer_id)),
    [selectedJobs]
  );
  const mixedCustomers = distinctCustomers.size > 1;

  const toggleSelect = (id: number, e: React.MouseEvent) => {
    e.stopPropagation();
    setSelectedIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  };

  const handleCreateDeliveryNote = () => {
    if (mixedCustomers || selectedIds.size === 0) return;
    navigate(`/delivery-notes/new?jobIds=${Array.from(selectedIds).join(',')}`);
  };

  const getStatusColor = (status: string) => {
    const colors: Record<string, string> = {
      pending_collection: 'bg-indigo-100 text-indigo-800',
      intake: 'bg-yellow-100 text-yellow-800',
      pending_approval: 'bg-amber-100 text-amber-800',
      approved_admin: 'bg-emerald-100 text-emerald-800',
      diagnosis: 'bg-blue-100 text-blue-800',
      'in-progress': 'bg-orange-100 text-orange-800',
      waiting_for_parts: 'bg-yellow-200 text-yellow-900',
      preparing_checklist: 'bg-pink-100 text-pink-800',
      ready_for_collection: 'bg-teal-100 text-teal-800',
      returned: 'bg-cyan-100 text-cyan-800',
      completed: 'bg-green-100 text-green-800',
      invoiced: 'bg-purple-100 text-purple-800',
      paid: 'bg-green-100 text-green-800',
      void: 'bg-red-100 text-red-800',
    };
    return colors[status] || 'bg-gray-100 text-gray-800';
  };

  return (
    <Layout>
      <div className="space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Jobs</h1>
          <div className="flex flex-wrap gap-2">
            {selectedIds.size > 0 && (
              <Button
                type="button"
                variant="secondary"
                onClick={handleCreateDeliveryNote}
                disabled={mixedCustomers}
              >
                Create Delivery Note ({selectedIds.size})
              </Button>
            )}
            <Button type="button" variant="primary" onClick={() => navigate('/jobs/new')}>
              + New Job
            </Button>
          </div>
        </div>

        {mixedCustomers && (
          <div className="p-3 bg-red-100 border border-red-400 text-red-700 rounded text-sm">
            Selected jobs belong to different customers — a delivery note can only cover jobs for one customer at a time.
          </div>
        )}

        <div className="bg-white p-4 rounded-lg shadow flex items-center gap-4">
          <input
            type="text"
            placeholder="Search by job #, customer, device, serial #, stock code, or status..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="flex-1 px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
          <label className="flex items-center gap-2 text-sm text-gray-700 whitespace-nowrap">
            <input type="checkbox" checked={showAll} onChange={(e) => setShowAll(e.target.checked)} />
            Show All (incl. completed/invoiced)
          </label>
        </div>

        <StatusFilterChips
          options={JOB_STATUS_OPTIONS.map((s) => ({ value: s, label: jobStatusLabel(s) }))}
          active={statusFilter}
          onChange={setStatusFilter}
          counts={statusCounts}
        />

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading jobs...</div>
        ) : filteredJobs.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {jobs?.length === 0 ? 'No jobs yet' : 'No matching jobs'}
          </div>
        ) : (
          <div className="grid gap-4">
            {filteredJobs.map((job: any) => (
              <div
                key={job.id}
                onClick={() => navigate(`/jobs/${job.id}`)}
                className="bg-white p-4 rounded-lg shadow hover:shadow-lg transition cursor-pointer"
              >
                <div className="flex flex-wrap items-center gap-3 sm:gap-4">
                  <div onClick={(e) => toggleSelect(job.id, e)} className="flex-none flex items-center">
                    <input
                      type="checkbox"
                      checked={selectedIds.has(job.id)}
                      onChange={() => {}}
                      title="Select for delivery note"
                    />
                  </div>
                  <div className="flex-none w-24 sm:w-28">
                    {/* Stock code is the primary identifier for pawn-shop customers (Cash
                        Crusaders etc.) -- shown big/bold with job number small underneath,
                        swapped from the old job-number-primary layout per user's call
                        2026-08-10. Falls back to job number as the bold line when a job has
                        no stock code (not every job has one). */}
                    {job.stock_code ? (
                      <>
                        <p className="text-xs text-gray-600 uppercase">Stock #</p>
                        <p className="font-semibold truncate flex items-center gap-1">
                          {job.stock_code}
                          {job.unread_messages > 0 && (
                            <span className="inline-flex items-center justify-center min-w-[16px] h-[16px] px-1 text-[9px] font-bold bg-red-600 text-white rounded-full">
                              {job.unread_messages}
                            </span>
                          )}
                        </p>
                        <p className="text-[10px] text-gray-500 truncate">Job: {job.job_number}</p>
                      </>
                    ) : (
                      <>
                        <p className="text-xs text-gray-600 uppercase">Job #</p>
                        <p className="font-semibold truncate flex items-center gap-1">
                          {job.job_number}
                          {job.unread_messages > 0 && (
                            <span className="inline-flex items-center justify-center min-w-[16px] h-[16px] px-1 text-[9px] font-bold bg-red-600 text-white rounded-full">
                              {job.unread_messages}
                            </span>
                          )}
                        </p>
                      </>
                    )}
                    {job.created_by_name && <p className="text-[10px] text-gray-500 truncate">by {job.created_by_name}</p>}
                  </div>
                  <div className="flex-1 min-w-[7rem] sm:basis-1/4">
                    <p className="text-xs text-gray-600 uppercase">Customer</p>
                    <p className="font-semibold truncate">{job.customer_name}</p>
                  </div>
                  <div className="w-full sm:w-auto sm:flex-1 sm:min-w-0 sm:basis-1/3 order-last sm:order-none">
                    <p className="text-xs text-gray-600 uppercase">Device</p>
                    <p className="font-semibold truncate">
                      {job.device_brand} {job.device_model}
                    </p>
                    <p className="text-sm text-gray-600 truncate">{job.device_serial_number}</p>
                  </div>
                  <div className="flex-1 min-w-[9rem] sm:flex-none sm:w-60" onClick={(e) => e.stopPropagation()}>
                    <p className="text-xs text-gray-600 uppercase">Status</p>
                    <select
                      value={job.status}
                      onChange={(e) => handleStatusChange(job.id, e.target.value)}
                      className={`w-full px-2 py-1 rounded-full text-sm font-semibold border-0 cursor-pointer truncate ${getStatusColor(
                        job.status
                      )}`}
                    >
                      {!JOB_STATUS_OPTIONS.includes(job.status) && (
                        <option value={job.status}>{jobStatusLabel(job.status)}</option>
                      )}
                      {JOB_STATUS_OPTIONS.map((s) => (
                        <option key={s} value={s}>{jobStatusLabel(s)}</option>
                      ))}
                    </select>
                    {job.status === 'in-progress' && job.in_progress_since && (
                      <p className="text-[10px] text-gray-500 mt-0.5">Day {daysSince(job.in_progress_since)}</p>
                    )}
                    {job.approved_by && (
                      <p className="text-[10px] text-gray-500 mt-0.5 truncate">
                        Approved by {job.approved_by} on {formatDate(job.approved_at)}
                      </p>
                    )}
                  </div>
                  <div className="flex-1 min-w-[6rem] sm:flex-none sm:w-28" onClick={(e) => e.stopPropagation()}>
                    <p className="text-xs text-gray-600 uppercase">Repair Status</p>
                    <select
                      value={job.result || ''}
                      onChange={(e) => handleResultChange(job.id, e.target.value)}
                      className={`w-full px-2 py-1 border border-gray-300 rounded-md text-sm font-semibold cursor-pointer ${
                        job.result === 'fix' ? 'text-green-700' : job.result === 'no-fix' ? 'text-red-700' : 'text-gray-500'
                      }`}
                    >
                      <option value="">Pending</option>
                      <option value="fix">Fix</option>
                      <option value="no-fix">No-Fix</option>
                    </select>
                  </div>
                  {job.invoice_id && (
                    <div className="flex-none w-32" onClick={(e) => e.stopPropagation()}>
                      <PaymentStatusControl
                        invoiceId={job.invoice_id}
                        status={job.invoice_status}
                        amountRemaining={parseFloat(job.invoice_total_amount || 0) - parseFloat(job.invoice_amount_paid || 0)}
                        onChanged={refetch}
                      />
                    </div>
                  )}
                  <div className="flex-none text-right">
                    <p className="text-xs text-gray-600 uppercase">Intake Date</p>
                    <p className="font-semibold whitespace-nowrap">{formatDate(job.intake_date)}</p>
                  </div>
                  <PermissionGate resource="jobs" action="print" recordOwnerId={job.created_by}>
                    <div className="flex-none p-0.5 bg-gray-100 dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-md shadow-inner">
                      <button
                        type="button"
                        title="Print / Save Job Card PDF"
                        onClick={(e) => handleQuickPrint(job, e)}
                        className="p-1.5 rounded text-gray-600 dark:text-gray-300 hover:bg-white dark:hover:bg-gray-600 hover:text-primary hover:shadow-sm transition"
                      >
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-4 h-4">
                          <path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" />
                          <rect x="6" y="14" width="12" height="8" />
                        </svg>
                      </button>
                    </div>
                  </PermissionGate>
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    </Layout>
  );
}
