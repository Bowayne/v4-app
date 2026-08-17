import { useEffect } from 'react';
import { BrowserRouter, Routes, Route, Navigate } from 'react-router-dom';
import { LoginPage } from './pages/LoginPage';
import { DashboardPage } from './pages/DashboardPage';
import { TasksListPage } from './pages/TasksListPage';
import { JobsListPage } from './pages/JobsListPage';
import { JobIntakePage } from './pages/JobIntakePage';
import { JobDetailsPage } from './pages/JobDetailsPage';
import { CreateQuotePage } from './pages/CreateQuotePage';
import { QuotesListPage } from './pages/QuotesListPage';
import { InvoicesListPage } from './pages/InvoicesListPage';
import { CreateInvoicePage } from './pages/CreateInvoicePage';
import { SendInvoicePage } from './pages/SendInvoicePage';
import { RecordPaymentPage } from './pages/RecordPaymentPage';
import { CustomersListPage } from './pages/CustomersListPage';
import { CustomerDetailPage } from './pages/CustomerDetailPage';
import { CustomerStatementPage } from './pages/CustomerStatementPage';
import { PaymentsListPage } from './pages/PaymentsListPage';
import { DeliveryNotesListPage } from './pages/DeliveryNotesListPage';
import { CreateDeliveryNotePage } from './pages/CreateDeliveryNotePage';
import { EditDeliveryNotePage } from './pages/EditDeliveryNotePage';
import { FaultReportsListPage } from './pages/FaultReportsListPage';
import { DisclaimerPage } from './pages/DisclaimerPage';
import { RecurringInvoicesListPage } from './pages/RecurringInvoicesListPage';
import { CreateFaultReportPage } from './pages/CreateFaultReportPage';
import { EditFaultReportPage } from './pages/EditFaultReportPage';
import { ChecklistsListPage } from './pages/ChecklistsListPage';
import { ChecklistDetailPage } from './pages/ChecklistDetailPage';
import { CreateChecklistPage } from './pages/CreateChecklistPage';
import { PriceListsPage } from './pages/PriceListsPage';
import { DocumentsPage } from './pages/DocumentsPage';
import { StockPage } from './pages/StockPage';
import { BackupInfoPage } from './pages/BackupInfoPage';
import { PortalLoginPage } from './pages/PortalLoginPage';
import { PortalSelectStaffPage } from './pages/PortalSelectStaffPage';
import { PortalDashboardPage } from './pages/PortalDashboardPage';
import { PortalQuotesPage } from './pages/PortalQuotesPage';
import { PortalJobDetailPage } from './pages/PortalJobDetailPage';
import { PortalChecklistsPage } from './pages/PortalChecklistsPage';
import { PortalDocumentsPage } from './pages/PortalDocumentsPage';
import { PortalChecklistDetailPage } from './pages/PortalChecklistDetailPage';
import { PortalInvoicesPage } from './pages/PortalInvoicesPage';
import { PortalPriceListPage } from './pages/PortalPriceListPage';
import { PortalAccountPage } from './pages/PortalAccountPage';
import { EditQuotePage } from './pages/EditQuotePage';
import { EditInvoicePage } from './pages/EditInvoicePage';
import { SettingsPage } from './pages/settings/SettingsPage';
import { StaffListPage } from './pages/settings/StaffListPage';
import { PermissionMatrixPage } from './pages/settings/PermissionMatrixPage';
import { RecentlyDeletedPage } from './pages/RecentlyDeletedPage';
import { AccountingPage } from './pages/accounting/AccountingPage';
import { AccountingTransactionsPage } from './pages/accounting/AccountingTransactionsPage';
import { AccountingRulesPage } from './pages/accounting/AccountingRulesPage';
import { AccountingSummaryPage } from './pages/accounting/AccountingSummaryPage';
import { AuthProvider, useAuth } from './contexts/AuthContext';
import { ThemeProvider } from './contexts/ThemeContext';
import { hasTab, hasAdminCapability } from './lib/permissions';
import { Layout } from './components/Layout';

// Gates on tab visibility once permissions have loaded. Renders a lightweight loading
// state while /auth/me is in flight rather than redirecting prematurely (tabs start
// empty/deny-all until resolved). Denied access redirects to "/" -- which must NEVER
// itself be tab-gated (see HomeRoute below), or a user without dashboard access would
// bounce "/" -> denied -> "/" forever (exactly what broke login for a technician role).
function TabGate({ children, tab }: { children: React.ReactNode; tab?: string }) {
  const { permissions, isLoading } = useAuth();
  if (!tab) return <>{children}</>;
  if (isLoading) {
    return <div className="min-h-screen flex items-center justify-center text-gray-500">Loading...</div>;
  }
  if (!hasTab(permissions, tab)) return <Navigate to="/" replace />;
  return <>{children}</>;
}

// Same shape as TabGate but checks an admin capability instead of tab visibility -- used
// for sections that must be genuinely admin-only (not just "a role that was granted a
// tab"), e.g. Accounting. See backend requireAdminCapability() vs requireTabAccess().
function AdminGate({ children, capability }: { children: React.ReactNode; capability?: string }) {
  const { permissions, isLoading } = useAuth();
  if (!capability) return <>{children}</>;
  if (isLoading) {
    return <div className="min-h-screen flex items-center justify-center text-gray-500">Loading...</div>;
  }
  if (!hasAdminCapability(permissions, capability)) return <Navigate to="/" replace />;
  return <>{children}</>;
}

// All tabs available as a landing page choice, with the path they map to.
// Kept in sync with FALLBACK_TAB_ORDER so the same list serves both purposes.
const FALLBACK_TAB_ORDER: { tab: string; path: string; label: string }[] = [
  { tab: 'dashboard',      path: '/',                label: 'Dashboard' },
  { tab: 'tasks',          path: '/tasks',           label: 'Tasks' },
  { tab: 'jobs',           path: '/jobs',            label: 'Jobs' },
  { tab: 'checklists',     path: '/checklists',      label: 'Checklists' },
  { tab: 'quotes',         path: '/quotes',          label: 'Quotes' },
  { tab: 'invoices',       path: '/invoices',        label: 'Invoices' },
  { tab: 'recurring_invoices', path: '/recurring-invoices', label: 'Recurring Invoices' },
  { tab: 'customers',      path: '/customers',       label: 'Customers' },
  { tab: 'delivery_notes', path: '/delivery-notes',  label: 'Delivery Notes' },
  { tab: 'fault_reports',  path: '/fault-reports',   label: 'Fault Reports' },
  { tab: 'disclaimer',     path: '/disclaimer',      label: 'Disclaimer' },
  { tab: 'price_lists',    path: '/price-lists',     label: 'Price Lists' },
  { tab: 'documents',      path: '/documents',       label: 'Documents' },
  { tab: 'stock',          path: '/stock',           label: 'Stock' },
  { tab: 'payments',       path: '/payments',        label: 'Payments' },
  { tab: 'settings',       path: '/settings',        label: 'Settings' },
];

export const LANDING_PREF_KEY = 'v4-landing-pref';
export { FALLBACK_TAB_ORDER };

// "/" is intentionally NEVER tab-gated (see TabGate's comment) -- it decides its own
// content instead: saved landing preference first, then Dashboard if allowed, otherwise
// redirect to the first tab the user does have, otherwise a plain "no access" message.
function HomeRoute() {
  const { permissions, isLoading } = useAuth();
  if (isLoading) {
    return <div className="min-h-screen flex items-center justify-center text-gray-500">Loading...</div>;
  }

  // Honour the per-device landing page preference saved in Settings.
  const savedPath = localStorage.getItem(LANDING_PREF_KEY);
  if (savedPath && savedPath !== '/') {
    const match = FALLBACK_TAB_ORDER.find((f) => f.path === savedPath);
    if (match && (match.tab === 'dashboard' || hasTab(permissions, match.tab))) {
      return <Navigate to={savedPath} replace />;
    }
  }

  if (hasTab(permissions, 'dashboard')) return <DashboardPage />;
  const fallback = FALLBACK_TAB_ORDER.filter((f) => f.tab !== 'dashboard').find((f) => hasTab(permissions, f.tab));
  if (fallback) return <Navigate to={fallback.path} replace />;
  return (
    <Layout>
      <div className="text-center py-24 text-gray-500">
        You don't have access to any sections yet. Contact an administrator.
      </div>
    </Layout>
  );
}

function ProtectedRoute({ children, tab, adminCapability }: { children: React.ReactNode; tab?: string; adminCapability?: string }) {
  const token = localStorage.getItem('auth_token');
  if (!token) {
    return <Navigate to="/login" replace />;
  }
  return (
    <TabGate tab={tab}>
      <AdminGate capability={adminCapability}>{children}</AdminGate>
    </TabGate>
  );
}

function AppRoutes() {
  return (
    <Routes>
      <Route path="/login" element={<LoginPage />} />

      <Route
        path="/"
        element={
          <ProtectedRoute>
            <HomeRoute />
          </ProtectedRoute>
        }
      />

      {/* Tasks */}
      <Route path="/tasks" element={<ProtectedRoute tab="tasks"><TasksListPage /></ProtectedRoute>} />

      {/* Jobs */}
      <Route path="/jobs" element={<ProtectedRoute tab="jobs"><JobsListPage /></ProtectedRoute>} />
      <Route path="/jobs/new" element={<ProtectedRoute tab="jobs"><JobIntakePage /></ProtectedRoute>} />
      <Route path="/jobs/:jobId" element={<ProtectedRoute tab="jobs"><JobDetailsPage /></ProtectedRoute>} />

      {/* Quotes */}
      <Route path="/quotes" element={<ProtectedRoute tab="quotes"><QuotesListPage /></ProtectedRoute>} />
      <Route path="/quotes/new" element={<ProtectedRoute tab="quotes"><CreateQuotePage /></ProtectedRoute>} />
      <Route path="/quotes/:quoteId/edit" element={<ProtectedRoute tab="quotes"><EditQuotePage /></ProtectedRoute>} />

      {/* Invoices */}
      <Route path="/invoices" element={<ProtectedRoute tab="invoices"><InvoicesListPage /></ProtectedRoute>} />
      <Route path="/invoices/new" element={<ProtectedRoute tab="invoices"><CreateInvoicePage /></ProtectedRoute>} />
      <Route path="/invoices/:invoiceId/edit" element={<ProtectedRoute tab="invoices"><EditInvoicePage /></ProtectedRoute>} />
      <Route path="/invoices/:invoiceId/send" element={<ProtectedRoute tab="invoices"><SendInvoicePage /></ProtectedRoute>} />
      <Route path="/invoices/:invoiceId/payment" element={<ProtectedRoute tab="invoices"><RecordPaymentPage /></ProtectedRoute>} />

      {/* Customers */}
      <Route path="/customers" element={<ProtectedRoute tab="customers"><CustomersListPage /></ProtectedRoute>} />
      <Route path="/customers/:customerId" element={<ProtectedRoute tab="customers"><CustomerDetailPage /></ProtectedRoute>} />
      <Route path="/customers/:customerId/statement" element={<ProtectedRoute tab="customers"><CustomerStatementPage /></ProtectedRoute>} />

      {/* Payments */}
      <Route path="/payments" element={<ProtectedRoute tab="payments"><PaymentsListPage /></ProtectedRoute>} />

      {/* Delivery Notes */}
      <Route path="/delivery-notes" element={<ProtectedRoute tab="delivery_notes"><DeliveryNotesListPage /></ProtectedRoute>} />
      <Route path="/delivery-notes/new" element={<ProtectedRoute tab="delivery_notes"><CreateDeliveryNotePage /></ProtectedRoute>} />
      <Route path="/delivery-notes/:noteId/edit" element={<ProtectedRoute tab="delivery_notes"><EditDeliveryNotePage /></ProtectedRoute>} />

      {/* Fault Reports */}
      <Route path="/fault-reports" element={<ProtectedRoute tab="fault_reports"><FaultReportsListPage /></ProtectedRoute>} />
      <Route path="/fault-reports/new" element={<ProtectedRoute tab="fault_reports"><CreateFaultReportPage /></ProtectedRoute>} />
      <Route path="/fault-reports/:reportId/edit" element={<ProtectedRoute tab="fault_reports"><EditFaultReportPage /></ProtectedRoute>} />
      <Route path="/disclaimer" element={<ProtectedRoute tab="disclaimer"><DisclaimerPage /></ProtectedRoute>} />
      <Route path="/recurring-invoices" element={<ProtectedRoute tab="recurring_invoices"><RecurringInvoicesListPage /></ProtectedRoute>} />

      {/* Checklists */}
      <Route path="/checklists" element={<ProtectedRoute tab="checklists"><ChecklistsListPage /></ProtectedRoute>} />
      <Route path="/checklists/new" element={<ProtectedRoute tab="checklists"><CreateChecklistPage /></ProtectedRoute>} />
      <Route path="/checklists/:checklistId" element={<ProtectedRoute tab="checklists"><ChecklistDetailPage /></ProtectedRoute>} />
      <Route path="/price-lists" element={<ProtectedRoute tab="price_lists"><PriceListsPage /></ProtectedRoute>} />
      <Route path="/documents" element={<ProtectedRoute tab="documents"><DocumentsPage /></ProtectedRoute>} />
      <Route path="/stock" element={<ProtectedRoute tab="stock"><StockPage /></ProtectedRoute>} />
      <Route path="/backups" element={<ProtectedRoute tab="backups"><BackupInfoPage /></ProtectedRoute>} />

      {/* Settings */}
      <Route path="/settings" element={<ProtectedRoute tab="settings"><SettingsPage /></ProtectedRoute>} />
      <Route path="/settings/staff" element={<ProtectedRoute tab="settings"><StaffListPage /></ProtectedRoute>} />
      <Route path="/settings/permissions" element={<ProtectedRoute tab="settings"><PermissionMatrixPage /></ProtectedRoute>} />
      <Route path="/recently-deleted" element={<ProtectedRoute tab="recently_deleted"><RecentlyDeletedPage /></ProtectedRoute>} />

      {/* Accounting AI (admin only, not a regular tab) */}
      <Route path="/accounting" element={<ProtectedRoute adminCapability="accounting_ai"><AccountingPage /></ProtectedRoute>} />
      <Route path="/accounting/transactions" element={<ProtectedRoute adminCapability="accounting_ai"><AccountingTransactionsPage /></ProtectedRoute>} />
      <Route path="/accounting/rules" element={<ProtectedRoute adminCapability="accounting_ai"><AccountingRulesPage /></ProtectedRoute>} />
      <Route path="/accounting/summary" element={<ProtectedRoute adminCapability="accounting_ai"><AccountingSummaryPage /></ProtectedRoute>} />

      {/* Client Portal */}
      <Route path="/portal/login" element={<PortalLoginPage />} />
      <Route path="/portal/select-staff" element={<PortalSelectStaffPage />} />
      <Route path="/portal" element={<ProtectedRoute><PortalDashboardPage /></ProtectedRoute>} />
      <Route path="/portal/jobs/:jobId" element={<ProtectedRoute><PortalJobDetailPage /></ProtectedRoute>} />
      <Route path="/portal/checklists" element={<ProtectedRoute><PortalChecklistsPage /></ProtectedRoute>} />
      <Route path="/portal/documents" element={<ProtectedRoute><PortalDocumentsPage /></ProtectedRoute>} />
      <Route path="/portal/checklists/:checklistId" element={<ProtectedRoute><PortalChecklistDetailPage /></ProtectedRoute>} />
      <Route path="/portal/quotes" element={<ProtectedRoute><PortalQuotesPage /></ProtectedRoute>} />
      <Route path="/portal/invoices" element={<ProtectedRoute><PortalInvoicesPage /></ProtectedRoute>} />
      <Route path="/portal/price-list" element={<ProtectedRoute><PortalPriceListPage /></ProtectedRoute>} />
      <Route path="/portal/account" element={<ProtectedRoute><PortalAccountPage /></ProtectedRoute>} />

      {/* Fallback */}
      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  );
}

// Universal click feedback (user's call 2026-08-10: every button, staff + client portal,
// should visibly confirm a click even if the action itself is silent for a moment, e.g. a
// background PDF fetch). Capture phase so it still fires on buttons whose own handler calls
// stopPropagation() (several list-page icon buttons do).
function useUniversalClickFeedback() {
  useEffect(() => {
    const handleClick = (e: MouseEvent) => {
      const target = (e.target as HTMLElement)?.closest?.(
        'button, a[role="button"], input[type="submit"], input[type="button"]'
      ) as HTMLElement | null;
      if (!target || target.hasAttribute('disabled')) return;
      target.classList.remove('click-feedback');
      void target.offsetWidth; // force reflow so a rapid re-click restarts the animation
      target.classList.add('click-feedback');
      window.setTimeout(() => target.classList.remove('click-feedback'), 3000);
    };
    document.addEventListener('click', handleClick, true);
    return () => document.removeEventListener('click', handleClick, true);
  }, []);
}

function App() {
  useUniversalClickFeedback();
  return (
    <BrowserRouter basename="/v4">
      <ThemeProvider>
        <AuthProvider>
          <AppRoutes />
        </AuthProvider>
      </ThemeProvider>
    </BrowserRouter>
  );
}

export default App;
