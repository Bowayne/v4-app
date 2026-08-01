import { BrowserRouter, Routes, Route, Navigate } from 'react-router-dom';
import { LoginPage } from './pages/LoginPage';
import { JobsListPage } from './pages/JobsListPage';
import { JobIntakePage } from './pages/JobIntakePage';
import { JobDetailsPage } from './pages/JobDetailsPage';
import { CreateQuotePage } from './pages/CreateQuotePage';
import { QuotesListPage } from './pages/QuotesListPage';
import { InvoicesListPage } from './pages/InvoicesListPage';
import { SendInvoicePage } from './pages/SendInvoicePage';
import { RecordPaymentPage } from './pages/RecordPaymentPage';

function ProtectedRoute({ children }: { children: React.ReactNode }) {
  const token = localStorage.getItem('auth_token');
  if (!token) {
    return <Navigate to="/login" replace />;
  }
  return <>{children}</>;
}

function App() {
  return (
    <BrowserRouter>
      <Routes>
        <Route path="/login" element={<LoginPage />} />

        <Route
          path="/"
          element={
            <ProtectedRoute>
              <Navigate to="/jobs" replace />
            </ProtectedRoute>
          }
        />

        {/* Jobs */}
        <Route
          path="/jobs"
          element={
            <ProtectedRoute>
              <JobsListPage />
            </ProtectedRoute>
          }
        />
        <Route
          path="/jobs/new"
          element={
            <ProtectedRoute>
              <JobIntakePage />
            </ProtectedRoute>
          }
        />
        <Route
          path="/jobs/:jobId"
          element={
            <ProtectedRoute>
              <JobDetailsPage />
            </ProtectedRoute>
          }
        />

        {/* Quotes */}
        <Route
          path="/quotes"
          element={
            <ProtectedRoute>
              <QuotesListPage />
            </ProtectedRoute>
          }
        />
        <Route
          path="/quotes/new"
          element={
            <ProtectedRoute>
              <CreateQuotePage />
            </ProtectedRoute>
          }
        />

        {/* Invoices */}
        <Route
          path="/invoices"
          element={
            <ProtectedRoute>
              <InvoicesListPage />
            </ProtectedRoute>
          }
        />
        <Route
          path="/invoices/:invoiceId/send"
          element={
            <ProtectedRoute>
              <SendInvoicePage />
            </ProtectedRoute>
          }
        />
        <Route
          path="/invoices/:invoiceId/payment"
          element={
            <ProtectedRoute>
              <RecordPaymentPage />
            </ProtectedRoute>
          }
        />

        {/* Fallback */}
        <Route path="*" element={<Navigate to="/jobs" replace />} />
      </Routes>
    </BrowserRouter>
  );
}

export default App;
