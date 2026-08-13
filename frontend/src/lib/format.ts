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

export function formatPdfFilename(customerName: string | undefined | null, docNumber: string | undefined | null): string {
  const name = (customerName || 'Customer').replace(/[/\\?%*:|"<>]/g, '').trim() || 'Customer';
  const num = (docNumber || 'Document').replace(/[/\\?%*:|"<>]/g, '').trim() || 'Document';
  return `${name} ${num}.pdf`;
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

export function formatDate(value: string | null | undefined): string {
  if (!value) return '-';
  const d = new Date(value);
  if (isNaN(d.getTime())) return '-';
  return d.toLocaleDateString();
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
  re_quote_pending: 'Please Re-Approve Item Re-Quoted',
  waiting_for_parts: 'Waiting for Parts',
  preparing_checklist: 'Preparing Full Checklist',
  ready_for_collection: 'Ready for Collection/Delivery',
  returned: 'Returned',
  completed: 'Completed',
  invoiced: 'Invoiced',
  paid: 'Paid',
  void: 'Cancelled',
};

// Jobs in these statuses are done, from the customer's point of view -- shown in "History"
// on the portal dashboard rather than "Current".
export const JOB_STATUS_ARCHIVED = ['returned', 'completed', 'paid', 'void'];

// Every status a job can be manually set to via the status dropdown (jobs list + job detail).
export const JOB_STATUS_OPTIONS = [
  'pending_collection', 'intake', 'pending_approval', 'approved_admin', 'diagnosis', 'in-progress', 're_quote_pending',
  'waiting_for_parts', 'preparing_checklist', 'ready_for_collection', 'returned', 'completed', 'invoiced', 'paid', 'void',
];

export function jobStatusLabel(status: string): string {
  return JOB_STATUS_LABELS[status] || status.replace(/_/g, ' ');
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

// Shared between TaskSidebar and TasksListPage -- badges a job-linked worklist item with why
// it's there, for the statuses TaskAutomation actually puts jobs on the worklist for.
export const TASK_JOB_STATUS_BADGES: Record<string, { label: string; className: string }> = {
  diagnosis: { label: 'Being Diagnosed', className: 'bg-blue-100 text-blue-800' },
  approved_admin: { label: 'Approved', className: 'bg-emerald-100 text-emerald-800' },
  'in-progress': { label: 'Being Repaired', className: 'bg-orange-100 text-orange-800' },
  re_quote_pending: { label: 'Re-Approval Needed', className: 'bg-red-100 text-red-800' },
};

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
