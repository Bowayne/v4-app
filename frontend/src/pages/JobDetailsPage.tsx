import { useEffect, useMemo, useRef, useState } from 'react';
import { useParams, useNavigate, useSearchParams } from 'react-router-dom';
import { z } from 'zod';
import { Layout } from '../components/Layout';
import { TextField, SelectField, TextareaField, Button, Modal } from '../components/FormFields';
import { DocumentActions, DocumentOption } from '../components/DocumentActions';
import { OwnerInfoToggle } from '../components/OwnerInfoToggle';
import { ExtrasEditor, ExtraItem, DEVICE_TYPE_OPTIONS } from '../components/ExtrasEditor';
import { PermissionGate } from '../components/PermissionGate';
import { useAuth } from '../contexts/AuthContext';
import { hasInternalNotesAccess } from '../lib/permissions';
import { useForm } from '../hooks/useForm';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, formatDate, formatDateTime, jobStatusLabel, toTitleCase, JOB_STATUS_OPTIONS, JOB_RESULT_LABELS, jobResultTextColor, formatPdfFilename } from '../lib/format';

const TrashIcon = () => (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-4 h-4">
    <path d="M3 6h18M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2m3 0-1 14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2L4 6h16Z" />
    <path d="M10 11v6M14 11v6" />
  </svg>
);

const repairSchema = z.object({
  fault_description: z.string().min(1, 'Fault description is required'),
  fault_category: z.string().min(1, 'Category is required'),
  fault_severity: z.string().min(1, 'Severity is required'),
  estimated_cost: z.string().min(1, 'Estimated cost is required'),
  estimated_hours: z.string().optional(),
});

export function JobDetailsPage() {
  const { jobId } = useParams<{ jobId: string }>();
  const navigate = useNavigate();
  const { permissions, user } = useAuth();
  const canSeeInternalNotes = hasInternalNotesAccess(permissions);
  const [statusError, setStatusError] = useState('');
  const [quoteEmailStatus, setQuoteEmailStatus] = useState('');
  const { data: appSettings } = useQuery<any>(() => apiClient.getSettings());
  const canRequestReapproval = user?.role === 'administrator' || appSettings?.technicians_can_request_reapproval === '1';
  const statusOptions = JOB_STATUS_OPTIONS.filter((s) => s !== 're_quote_pending' || canRequestReapproval);
  const [showRepairModal, setShowRepairModal] = useState(false);
  const [editingRepairId, setEditingRepairId] = useState<number | null>(null);
  // Which option bundle a newly-added repair goes into -- set by which box's "+ Add Repair"
  // (or the top-level "+ Add Another Repair Option") was clicked. Irrelevant when editing an
  // existing repair, since editing never moves it between bundles.
  const [addRepairOptionNumber, setAddRepairOptionNumber] = useState(1);
  const [messageText, setMessageText] = useState('');
  const [internalNoteText, setInternalNoteText] = useState('');
  const [sendingMessage, setSendingMessage] = useState(false);
  const [sendingNote, setSendingNote] = useState(false);
  const [editingMessageId, setEditingMessageId] = useState<number | null>(null);
  const [editText, setEditText] = useState('');
  const [savingEdit, setSavingEdit] = useState(false);
  const [searchParams] = useSearchParams();
  const highlightedMessageId = searchParams.get('msg');
  const messageRefs = useRef<Record<number, HTMLDivElement | null>>({});

  const { data: job, isLoading: jobLoading, error: jobError, refetch: refetchJob } = useQuery<any>(() => apiClient.getJob(jobId!), [jobId]);

  const handleStatusChange = async (newStatus: string) => {
    setStatusError('');
    try {
      await apiClient.updateJob(jobId!, { status: newStatus });
      refetchJob();
    } catch (err: any) {
      setStatusError(err?.response?.data?.message || 'Failed to update status');
    }
  };

  const handleResultChange = async (newResult: string) => {
    // Empty string, not null -- JobsController::update() filters out null values, so an empty
    // string is how "clear it back to not-set" actually survives the round trip.
    await apiClient.updateJob(jobId!, { result: newResult });
    refetchJob();
  };

  const [subject, setSubject] = useState('');
  const [internalNotes, setInternalNotes] = useState('');
  const [customerComplaint, setCustomerComplaint] = useState('');
  const [shopRecommendation, setShopRecommendation] = useState('');
  const [customerNotes, setCustomerNotes] = useState('');
  const [jobNumber, setJobNumber] = useState('');
  const [stockCode, setStockCode] = useState('');
  const [isNegligence, setIsNegligence] = useState(false);

  const [deviceType, setDeviceType] = useState('');
  const [deviceTypeOther, setDeviceTypeOther] = useState('');
  const [extras, setExtras] = useState<ExtraItem[]>([]);

  const [savingDetails, setSavingDetails] = useState(false);
  const [detailsSaved, setDetailsSaved] = useState(false);
  const [isDirty, setIsDirty] = useState(false);

  useEffect(() => {
    if (!job) return;
    setSubject(job.subject || '');
    setInternalNotes(job.internal_notes || '');
    setCustomerComplaint(job.customer_complaint || '');
    setShopRecommendation(job.shop_recommendation || '');
    setCustomerNotes(job.customer_notes || '');
    setJobNumber(job.job_number || '');
    setStockCode(job.stock_code || '');
    setIsNegligence(job.negligence === 'customer');

    const isPreset = DEVICE_TYPE_OPTIONS.includes(job.device_type);
    setDeviceType(job.device_type ? (isPreset ? job.device_type : 'Other') : '');
    setDeviceTypeOther(job.device_type && !isPreset ? job.device_type : '');
    let parsedExtras: any[] = [];
    if (job.extras) {
      try {
        parsedExtras = typeof job.extras === 'string' ? JSON.parse(job.extras) : job.extras;
      } catch {
        parsedExtras = [];
      }
    }
    // Older jobs (V3 import) stored extras as plain strings, e.g. ["charger"] --
    // normalize to the {item, qty} shape the editor expects.
    const normalized: ExtraItem[] = Array.isArray(parsedExtras)
      ? parsedExtras
          .map((e) => (typeof e === 'string' ? { item: e.charAt(0).toUpperCase() + e.slice(1) } : e))
          .filter((e) => e && e.item)
      : [];
    setExtras(normalized);
    setIsDirty(false);
  }, [job]);

  // Device Type, Extras, and Notes & Findings all live-edit into local state only -- nothing
  // hits the server until "Save Details" is pressed, which saves everything together in one go.
  const markDirty = <T,>(setter: (v: T) => void) => (v: T) => {
    setter(v);
    setIsDirty(true);
    setDetailsSaved(false);
  };
  const handleSubjectChange = markDirty(setSubject);
  const handleInternalNotesChange = markDirty(setInternalNotes);
  const handleDeviceTypeChange = markDirty(setDeviceType);
  const handleDeviceTypeOtherChange = markDirty(setDeviceTypeOther);
  const handleExtrasChange = markDirty(setExtras);
  const handleCustomerComplaintChange = markDirty(setCustomerComplaint);
  const handleShopRecommendationChange = markDirty(setShopRecommendation);
  const handleCustomerNotesChange = markDirty(setCustomerNotes);
  const handleJobNumberChange = markDirty(setJobNumber);
  const handleStockCodeChange = markDirty(setStockCode);

  const handleSaveDetails = async () => {
    const scrollY = window.scrollY;
    setSavingDetails(true);
    setDetailsSaved(false);
    try {
      const resolvedType = deviceType === 'Other' ? deviceTypeOther.trim() : deviceType;
      if (job.device_id && resolvedType) {
        await apiClient.updateDevice(job.device_id, { type: toTitleCase(resolvedType) });
      }
      const detailsPayload: any = {
        extras,
        // Job number stays editable, but never save it blank -- fall back to whatever it
        // already was rather than wiping an identifier used everywhere (PDFs, search, etc).
        job_number: jobNumber.trim() || job.job_number,
        stock_code: stockCode,
        // Empty string, not null -- JobsController::update() filters out null values entirely
        // (see handleResultChange in JobsListPage), so an empty string is how "clear it back
        // to blank" actually survives the round trip.
        subject: subject.trim() ? toTitleCase(subject) : '',
        customer_complaint: toTitleCase(customerComplaint),
        shop_recommendation: toTitleCase(shopRecommendation),
        customer_notes: toTitleCase(customerNotes),
        negligence: isNegligence ? 'customer' : '',
      };
      // Only ever sent by someone who can actually see the current value -- a non-Technical
      // staff member's blank local state (the field is hidden from them entirely) must never
      // overwrite what's already saved.
      if (canSeeInternalNotes) {
        detailsPayload.internal_notes = internalNotes.trim() ? toTitleCase(internalNotes) : '';
      }
      await apiClient.updateJob(jobId!, detailsPayload);
      await refetchJob();
      setIsDirty(false);
      setDetailsSaved(true);
      requestAnimationFrame(() => {
        window.scrollTo(0, scrollY);
      });
    } finally {
      setSavingDetails(false);
    }
  };

  // Non-admin staff: delete goes ahead immediately (same as every other delete in the
  // app -- it's a soft delete, recoverable from Recently Deleted). Admins get an extra
  // review step first: a popup showing exactly what's about to be deleted, so a
  // higher-consequence action doesn't happen from a stray click. See feedback memory
  // on this project for why the friction is asymmetric this way.
  const [showAdminDeleteConfirm, setShowAdminDeleteConfirm] = useState(false);
  const [deletingJob, setDeletingJob] = useState(false);
  const isAdmin = user?.role === 'administrator';

  const performDeleteJob = async () => {
    setDeletingJob(true);
    try {
      await apiClient.deleteJob(jobId!);
      navigate(-1);
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Failed to delete job');
      setDeletingJob(false);
    }
  };

  const handleDeleteJobClick = () => {
    if (isAdmin) {
      setShowAdminDeleteConfirm(true);
      return;
    }
    if (!window.confirm(`Delete job ${job.job_number}? This cannot be undone.`)) return;
    performDeleteJob();
  };

  const handleBackToJobs = async () => {
    if (isDirty) {
      if (window.confirm('You have unsaved changes to Device Details / Notes. Save before leaving?')) {
        await handleSaveDetails();
      }
    }
    navigate(-1);
  };

  const { data: messages, refetch: refetchMessages } = useQuery<any[]>(() => apiClient.getJobMessages(jobId!), [jobId]);

  const handleSendMessage = async () => {
    if (!messageText.trim()) return;
    setSendingMessage(true);
    try {
      await apiClient.sendJobMessage(jobId!, messageText.trim(), false);
      setMessageText('');
      refetchMessages();
    } finally {
      setSendingMessage(false);
    }
  };

  const handleSendNote = async () => {
    if (!internalNoteText.trim()) return;
    setSendingNote(true);
    try {
      await apiClient.sendJobMessage(jobId!, internalNoteText.trim(), true);
      setInternalNoteText('');
      refetchMessages();
    } finally {
      setSendingNote(false);
    }
  };

  const handleDeleteMessage = async (messageId: number) => {
    if (!window.confirm('Delete this message?')) return;
    try {
      await apiClient.deleteJobMessage(jobId!, messageId);
      refetchMessages();
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Failed to delete message');
    }
  };

  const handleStartEdit = (m: any) => {
    setEditingMessageId(m.id);
    setEditText(m.message);
  };

  const handleCancelEdit = () => {
    setEditingMessageId(null);
    setEditText('');
  };

  const handleSaveEdit = async (messageId: number) => {
    if (!editText.trim()) return;
    setSavingEdit(true);
    try {
      await apiClient.updateJobMessage(jobId!, messageId, editText.trim());
      setEditingMessageId(null);
      setEditText('');
      refetchMessages();
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Failed to update message');
    } finally {
      setSavingEdit(false);
    }
  };

  // Jumps straight to the message a "New Messages" popup/notification linked to (?msg=<id>),
  // rather than making the reader scroll through the whole thread to find it.
  useEffect(() => {
    if (!highlightedMessageId || !messages) return;
    const el = messageRefs.current[Number(highlightedMessageId)];
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }, [highlightedMessageId, messages]);

  const { data: repairs, isLoading: repairsLoading, refetch: refetchRepairs } = useQuery<any[]>(
    () => apiClient.getJobRepairs(jobId!),
    [jobId]
  );

  // Groups repairs by option_number. With everything at option 1 (the common case -- no real
  // choice being offered), this renders identically to a flat list, no "Option" labels
  // anywhere. 2+ groups makes this a genuine multi-choice repair -- see QuotesController::
  // syncFromRepairs() for the matching server-side grouping/total logic.
  const repairGroups = useMemo(() => {
    const groups: Record<number, any[]> = {};
    (repairs || []).forEach((r: any) => {
      const opt = r.option_number || 1;
      (groups[opt] = groups[opt] || []).push(r);
    });
    return groups;
  }, [repairs]);
  const optionNumbers = Object.keys(repairGroups).map(Number).sort((a, b) => a - b);
  const isMultiOption = optionNumbers.length > 1;
  const nextOptionNumber = (optionNumbers[optionNumbers.length - 1] || 1) + 1;

  // Identifying a repair with a price auto-creates/syncs a quote for this job, published
  // immediately rather than sitting as a draft (see QuotesController::syncFromRepairs()) --
  // once one exists, the action button below should open it for review instead of starting
  // a duplicate.
  const { data: jobQuotes, refetch: refetchJobQuotes } = useQuery<any[]>(
    () => apiClient.getQuotes({ job_id: jobId }),
    [jobId]
  );
  const linkedQuote = jobQuotes?.[0];

  // Once a job has a real invoice (however it got created -- "Create Invoice Directly" or
  // converting the quote), Edit Quote / Create Quote / Create Invoice Directly must all go
  // away and be replaced by a single Edit Invoice action. Otherwise staff can (and did --
  // confirmed 2026-08-12) click "Create Invoice Directly" again on an already-invoiced job
  // and get a silent duplicate invoice. A voided invoice doesn't count -- that means the
  // original was cancelled, so the job should still be invoice-able again.
  const { data: jobInvoices } = useQuery<any[]>(
    () => apiClient.getInvoices({ job_id: jobId }),
    [jobId]
  );
  const linkedInvoice = jobInvoices?.find((inv: any) => inv.status !== 'void');

  // Repairs already identified on OTHER jobs against this same physical device (matched by
  // serial), so staff can see what was done before without it silently affecting this job.
  const { data: pastRepairs } = useQuery<any[]>(
    () => apiClient.getPastRepairsForSerial(job.device_serial_number, jobId!),
    [job?.device_serial_number, jobId],
    { skip: !job?.device_serial_number }
  );

  const { data: checklists } = useQuery<any[]>(() => apiClient.getJobChecklists(jobId!), [jobId]);

  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit, setValue } = useForm(
    repairSchema,
    async (data) => {
      const payload: any = {
        fault_description: toTitleCase(data.fault_description),
        fault_category: data.fault_category,
        fault_severity: data.fault_severity,
        estimated_cost: parseFloat(data.estimated_cost),
        estimated_hours: data.estimated_hours ? parseFloat(data.estimated_hours) : null,
      };
      if (editingRepairId) {
        // Editing never moves a repair between option bundles -- only which "+ Add Repair"
        // button created it decides that.
        await apiClient.updateRepair(editingRepairId, payload);
      } else {
        payload.option_number = addRepairOptionNumber;
        await apiClient.addRepair(jobId!, payload);
      }
      setShowRepairModal(false);
      setEditingRepairId(null);
      refetchRepairs();
      refetchJobQuotes();
    }
  );

  const handleOpenAddRepair = (optionNumber = 1) => {
    setEditingRepairId(null);
    setAddRepairOptionNumber(optionNumber);
    setShowRepairModal(true);
  };

  const handleEditRepair = (repair: any) => {
    setEditingRepairId(repair.id);
    setValue('fault_description', repair.fault_description || '');
    setValue('fault_category', repair.fault_category || '');
    setValue('fault_severity', repair.fault_severity || '');
    setValue('estimated_cost', String(repair.estimated_cost ?? ''));
    setValue('estimated_hours', repair.estimated_hours != null ? String(repair.estimated_hours) : '');
    setShowRepairModal(true);
  };

  const handleUsePastRepair = (pr: any) => {
    setValue('fault_description', pr.fault_description || '');
    setValue('fault_category', pr.fault_category || '');
    setValue('fault_severity', pr.fault_severity || '');
    setValue('estimated_cost', pr.estimated_cost != null ? String(pr.estimated_cost) : '');
    setValue('estimated_hours', pr.estimated_hours != null ? String(pr.estimated_hours) : '');
  };

  const handleDeleteRepair = async (repairId: number) => {
    if (!window.confirm('Delete this identified repair?')) return;
    await apiClient.deleteRepair(repairId);
    refetchRepairs();
    refetchJobQuotes();
  };

  if (!job && jobLoading) return <Layout><div>Loading...</div></Layout>;
  if (!job) {
    return (
      <Layout>
        <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">
          {jobError || 'Job not found.'}
        </div>
      </Layout>
    );
  }

  // Quick Print offers whichever documents actually exist for this job -- Job Card is
  // always available, Quote/Invoice only once one's been created (see linkedQuote/
  // linkedInvoice above). One shared control instead of a separate icon row per document.
  const token = localStorage.getItem('auth_token') || '';
  const quickPrintDocs: DocumentOption[] = [
    {
      key: 'job_card',
      label: 'Job Card',
      fetchPdf: () => apiClient.getJobCardPdf(jobId!),
      pdfUrl: `/api/v4/jobs/${jobId}/pdf?token=${token}`,
      filename: formatPdfFilename(job?.customer_name, job?.job_number || 'JobCard', job?.stock_code),
    },
  ];
  if (linkedQuote) {
    quickPrintDocs.push({
      key: 'quote',
      label: `Quote${linkedQuote.status === 'draft' ? ' (Draft)' : ''}`,
      fetchPdf: () => apiClient.getQuotePdf(linkedQuote.id),
      pdfUrl: `/api/v4/quotes/${linkedQuote.id}/pdf?token=${token}`,
      filename: formatPdfFilename(job?.customer_name, linkedQuote.quote_number, job?.stock_code),
      // Matches QuotesListPage's own "Email Quote" gating -- once converted, the quote
      // is emailed as its resulting invoice instead, not as a quote anymore.
      onEmail: linkedQuote.status === 'converted' ? undefined : () => {
        setQuoteEmailStatus('Sending...');
        apiClient.sendQuoteEmail(linkedQuote.id)
          .then((res) => setQuoteEmailStatus(`Emailed to ${res.data.data.sent_to}`))
          .catch((err) => setQuoteEmailStatus(err?.response?.data?.message || 'Failed to email quote'));
      },
    });
  }
  if (linkedInvoice) {
    quickPrintDocs.push({
      key: 'invoice',
      label: 'Invoice',
      fetchPdf: () => apiClient.getInvoicePdf(linkedInvoice.id),
      pdfUrl: `/api/v4/invoices/${linkedInvoice.id}/pdf?token=${token}`,
      filename: formatPdfFilename(job?.customer_name, linkedInvoice.invoice_number, job?.stock_code),
      onEmail: () => navigate(`/invoices/${linkedInvoice.id}/send`),
    });
  }

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <div className="flex flex-wrap items-center justify-between gap-3 mb-6">
          <h1 className="text-2xl sm:text-3xl font-bold">Job Details</h1>
          <div className="flex flex-wrap items-center gap-2">
            <PermissionGate resource="jobs" action="pdf" recordOwnerId={job?.created_by}>
              <DocumentActions documents={quickPrintDocs} />
            </PermissionGate>
            <PermissionGate resource="jobs" action="delete" recordOwnerId={job?.created_by}>
              <button
                type="button"
                title="Delete Job"
                aria-label="Delete Job"
                onClick={handleDeleteJobClick}
                disabled={deletingJob}
                className="p-2 rounded-md text-gray-500 hover:text-red-600 hover:bg-red-50 disabled:opacity-50 transition"
              >
                <TrashIcon />
              </button>
            </PermissionGate>
            <Button type="button" variant="primary" onClick={handleSaveDetails} disabled={savingDetails}>
              {savingDetails ? 'Saving...' : 'Save'}
            </Button>
            <Button type="button" variant="secondary" onClick={handleBackToJobs}>
              Back to Jobs
            </Button>
          </div>
        </div>
        {quoteEmailStatus && <p className="text-xs text-gray-500 -mt-4 mb-4">{quoteEmailStatus}</p>}

        {/* Job Summary */}
        <div className="bg-white p-6 rounded-lg shadow mb-6">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <p className="text-sm text-gray-600">Job #</p>
              <input
                type="text"
                value={jobNumber}
                onChange={(e) => handleJobNumberChange(e.target.value)}
                className="text-lg font-semibold border border-gray-300 rounded-md px-2 py-1 w-full max-w-[200px]"
              />
              {job?.stock_code && <p className="text-sm text-gray-600">Stock Code: {job.stock_code}</p>}
              {job?.created_by_name && <p className="text-xs text-gray-500">Added by {job.created_by_name}</p>}
            </div>
            <div>
              <p className="text-sm text-gray-600">Customer</p>
              <p className="text-lg font-semibold">{job?.customer_name}</p>
              {job && (
                <OwnerInfoToggle
                  customerId={job.customer_id}
                  ownerCustomerId={job.customer_owner_customer_id}
                  ownerName={job.owner_name}
                  branchName={job.branch_customer_name}
                  initialValue={!!job.customer_use_owner_info_on_documents}
                />
              )}
            </div>
            <div>
              <p className="text-sm text-gray-600">Device</p>
              <p className="text-lg font-semibold">
                {job?.device_brand} {job?.device_model}
              </p>
              <p className="text-sm text-gray-600">{job?.device_type ? `${job.device_type} — ` : ''}{job?.device_serial_number}</p>
            </div>
            <div>
              <p className="text-sm text-gray-600">Status</p>
              <select
                value={job?.status || ''}
                onChange={(e) => handleStatusChange(e.target.value)}
                className="text-lg font-semibold text-primary border border-gray-300 rounded-md px-2 py-1 cursor-pointer"
              >
                {job?.status && !statusOptions.includes(job.status) && (
                  <option value={job.status}>{jobStatusLabel(job.status)}</option>
                )}
                {statusOptions.map((s) => (
                  <option key={s} value={s}>{jobStatusLabel(s)}</option>
                ))}
              </select>
              {statusError && <p className="text-xs text-red-600 mt-1">{statusError}</p>}
              {job?.approved_by && (
                <p className={`text-[10px] mt-1 ${job.decision_status === 'declined' ? 'text-red-600' : 'text-gray-500'}`}>
                  {job.decision_status === 'declined' ? 'Declined' : 'Approved'} by {job.approved_by} on {formatDateTime(job.approved_at)}
                  {job.decision_status === 'declined' && job.decision_declined_reason ? ` — ${job.decision_declined_reason}` : ''}
                </p>
              )}
              <div className="mt-2">
                <p className="text-sm text-gray-600">Repair Result</p>
                <select
                  value={job?.result || ''}
                  onChange={(e) => handleResultChange(e.target.value)}
                  className={`text-sm font-semibold border border-gray-300 rounded-md px-2 py-1 cursor-pointer ${jobResultTextColor(job?.result)}`}
                >
                  <option value="">-- Not Set --</option>
                  {Object.keys(JOB_RESULT_LABELS).map((r) => (
                    <option key={r} value={r}>{JOB_RESULT_LABELS[r]}</option>
                  ))}
                </select>
              </div>
            </div>
            <div>
              <p className="text-sm text-gray-600">Intake Date</p>
              <p className="text-lg font-semibold">{formatDate(job?.intake_date)}</p>
            </div>
            {/* Negligence flag */}
            <div>
              <p className="text-sm text-gray-600">Liability</p>
              <label className="flex items-center gap-2 cursor-pointer mt-1">
                <input
                  type="checkbox"
                  checked={isNegligence}
                  onChange={(e) => { markDirty(setIsNegligence)(e.target.checked); }}
                  className="w-4 h-4 accent-red-600"
                />
                <span className={`text-sm font-semibold ${isNegligence ? 'text-red-700' : 'text-gray-600'}`}>
                  Customer Negligence
                </span>
              </label>
              {isNegligence && (
                <span className="inline-block mt-1 text-xs font-bold text-red-700 bg-red-100 border border-red-300 px-2 py-0.5 rounded">
                  ⚠ Will appear on Job Card, Quote &amp; Invoice
                </span>
              )}
            </div>
          </div>
          {job?.intake_notes && (
            <div className="mt-4 pt-4 border-t">
              <p className="text-sm text-gray-600">Intake Notes</p>
              <p className="text-gray-800">{job.intake_notes}</p>
            </div>
          )}
        </div>

        {/* Device Details + Notes & Findings -- one combined form, one Save button for both */}
        <div className="bg-white p-6 rounded-lg shadow mb-6">
          <h2 className="text-xl font-bold mb-4">Device Details</h2>
          <SelectField
            label="Type"
            value={deviceType}
            onChange={(e) => handleDeviceTypeChange(e.target.value)}
            disabled={savingDetails}
          >
            <option value="">-- Select Type --</option>
            {DEVICE_TYPE_OPTIONS.map((t) => (
              <option key={t} value={t}>{t}</option>
            ))}
            <option value="Other">Other...</option>
          </SelectField>
          {deviceType === 'Other' && (
            <TextField
              label="Specify Type"
              titleCase
              value={deviceTypeOther}
              onChange={(e) => handleDeviceTypeOtherChange(e.target.value)}
              disabled={savingDetails}
            />
          )}
          <TextField
            label="Stock Code"
            value={stockCode}
            onChange={(e) => handleStockCodeChange(e.target.value)}
            disabled={savingDetails}
            placeholder="Shop inventory code -- carried over to any checklist created from this job"
          />
          <ExtrasEditor extras={extras} onChange={handleExtrasChange} disabled={savingDetails} />

          <h2 className="text-xl font-bold mb-4 mt-6 pt-6 border-t">Notes & Findings</h2>
          <TextField
            label="Subject (optional -- shown on PDFs only when filled in)"
            titleCase
            value={subject}
            onChange={(e) => handleSubjectChange(e.target.value)}
            disabled={savingDetails}
            placeholder="Leave blank to omit from the PDF"
          />
          <TextareaField
            label="Customer Complaint"
            titleCase
            value={customerComplaint}
            onChange={(e) => handleCustomerComplaintChange(e.target.value)}
            rows={3}
            placeholder="What does the customer say is wrong?"
          />
          <TextareaField
            label="Shop Found"
            titleCase
            value={shopRecommendation}
            onChange={(e) => handleShopRecommendationChange(e.target.value)}
            rows={3}
            placeholder="What our shop found / our observations about the device..."
          />
          <TextareaField
            label="Notes For Customer (visible in their client portal)"
            titleCase
            value={customerNotes}
            onChange={(e) => handleCustomerNotesChange(e.target.value)}
            rows={3}
            placeholder="Anything you want the customer to see about this job..."
          />
          {canSeeInternalNotes && (
            <TextareaField
              label="Internal Notes (Technical/Admin only -- never shown to the client or on any PDF)"
              titleCase
              value={internalNotes}
              onChange={(e) => handleInternalNotesChange(e.target.value)}
              rows={3}
              placeholder="Staff-only notes about this job..."
            />
          )}
          <div className="flex items-center gap-3 pt-2">
            <Button type="button" variant="primary" onClick={handleSaveDetails} disabled={savingDetails}>
              {savingDetails ? 'Saving...' : 'Save Details'}
            </Button>
            {detailsSaved && <span className="text-sm text-green-600">Saved.</span>}
            {isDirty && !detailsSaved && <span className="text-sm text-amber-600">Unsaved changes</span>}
          </div>
        </div>

        {/* Repairs List */}
        <div className="bg-white p-6 rounded-lg shadow mb-6">
          <div className="flex items-center justify-between mb-4">
            <h2 className="text-xl font-bold">Identified Repairs</h2>
            <Button type="button" variant="primary" onClick={() => handleOpenAddRepair(1)}>
              + Add Repair
            </Button>
          </div>

          {repairsLoading ? (
            <p>Loading repairs...</p>
          ) : !repairs || repairs.length === 0 ? (
            <p className="text-gray-600">No repairs identified yet</p>
          ) : (
            <div className="space-y-4">
              {optionNumbers.map((optionNumber) => (
                <div key={optionNumber} className={isMultiOption ? 'border-2 border-primary/30 rounded-lg p-3' : ''}>
                  {isMultiOption && (
                    <div className="flex items-center justify-between mb-2">
                      <h3 className="font-bold text-primary">Option {optionNumber}</h3>
                      <span className="text-sm font-semibold text-primary">
                        {formatCurrency(repairGroups[optionNumber].reduce((sum: number, r: any) => sum + parseFloat(r.estimated_cost || 0), 0))}
                      </span>
                    </div>
                  )}
                  <div className="space-y-3">
                    {repairGroups[optionNumber].map((repair: any) => (
                      <div key={repair.id} className="border rounded p-3 bg-gray-50">
                        <div className="flex items-start justify-between">
                          <div>
                            <p className="font-semibold">{repair.fault_description}</p>
                            <p className="text-sm text-gray-600">
                              {repair.fault_category} • Severity: {repair.fault_severity}
                            </p>
                          </div>
                          <div className="text-right">
                            <p className="font-semibold text-primary">{formatCurrency(repair.estimated_cost)}</p>
                            {repair.estimated_hours && (
                              <p className="text-sm text-gray-600">{repair.estimated_hours} hrs</p>
                            )}
                            <div className="flex gap-2 mt-1 justify-end">
                              <button type="button" onClick={() => handleEditRepair(repair)} className="text-xs text-primary hover:underline">
                                Edit
                              </button>
                              <button type="button" onClick={() => handleDeleteRepair(repair.id)} className="text-xs text-red-600 hover:underline">
                                Delete
                              </button>
                            </div>
                          </div>
                        </div>
                      </div>
                    ))}
                  </div>
                  {isMultiOption && (
                    <button
                      type="button"
                      onClick={() => handleOpenAddRepair(optionNumber)}
                      className="mt-2 text-xs text-primary hover:underline"
                    >
                      + Add Repair to Option {optionNumber}
                    </button>
                  )}
                </div>
              ))}
              <button
                type="button"
                onClick={() => handleOpenAddRepair(nextOptionNumber)}
                className="text-sm text-primary hover:underline"
              >
                + Add Another Repair Option
              </button>
            </div>
          )}
        </div>

        <div className="bg-white p-6 rounded-lg shadow mb-6">
          <div className="flex items-center justify-between mb-4">
            <h2 className="text-xl font-bold">Checklists</h2>
            <Button type="button" variant="secondary" onClick={() => navigate(`/checklists/new?jobId=${jobId}`)}>
              + Add Checklist
            </Button>
          </div>
          {checklists && checklists.length > 0 ? (
            <div className="space-y-2">
              {checklists.map((c: any) => (
                <div
                  key={c.id}
                  onClick={() => navigate(`/checklists/${c.id}`)}
                  className="border rounded p-3 bg-gray-50 hover:bg-gray-100 cursor-pointer flex items-center justify-between"
                >
                  <span className="font-semibold">{c.checklist_number}</span>
                  <span className="text-sm text-gray-600">{formatDate(c.created_at)}</span>
                </div>
              ))}
            </div>
          ) : (
            <p className="text-gray-600 text-sm">No checklist yet</p>
          )}
        </div>

        {/* Messages */}
        <div className="bg-white p-6 rounded-lg shadow mb-6">
          <h2 className="text-xl font-bold mb-4 flex items-center gap-2">
            Messages
            {job?.unread_messages > 0 && (
              <span className="inline-flex items-center justify-center min-w-[20px] h-[20px] px-1.5 text-xs font-bold bg-red-600 text-white rounded-full">
                {job.unread_messages}
              </span>
            )}
          </h2>

          {!messages || messages.length === 0 ? (
            <p className="text-gray-600 text-sm mb-4">No messages yet on this job.</p>
          ) : (
            <div className="space-y-3 mb-4 max-h-96 overflow-y-auto">
              {messages.map((m: any) =>
                m.is_internal ? (
                  <div key={m.id} className="p-3 rounded border border-red-300 bg-red-50">
                    <div className="flex items-center justify-between mb-1">
                      <span className="text-sm font-semibold text-red-800">
                        {m.sender_name}
                        <span className="ml-2 text-[10px] font-semibold text-red-800 bg-red-200 px-1.5 py-0.5 rounded uppercase">
                          Internal Note
                        </span>
                      </span>
                      <div className="flex items-center gap-2">
                        <span className="text-xs text-gray-500">{formatDate(m.created_at)}</span>
                        {permissions.messaging.mode === 'full' && (
                          <button
                            type="button"
                            onClick={() => handleDeleteMessage(m.id)}
                            className="text-xs text-red-700 hover:underline"
                          >
                            Delete
                          </button>
                        )}
                      </div>
                    </div>
                    <p className="text-sm text-red-900 whitespace-pre-wrap">{m.message}</p>
                  </div>
                ) : (
                  <div
                    key={m.id}
                    ref={(el) => { messageRefs.current[m.id] = el; }}
                    className={`flex ${m.sender_type === 'staff' ? 'justify-end' : 'justify-start'}`}
                  >
                    <div className={`${editingMessageId === m.id ? 'w-full sm:max-w-[85%]' : 'max-w-[75%]'} ${m.sender_type === 'staff' ? 'items-end' : 'items-start'} flex flex-col`}>
                      {editingMessageId === m.id ? (
                        <div className="w-full">
                          <textarea
                            value={editText}
                            onChange={(e) => setEditText(e.target.value)}
                            autoFocus
                            rows={5}
                            disabled={savingEdit}
                            className="w-full min-w-[260px] border border-primary rounded-md px-3 py-2 text-sm resize-y focus:outline-none focus:ring-1 focus:ring-primary"
                          />
                          <div className="flex justify-end gap-2 mt-1">
                            <button type="button" onClick={handleCancelEdit} className="text-[11px] text-gray-500 hover:underline">
                              Cancel
                            </button>
                            <button
                              type="button"
                              onClick={() => handleSaveEdit(m.id)}
                              disabled={savingEdit || !editText.trim()}
                              className="text-[11px] text-primary font-semibold hover:underline disabled:opacity-50"
                            >
                              {savingEdit ? 'Saving...' : 'Save'}
                            </button>
                          </div>
                        </div>
                      ) : (
                        <div
                          className={`px-3 py-2 rounded-lg transition-shadow ${
                            m.sender_type === 'staff' ? 'bg-primary text-white rounded-br-none' : 'bg-success text-white rounded-bl-none'
                          } ${String(m.id) === highlightedMessageId ? 'ring-4 ring-yellow-300' : ''}`}
                        >
                          <p className="text-sm whitespace-pre-wrap">{m.message}</p>
                        </div>
                      )}
                      <div className="flex items-center gap-1.5 mt-0.5 px-1">
                        <span className="text-[11px] text-gray-500">
                          {m.sender_name} &middot; {formatDate(m.created_at)}
                          {m.edited_at && <span className="italic"> &middot; edited</span>}
                        </span>
                        {m.sender_type === 'staff' && <ReadTicks read={!!m.read_by_customer} />}
                        {m.sender_type === 'staff' && permissions.messaging.mode === 'full' && !m.read_by_customer && editingMessageId !== m.id && (
                          <>
                            <button
                              type="button"
                              onClick={() => handleStartEdit(m)}
                              className="text-[11px] text-primary hover:underline"
                            >
                              Edit
                            </button>
                            <button
                              type="button"
                              onClick={() => handleDeleteMessage(m.id)}
                              className="text-[11px] text-red-600 hover:underline"
                            >
                              Delete
                            </button>
                          </>
                        )}
                      </div>
                    </div>
                  </div>
                )
              )}
            </div>
          )}

          {permissions.messaging.mode === 'full' ? (
            <>
              <div className="border-t pt-4">
                <TextareaField
                  titleCase
                  label="Send a message"
                  value={messageText}
                  onChange={(e) => setMessageText(e.target.value)}
                  rows={2}
                  placeholder="Type a message to the customer..."
                  disabled={sendingMessage}
                />
                <div className="flex justify-end mt-2">
                  <Button type="button" variant="primary" onClick={handleSendMessage} disabled={sendingMessage || !messageText.trim()}>
                    {sendingMessage ? 'Sending...' : 'Send'}
                  </Button>
                </div>
              </div>

              <div className="border-t border-red-200 mt-4 pt-4">
                <label className="block text-sm font-semibold text-red-800 mb-1">Internal Note (staff only, customer won't see this)</label>
                <textarea
                  value={internalNoteText}
                  onChange={(e) => setInternalNoteText(e.target.value)}
                  onBlur={(e) => setInternalNoteText(toTitleCase(e.target.value))}
                  rows={2}
                  placeholder="Add a note for staff only..."
                  disabled={sendingNote}
                  className="w-full border border-red-300 bg-red-50 rounded-md px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-red-400"
                />
                <div className="flex justify-end mt-2">
                  <button
                    type="button"
                    onClick={handleSendNote}
                    disabled={sendingNote || !internalNoteText.trim()}
                    className="px-4 py-2 bg-red-600 text-white text-sm font-medium rounded-md hover:bg-red-700 disabled:opacity-50"
                  >
                    {sendingNote ? 'Saving...' : 'Add Internal Note'}
                  </button>
                </div>
              </div>
            </>
          ) : (
            <p className="text-xs text-gray-500 border-t pt-4">You have read-only access to messages.</p>
          )}
        </div>

        {/* Action Buttons */}
        <div className="flex gap-3">
          <Button type="button" variant="primary" onClick={handleSaveDetails} disabled={savingDetails}>
            {savingDetails ? 'Saving...' : 'Save'}
          </Button>
          {linkedInvoice ? (
            <Button type="button" variant="primary" onClick={() => navigate(`/invoices/${linkedInvoice.id}/edit`)}>
              Edit Invoice
            </Button>
          ) : linkedQuote ? (
            <>
              <Button type="button" variant="primary" onClick={() => navigate(`/quotes/${linkedQuote.id}/edit`)}>
                Edit Quote{linkedQuote.status === 'draft' ? ' (Draft)' : ''}
              </Button>
              <Button type="button" variant="secondary" onClick={() => navigate(`/invoices/new?jobId=${jobId}`)}>
                Create Invoice Directly
              </Button>
            </>
          ) : (
            <>
              <Button type="button" variant="primary" onClick={() => navigate(`/quotes/new?jobId=${jobId}`)}>
                Create Quote
              </Button>
              <Button type="button" variant="secondary" onClick={() => navigate(`/invoices/new?jobId=${jobId}`)}>
                Create Invoice Directly
              </Button>
            </>
          )}
          <Button type="button" variant="secondary" onClick={() => navigate(`/fault-reports/new?jobId=${jobId}`)}>
            Create Fault Report
          </Button>
          <PermissionGate resource="jobs" action="delete" recordOwnerId={job?.created_by}>
            <Button type="button" variant="danger" className="ml-auto" onClick={handleDeleteJobClick}>
              Delete Job
            </Button>
          </PermissionGate>
        </div>
      </div>

      {/* Admin delete review popup -- lets the admin see exactly what they're about to
          delete before committing, rather than a bare browser confirm(). */}
      <Modal isOpen={showAdminDeleteConfirm} onClose={() => setShowAdminDeleteConfirm(false)} title="Delete This Job?">
        <div className="space-y-3">
          <p className="text-sm text-gray-600">Review before deleting -- this moves the job to Recently Deleted (recoverable by an admin), but any linked quote or invoice will be orphaned from it.</p>
          <div className="text-sm border border-gray-200 rounded-md divide-y">
            <div className="px-3 py-2 flex justify-between"><span className="text-gray-500">Job</span><span className="font-semibold">{job?.job_number}</span></div>
            <div className="px-3 py-2 flex justify-between"><span className="text-gray-500">Customer</span><span className="font-semibold">{job?.customer_name}</span></div>
            <div className="px-3 py-2 flex justify-between"><span className="text-gray-500">Device</span><span className="font-semibold">{[job?.device_brand, job?.device_model].filter(Boolean).join(' ') || '—'}</span></div>
            <div className="px-3 py-2 flex justify-between"><span className="text-gray-500">Status</span><span className="font-semibold">{job?.status ? jobStatusLabel(job.status) : '—'}</span></div>
            {(linkedQuote || linkedInvoice) && (
              <div className="px-3 py-2 flex justify-between text-amber-700">
                <span>Linked records</span>
                <span className="font-semibold">{[linkedQuote && `Quote ${linkedQuote.quote_number}`, linkedInvoice && `Invoice ${linkedInvoice.invoice_number}`].filter(Boolean).join(', ')}</span>
              </div>
            )}
          </div>
          <div className="flex justify-end gap-2 pt-1">
            <Button type="button" variant="secondary" onClick={() => setShowAdminDeleteConfirm(false)} disabled={deletingJob}>
              Cancel
            </Button>
            <Button type="button" variant="danger" onClick={() => { setShowAdminDeleteConfirm(false); performDeleteJob(); }} disabled={deletingJob}>
              {deletingJob ? 'Deleting...' : 'Yes, Delete Job'}
            </Button>
          </div>
        </div>
      </Modal>

      {/* Add Repair Modal */}
      <Modal isOpen={showRepairModal} onClose={() => { setShowRepairModal(false); setEditingRepairId(null); }} title={editingRepairId ? 'Edit Repair' : 'Add Repair'}>
        {submitError && (
          <div className="mb-4 p-3 bg-red-100 border border-red-400 text-red-700 rounded">{submitError}</div>
        )}
        {!editingRepairId && pastRepairs && pastRepairs.length > 0 && (
          <div className="mb-4 p-3 rounded border border-amber-300 bg-amber-50 text-sm">
            <p className="font-semibold text-amber-900 mb-2">
              ⚠ This device was seen before — {pastRepairs.length} repair{pastRepairs.length === 1 ? '' : 's'} on record:
            </p>
            <div className="space-y-2">
              {pastRepairs.map((pr: any) => (
                <div key={pr.id} className="flex items-center justify-between bg-white rounded p-2 border border-amber-200">
                  <div>
                    <p className="font-medium">{pr.fault_description}</p>
                    <p className="text-xs text-gray-600">
                      {pr.job_number} • {formatDate(pr.intake_date)} • {pr.repair_status}
                      {pr.estimated_cost ? ` • ${formatCurrency(pr.estimated_cost)}` : ''}
                    </p>
                  </div>
                  <button
                    type="button"
                    onClick={() => handleUsePastRepair(pr)}
                    className="text-xs text-primary hover:underline whitespace-nowrap ml-2"
                  >
                    Use This
                  </button>
                </div>
              ))}
            </div>
            <p className="text-xs text-amber-700 mt-2">
              "Use This" copies it into a new repair on this job — it won't change the original.
            </p>
          </div>
        )}
        <form onSubmit={handleSubmit}>
          <div className="mb-4 p-3 bg-blue-50 border border-blue-200 rounded text-sm text-blue-800">
            <strong>ℹ Repair Identification</strong> — Enter what needs to be done and the estimated cost.
            These items will appear as <strong>line items on the Quote and Invoice</strong> for this job.
          </div>
          <TextareaField
            label="Fault Description / What To Do"
            titleCase
            name="fault_description"
            value={values.fault_description || ''}
            onChange={handleChange}
            error={errors.fault_description}
            rows={3}
            disabled={isSubmitting}
          />

          <SelectField
            label="Category"
            name="fault_category"
            value={values.fault_category || ''}
            onChange={handleChange}
            error={errors.fault_category}
            disabled={isSubmitting}
          >
            <option value="">-- Select Category --</option>
            <option value="hardware">Hardware</option>
            <option value="software">Software</option>
            <option value="power">Power</option>
            <option value="display">Display</option>
            <option value="other">Other</option>
          </SelectField>

          <SelectField
            label="Severity"
            name="fault_severity"
            value={values.fault_severity || ''}
            onChange={handleChange}
            error={errors.fault_severity}
            disabled={isSubmitting}
          >
            <option value="">-- Select Severity --</option>
            <option value="low">Low</option>
            <option value="medium">Medium</option>
            <option value="high">High</option>
            <option value="critical">Critical</option>
          </SelectField>

          <TextField
            label="Estimated Cost (ZAR)"
            name="estimated_cost"
            type="number"
            step="0.01"
            value={values.estimated_cost || ''}
            onChange={handleChange}
            error={errors.estimated_cost}
            disabled={isSubmitting}
          />

          <TextField
            label="Estimated Hours"
            name="estimated_hours"
            type="number"
            step="0.5"
            value={values.estimated_hours || ''}
            onChange={handleChange}
            disabled={isSubmitting}
          />

          <div className="flex gap-3 mt-4">
            <Button type="submit" variant="primary" className="flex-1" disabled={isSubmitting}>
              {isSubmitting ? 'Saving...' : editingRepairId ? 'Save Repair' : 'Add Repair'}
            </Button>
            <Button
              type="button"
              variant="secondary"
              className="flex-1"
              onClick={() => { setShowRepairModal(false); setEditingRepairId(null); }}
              disabled={isSubmitting}
            >
              Cancel
            </Button>
          </div>
        </form>
      </Modal>
    </Layout>
  );
}

// WhatsApp-style receipt: one gray check while unread, two blue checks once the customer has
// opened the thread (read_by_customer) -- shown only on staff's own sent messages.
function ReadTicks({ read }: { read: boolean }) {
  return (
    <svg width="16" height="11" viewBox="0 0 16 11" className={read ? 'text-primary' : 'text-gray-400'} aria-label={read ? 'Read' : 'Sent'}>
      <path d="M1 5.5L4 8.5L9.5 1.5" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
      {read && <path d="M5.5 5.5L8.5 8.5L15 1" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />}
    </svg>
  );
}
