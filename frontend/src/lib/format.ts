// All customer-facing text fields are Title Case, except serial numbers (and the
// checklist issue "item" field), which are kept exactly as typed/uppercase.
// Capitalizes the first letter after any non-letter boundary (start of string, space,
// newline, punctuation) rather than splitting on spaces alone, so multi-line textarea
// content (e.g. "line one\nline two") title-cases every line, not just the first.
export function toTitleCase(value: string): string {
  if (!value) return value;
  return value.toLowerCase().replace(/(^|[^a-zA-Z'])([a-zA-Z])/g, (_m, sep, letter) => sep + letter.toUpperCase());
}

// V3-imported line items came through with inconsistent key casing -- lowercase
// ('desc','qty','rate','amount') is the vast majority, but a handful of the most recent
// invoices use PascalCase ('Desc','Qty','Rate','Amount'). Mirrors the equivalent
// normalizeLineItem() in backend-php/utils/DocumentRenderer.php -- without this, editing one
// of the PascalCase invoices/quotes silently read every field as empty/zero, showing a wrong
// (often R0) total on the edit page while the list page (which just displays the stored
// total_amount as-is) kept showing the correct one.
export function normalizeLineItem(item: any): { description: string; qty: number; rate: number; amount: number; option_number?: number } {
  const qty = item.qty ?? item.quantity ?? item.Qty ?? 1;
  const rate = item.rate ?? item.Rate ?? 0;
  return {
    description: item.description ?? item.desc ?? item.Desc ?? '',
    qty,
    rate,
    amount: item.amount ?? item.Amount ?? qty * rate,
    option_number: item.option_number ?? 1,
  };
}

export function formatCurrency(amount: number | string | null | undefined): string {
  const n = typeof amount === 'string' ? parseFloat(amount) : amount;
  if (n === null || n === undefined || isNaN(n)) return 'R 0.00';
  return `R ${n.toFixed(2)}`;
}

// Checklist issue prices come from BurnMacSpec/BurnSpec scans as strings like "R150" or a
// range like "R1000-R1500" — formatCurrency's parseFloat can't read those (they don't start
// with a digit) and silently falls back to "R 0.00". Format cleanly-numeric prices as currency;
// pass anything else (ranges, etc.) through as-is instead of collapsing it to zero.
export function formatIssuePrice(price: string | number | null | undefined): string {
  if (price === null || price === undefined || price === '') return '-';
  const stripped = String(price).trim().replace(/^R\s*/i, '');
  return /^\d+(\.\d+)?$/.test(stripped) ? formatCurrency(stripped) : String(price).trim();
}

// Matches the server-side convention in DocumentRenderer::buildPdfFilename() -- keep the two
// in sync. Each part becomes underscore-joined alphanumerics; the stock code segment is
// omitted entirely when there isn't one (general quotes/invoices, multi-job delivery notes).
function sanitizeFilenamePart(value: string | undefined | null): string {
  return (value || '').replace(/[^A-Za-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
}

export function formatPdfFilename(
  customerName: string | undefined | null,
  docNumber: string | undefined | null,
  stockCode?: string | undefined | null
): string {
  const parts = [sanitizeFilenamePart(customerName) || 'Customer'];
  const code = sanitizeFilenamePart(stockCode);
  if (code) parts.push(code);
  parts.push(sanitizeFilenamePart(docNumber) || 'Document');
  return `${parts.join('_')}.pdf`;
}

// Calendar-day difference (not elapsed hours) so "Day 0" means "today" regardless of what
// time the status changed, ticking to "Day 1" at midnight rather than exactly 24h later --
// matches the intent of a repair job showing "Day 0" the moment it's approved.
export function daysSince(value: string | null | undefined): number | null {
  if (!value) return null;
  const start = new Date(value);
  if (isNaN(start.getTime())) return null;
  const startDay = new Date(start.getFullYear(), start.getMonth(), start.getDate());
  const today = new Date();
  const todayDay = new Date(today.getFullYear(), today.getMonth(), today.getDate());
  return Math.round((todayDay.getTime() - startDay.getTime()) / 86400000);
}

export function formatDateTime(value: string | null | undefined): string {
  if (!value) return '-';
  const d = new Date(value);
  if (isNaN(d.getTime())) return '-';
  return `${d.toLocaleDateString()} ${d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}`;
}

export function formatDate(value: string | null | undefined): string {
  if (!value) return '-';
  const d = new Date(value);
  if (isNaN(d.getTime())) return '-';
  return d.toLocaleDateString();
}

// Compact "how long ago" -- used for the "time in current status" badge on Tasks/TaskSidebar
// (tasks.status_changed_at). Rounds down to the largest unit; returns '' for missing/invalid
// input so callers can hide the badge entirely (e.g. legacy rows with no timestamp).
export function formatElapsed(value: string | null | undefined): string {
  if (!value) return '';
  const d = new Date(value);
  if (isNaN(d.getTime())) return '';
  const mins = Math.floor((Date.now() - d.getTime()) / 60000);
  if (mins < 1) return 'just now';
  if (mins < 60) return `${mins}m`;
  const hours = Math.floor(mins / 60);
  if (hours < 24) return `${hours}h`;
  const days = Math.floor(hours / 24);
  if (days < 7) return `${days}d`;
  const weeks = Math.floor(days / 7);
  if (weeks < 5) return `${weeks}w`;
  return `${Math.floor(days / 30)}mo`;
}

// Threshold for the "stuck" alarm on the status-age badge (Tasks page / TaskSidebar) -- a
// task sitting in the same status this long or longer is flagged red instead of the normal
// gray, since it's likely fallen through the cracks rather than genuinely being untouched.
export const STALE_STATUS_DAYS = 5;

export function isStaleStatus(value: string | null | undefined): boolean {
  if (!value) return false;
  const d = new Date(value);
  if (isNaN(d.getTime())) return false;
  return Math.floor((Date.now() - d.getTime()) / 86400000) >= STALE_STATUS_DAYS;
}

// Shared between PortalDashboardPage and PortalJobDetailPage so the customer-facing status
// wording only needs to change in one place.
export const JOB_STATUS_LABELS: Record<string, string> = {
  pending_collection: 'Pending Free Collection',
  intake: 'Received',
  pending_approval: 'Pending Approval',
  approved_admin: 'Approved (Admin)',
  diagnosis: 'Being Diagnosed',
  'in-progress': 'Repair In Progress',
  re_quote_pending: 'Pending Re-Approval',
  waiting_for_parts: 'Waiting for Parts',
  preparing_checklist: 'Preparing Full Checklist',
  ready_for_collection: 'Ready for Collection/Delivery',
  unclaimed: 'Unclaimed',
  returned: 'Returned',
  completed: 'Completed',
  invoiced: 'Invoiced',
  paid: 'Paid',
  void: 'Cancelled',
  cancelled_please_return: 'Cancelled — Please Return',
  cancelled_shop: 'Cancelled — Shop',
};

// Jobs in these statuses are done, from the customer's point of view -- shown in "History"
// on the portal dashboard rather than "Current". Unclaimed and both cancelled statuses are
// deliberately excluded even though the repair work itself is done -- the customer still needs
// to come collect (or has been told to), so it stays in "Current" as an action item, not history.
export const JOB_STATUS_ARCHIVED = ['returned', 'completed', 'paid', 'void'];

// Every status a job can be manually set to via the status dropdown (jobs list + job detail).
// 'intake' ("Received") is deliberately excluded -- Being Diagnosed is the first step once a
// job is booked in (JobsController::create() already defaults new jobs straight to 'diagnosis'),
// so intake was a dead step nothing needed. It stays in JOB_STATUS_LABELS/COLORS above so any
// old job_status_history entry still referencing it renders "Received" instead of raw 'intake'.
export const JOB_STATUS_OPTIONS = [
  'pending_collection', 'pending_approval', 'approved_admin', 'diagnosis', 'in-progress', 're_quote_pending',
  'waiting_for_parts', 'preparing_checklist', 'ready_for_collection', 'unclaimed', 'returned', 'completed', 'invoiced', 'paid', 'void',
  'cancelled_please_return', 'cancelled_shop',
];

export function jobStatusLabel(status: string): string {
  return JOB_STATUS_LABELS[status] || status.replace(/_/g, ' ');
}

// job.result -- the repair attempt's outcome, entirely independent of job.status (the
// workflow/progress stage). Shown as "Repair Result" in the UI to keep it visually distinct
// from Status.
export const JOB_RESULT_LABELS: Record<string, string> = {
  fix: 'Fixed',
  'no-fix': 'No-Fix',
  partial: 'Partial Fix',
  netr: 'Not Economically Repairable',
};

export function jobResultLabel(result: string): string {
  return JOB_RESULT_LABELS[result] || result;
}

// Text color for a Repair Result value -- shared so Jobs/Job Details/Invoices all color-code
// the same result the same way.
export function jobResultTextColor(result: string | null | undefined): string {
  switch (result) {
    case 'fix': return 'text-green-700';
    case 'no-fix': return 'text-red-700';
    case 'partial': return 'text-amber-700';
    case 'netr': return 'text-purple-700';
    default: return 'text-gray-500';
  }
}

// Badge (background + text) color for a Repair Result value -- used by list rows that show
// the result as a pill rather than a plain colored label.
export function jobResultBadgeClass(result: string | null | undefined): string {
  switch (result) {
    case 'fix': return 'bg-green-100 text-green-800';
    case 'no-fix': return 'bg-red-100 text-red-800';
    case 'partial': return 'bg-amber-100 text-amber-800';
    case 'netr': return 'bg-purple-100 text-purple-800';
    default: return 'bg-gray-100 text-gray-600';
  }
}

// Word-level, bidirectional-prefix match against a status label -- mirrors
// backend-php/utils/StatusLabels.php so a jobs-list search for "repair" finds "Repair In
// Progress" and "ready for deliver" finds "Ready for Collection/Delivery", not just literal
// job/customer/device fields. Short inputs (<3 chars) never match, same as the backend, so a
// stray letter or two doesn't pull in unrelated statuses.
export function statusLabelMatches(label: string, search: string): boolean {
  const trimmed = search.trim();
  if (trimmed.length < 3) return false;
  const searchWords = trimmed.toLowerCase().split(/\s+/).filter(Boolean);
  const labelWords = label.toLowerCase().replace(/[()/-]/g, ' ').split(/\s+/).filter(Boolean);
  return searchWords.every((sw) => labelWords.some((lw) => lw.startsWith(sw) || sw.startsWith(lw)));
}

// Shared color set for every job status -- single source of truth so a task's job-status badge
// (below) and the Jobs list's own status pills never drift out of sync.
export const JOB_STATUS_COLORS: Record<string, string> = {
  pending_collection: 'bg-indigo-100 text-indigo-800',
  intake: 'bg-yellow-100 text-yellow-800',
  pending_approval: 'bg-amber-100 text-amber-800',
  approved_admin: 'bg-emerald-100 text-emerald-800',
  diagnosis: 'bg-blue-100 text-blue-800',
  'in-progress': 'bg-orange-100 text-orange-800',
  re_quote_pending: 'bg-red-100 text-red-800',
  waiting_for_parts: 'bg-yellow-200 text-yellow-900',
  preparing_checklist: 'bg-pink-100 text-pink-800',
  ready_for_collection: 'bg-teal-100 text-teal-800',
  unclaimed: 'bg-amber-100 text-amber-800',
  returned: 'bg-cyan-100 text-cyan-800',
  completed: 'bg-green-100 text-green-800',
  invoiced: 'bg-purple-100 text-purple-800',
  paid: 'bg-green-100 text-green-800',
  void: 'bg-red-100 text-red-800',
  cancelled_please_return: 'bg-red-100 text-red-800',
  cancelled_shop: 'bg-gray-300 text-gray-800',
};

export function jobStatusBadgeClass(status: string): string {
  return JOB_STATUS_COLORS[status] || 'bg-gray-100 text-gray-800';
}

// Shared between TaskSidebar and TasksListPage -- badges a job-linked worklist item with its
// job's current status. Covers every status (not just the handful TaskAutomation creates tasks
// for), so a task whose job has since moved to some other status while the task stayed open
// (e.g. diagnosis -> waiting_for_parts) still shows something instead of no badge at all.
export function taskJobStatusBadge(status: string): { label: string; className: string } {
  return { label: jobStatusLabel(status), className: jobStatusBadgeClass(status) };
}

// "Sent" only ever meant "we emailed it" -- what actually matters to staff and customers is
// whether it's been paid, so it displays as "Unpaid" everywhere instead. Underlying DB value
// stays 'sent' (no migration) -- this is a display-only relabel.
export const INVOICE_STATUS_LABELS: Record<string, string> = {
  draft: 'Draft',
  sent: 'Unpaid',
  partial: 'Partial',
  paid: 'Paid',
  void: 'Void',
  waiting_for_parts: 'Waiting for Parts',
};

export const QUOTE_STATUS_LABELS: Record<string, string> = {
  draft: 'Draft',
  pending_approval: 'Pending Approval',
  sent: 'Sent',
  approved: 'Approved',
  declined: 'Declined',
  converted: 'Converted',
  waiting_for_parts: 'Waiting for Parts',
};

export function quoteStatusLabel(status: string): string {
  return QUOTE_STATUS_LABELS[status] || status.replace(/_/g, ' ');
}

export function invoiceStatusLabel(status: string): string {
  return INVOICE_STATUS_LABELS[status] || status.replace(/_/g, ' ');
}
