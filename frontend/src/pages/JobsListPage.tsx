import { useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { PermissionGate } from '../components/PermissionGate';
import { PaymentStatusControl } from '../components/PaymentStatusControl';
import { useQuery } from '../hooks/useQuery';
import { usePreservedListState } from '../hooks/usePreservedListState';
import { usePersistedToggle } from '../hooks/usePersistedToggle';
import { apiClient } from '../lib/api';
import { formatDate, formatDateTime, jobStatusLabel, jobStatusBadgeClass, statusLabelMatches, JOB_STATUS_OPTIONS, JOB_RESULT_LABELS, jobResultTextColor, daysSince } from '../lib/format';

export function JobsListPage() {
  const navigate = useNavigate();
  const { search, setSearch } = usePreservedListState();
  const [showAll, setShowAll] = usePersistedToggle('jobs');
  const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set());
  const [importingJobId, setImportingJobId] = useState<number | null>(null);
  const [importProgress, setImportProgress] = useState('');
  const importFileInput = useRef<HTMLInputElement>(null);
  const importTargetJob = useRef<{ id: number; customerId: number } | null>(null);

  const handleImportClick = (job: any, e: React.MouseEvent) => {
    e.stopPropagation();
    importTargetJob.current = { id: job.id, customerId: job.customer_id };
    importFileInput.current?.click();
  };

  // Uploads sequentially (not Promise.all) so DocumentsController's auto-numbering sees each
  // prior file before picking the next one's _NNN suffix -- parallel requests would race and
  // could land on the same number.
  const handleImportFilesSelected = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const files = Array.from(e.target.files || []);
    const target = importTargetJob.current;
    if (!target || files.length === 0) return;

    setImportingJobId(target.id);
    let failed = 0;
    for (let i = 0; i < files.length; i++) {
      setImportProgress(`${i + 1}/${files.length}`);
      try {
        await apiClient.uploadDocument({
          file: files[i],
          customer_id: target.customerId,
          job_id: target.id,
          category: 'other',
        });
      } catch {
        failed++;
      }
    }
    setImportingJobId(null);
    setImportProgress('');
    e.target.value = '';
    if (failed > 0) alert(`${failed} of ${files.length} file(s) failed to import.`);
  };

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

  const { data: jobs, isLoading, error, refetch } = useQuery<any[]>(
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

  const filteredJobs = useMemo(() => {
    if (!jobs) return [];
    let result = jobs;
    if (!search && !showAll) {
      // Returned jobs are done and no longer actionable -- high volume and rarely useful to
      // browse, so hidden from the general "All" view by default. Show All reveals them (same
      // toggle that reveals completed/invoiced). Still reachable via search (a specific
      // job/customer lookup shouldn't come up empty just because that job's since been returned).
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
          job.device_type?.toLowerCase().includes(term) ||
          job.device_brand?.toLowerCase().includes(term) ||
          job.device_model?.toLowerCase().includes(term) ||
          job.device_serial_number?.toLowerCase().includes(term) ||
          statusLabelMatches(jobStatusLabel(job.status), search)
      );
    }
    return result;
  }, [jobs, search, showAll]);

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

  const getStatusColor = jobStatusBadgeClass;

  return (
    <Layout>
      <input
        ref={importFileInput}
        type="file"
        multiple
        accept="image/*,.pdf"
        className="hidden"
        onChange={handleImportFilesSelected}
      />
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
            Show All (incl. completed/invoiced/returned)
          </label>
        </div>

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading jobs...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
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
                {/* Grid layout (2026-08-17, replaces the old flex-wrap row) -- every field gets
                    its own track so nothing wraps unpredictably or piles up on one side at
                    in-between widths. See feedback memory for the revert path if this doesn't
                    read better in practice. */}
                <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6 gap-x-4 gap-y-3 items-start">
                  <div className="col-span-2 sm:col-span-1 flex items-start gap-2 min-w-0">
                    <div onClick={(e) => toggleSelect(job.id, e)} className="flex-none pt-0.5">
                      <input
                        type="checkbox"
                        checked={selectedIds.has(job.id)}
                        onChange={() => {}}
                        title="Select for delivery note"
                      />
                    </div>
                    <div className="min-w-0">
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
                  </div>
                  {/* Customer + Device stacked in one wide cell (2026-08-18) -- each field gets
                      the full cell width instead of splitting it with its neighbor, so long
                      customer/device names truncate less. */}
                  <div className="min-w-0 col-span-2 sm:col-span-2 lg:col-span-2">
                    <p className="text-xs text-gray-600 uppercase">Customer</p>
                    <p className="font-semibold truncate">{job.customer_name}</p>
                    <p className="text-xs text-gray-600 uppercase mt-1.5">Device</p>
                    <p className="font-semibold truncate">
                      {job.device_type && <span className="text-gray-500 font-normal">{job.device_type} · </span>}
                      {job.device_brand} {job.device_model}
                    </p>
                    <p className="text-sm text-gray-600 truncate">{job.device_serial_number}</p>
                  </div>
                  <div className="min-w-0" onClick={(e) => e.stopPropagation()}>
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
                    {(() => {
                      const days = daysSince(job.status_changed_at || job.intake_date);
                      if (days === null) return null;
                      const stale = days >= 5;
                      return (
                        <p className={`text-[10px] mt-0.5 flex items-center gap-1 ${stale ? 'text-amber-700 font-semibold' : 'text-gray-500'}`}>
                          {stale && (
                            <span className="relative flex h-2 w-2 flex-none" title={`${days} days in this status without a change -- needs attention`}>
                              <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-amber-500 opacity-75" />
                              <span className="relative inline-flex rounded-full h-2 w-2 bg-amber-600" />
                            </span>
                          )}
                          {days === 0 ? 'Today' : days === 1 ? '1 day in this status' : `${days} days in this status`}
                        </p>
                      );
                    })()}
                    {job.approved_by && (
                      <p className={`text-[10px] mt-0.5 truncate ${job.decision_status === 'declined' ? 'text-red-600' : 'text-gray-500'}`}>
                        {job.decision_status === 'declined' ? 'Declined' : 'Approved'} by {job.approved_by} on {formatDateTime(job.approved_at)}
                      </p>
                    )}
                  </div>
                  <div className="min-w-0" onClick={(e) => e.stopPropagation()}>
                    <p className="text-xs text-gray-600 uppercase">Repair Result</p>
                    <select
                      value={job.result || ''}
                      onChange={(e) => handleResultChange(job.id, e.target.value)}
                      className={`w-full px-2 py-1 border border-gray-300 rounded-md text-sm font-semibold cursor-pointer ${jobResultTextColor(job.result)}`}
                    >
                      <option value="">Pending</option>
                      {Object.keys(JOB_RESULT_LABELS).map((r) => (
                        <option key={r} value={r}>{JOB_RESULT_LABELS[r]}</option>
                      ))}
                    </select>
                  </div>
                  <div className="min-w-0 flex flex-col items-start sm:items-end gap-1.5">
                    {job.invoice_id && (
                      <div className="w-full sm:w-32" onClick={(e) => e.stopPropagation()}>
                        <PaymentStatusControl
                          invoiceId={job.invoice_id}
                          status={job.invoice_status}
                          amountRemaining={parseFloat(job.invoice_total_amount || 0) - parseFloat(job.invoice_amount_paid || 0)}
                          onChanged={refetch}
                        />
                      </div>
                    )}
                    <div className="text-left sm:text-right">
                      <p className="text-xs text-gray-600 uppercase">Intake Date</p>
                      <p className="font-semibold whitespace-nowrap">{formatDate(job.intake_date)}</p>
                    </div>
                  </div>
                </div>
                <div className="flex justify-end gap-2 mt-3 pt-3 border-t border-gray-100 dark:border-gray-700">
                  <PermissionGate resource="documents" action="upload">
                    <div className="flex-none p-0.5 bg-gray-100 dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-md shadow-inner">
                      <button
                        type="button"
                        title="Import Photos/Docs to OneDrive"
                        disabled={importingJobId === job.id}
                        onClick={(e) => handleImportClick(job, e)}
                        className="p-1.5 rounded text-gray-600 dark:text-gray-300 hover:bg-white dark:hover:bg-gray-600 hover:text-primary hover:shadow-sm transition disabled:opacity-50"
                      >
                        {importingJobId === job.id ? (
                          <span className="block w-4 h-4 text-[9px] font-bold leading-4 text-center">{importProgress}</span>
                        ) : (
                          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-4 h-4">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12" />
                          </svg>
                        )}
                      </button>
                    </div>
                  </PermissionGate>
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
