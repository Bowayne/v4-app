import { ReactNode, useState, useEffect } from 'react';
import { useNavigate, useLocation } from 'react-router-dom';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { ThemeToggle } from './ThemeToggle';

const BASE_NAV_ITEMS = [
  { href: '/portal', label: 'Jobs' },
  { href: '/portal/checklists', label: 'Checklists' },
  { href: '/portal/documents', label: 'Documents' },
  { href: '/portal/price-list', label: 'Pricing and Bookings' },
  { href: '/portal/account', label: 'Account' },
];

export function PortalLayout({ children }: { children: ReactNode }) {
  const navigate = useNavigate();
  const location = useLocation();
  const customerName = localStorage.getItem('portal_customer_name') || 'Customer Portal';
  const staffName = localStorage.getItem('portal_staff_name');
  const staffPin = localStorage.getItem('portal_staff_pin');
  const staffIsAdmin = localStorage.getItem('portal_staff_is_admin');
  const isAdmin = staffIsAdmin !== '0';
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);

  const navItems = isAdmin
    ? [
        { href: '/portal', label: 'Jobs' },
        { href: '/portal/checklists', label: 'Checklists' },
        { href: '/portal/documents', label: 'Documents' },
        { href: '/portal/quotes', label: 'Quotes' },
        { href: '/portal/invoices', label: 'Invoices' },
        { href: '/portal/price-list', label: 'Pricing and Bookings' },
        { href: '/portal/account', label: 'Account' },
      ]
    : BASE_NAV_ITEMS;

  useEffect(() => {
    if (!staffName) {
      localStorage.setItem('portal_staff_name', customerName);
      localStorage.setItem('portal_staff_is_admin', '1');
    }
  }, [staffName, customerName]);

  const { data: jobs } = useQuery<any[]>(() => apiClient.getPortalJobs(), [], { refetchInterval: 60000 });
  const unreadCount = (jobs || []).reduce((sum, j: any) => sum + (j.unread_messages || 0), 0);

  const handleLogout = () => {
    localStorage.removeItem('auth_token');
    localStorage.removeItem('portal_customer_name');
    localStorage.removeItem('portal_staff_name');
    localStorage.removeItem('portal_staff_pin');
    navigate('/portal/login');
  };

  const handleSwitchStaff = () => {
    localStorage.removeItem('portal_staff_name');
    localStorage.removeItem('portal_staff_pin');
    navigate('/portal/select-staff');
  };

  const goTo = (href: string) => {
    setMobileMenuOpen(false);
    navigate(href);
  };

  const navLinkClass = (path: string) =>
    `px-3 py-2 text-sm font-medium rounded whitespace-nowrap ${
      location.pathname === path ? 'bg-teal-100 text-teal-800' : 'text-gray-700 hover:bg-gray-100'
    }`;

  return (
    <div className="min-h-screen bg-gray-100">
      <nav className="bg-white shadow-sm">
        <div className="max-w-4xl mx-auto px-3 sm:px-4 py-3 flex items-center justify-between gap-2">
          <div className="min-w-0">
            <p className="text-lg sm:text-xl font-bold text-teal-700 truncate">Burn Computers</p>
            <div className="flex items-center gap-1.5 text-xs text-gray-500 truncate">
              <span>{customerName}</span>
              {staffName && (
                <>
                  <span>•</span>
                  <span className="font-semibold text-teal-800 bg-teal-50 px-1.5 py-0.5 rounded border border-teal-200">
                    Staff: {staffName}
                  </span>
                </>
              )}
            </div>
          </div>

          {/* Desktop/tablet nav -- hidden below md, where it's replaced by the hamburger menu */}
          <div className="hidden md:flex items-center gap-1 flex-none">
            {navItems.map((item) => (
              <button key={item.href} onClick={() => navigate(item.href)} className={navLinkClass(item.href)}>
                {item.label}
              </button>
            ))}
          </div>

          <div className="flex items-center gap-1 sm:gap-3 flex-none">
            <div className="hidden sm:block">
              <ThemeToggle />
            </div>
            {unreadCount > 0 && (
              <button
                onClick={() => navigate('/portal')}
                className="hidden md:flex items-center gap-1.5 px-3 py-1 bg-red-100 text-red-700 text-sm font-medium rounded-full hover:bg-red-200 whitespace-nowrap"
              >
                <span className="w-2 h-2 bg-red-600 rounded-full"></span>
                {unreadCount} new message{unreadCount === 1 ? '' : 's'}
              </button>
            )}
            <button
              onClick={handleSwitchStaff}
              title="Switch active staff member"
              className="hidden md:block px-3 py-1.5 text-xs font-medium text-teal-700 bg-teal-50 border border-teal-200 hover:bg-teal-100 rounded"
            >
              Switch Staff
            </button>
            <button
              onClick={handleLogout}
              className="hidden md:block px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100 rounded"
            >
              Logout
            </button>
            <button
              type="button"
              onClick={() => setMobileMenuOpen((o) => !o)}
              aria-label="Menu"
              aria-expanded={mobileMenuOpen}
              className="md:hidden p-2 rounded text-gray-600 hover:bg-gray-100 relative"
            >
              {unreadCount > 0 && (
                <span className="absolute top-0.5 right-0.5 inline-flex items-center justify-center min-w-[14px] h-[14px] px-0.5 text-[9px] font-bold bg-red-600 text-white rounded-full">
                  {unreadCount}
                </span>
              )}
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-6 h-6">
                {mobileMenuOpen ? <path d="M6 6l12 12M18 6L6 18" /> : <path d="M4 6h16M4 12h16M4 18h16" />}
              </svg>
            </button>
          </div>
        </div>

        {mobileMenuOpen && (
          <div className="md:hidden border-t border-gray-200">
            <div className="px-2 py-2 flex flex-col">
              {navItems.map((item) => (
                <button
                  key={item.href}
                  type="button"
                  onClick={() => goTo(item.href)}
                  className={`text-left px-3 py-2.5 rounded text-sm font-medium ${
                    location.pathname === item.href ? 'bg-teal-100 text-teal-800' : 'text-gray-700 hover:bg-gray-100'
                  }`}
                >
                  {item.label}
                </button>
              ))}
              <div className="border-t border-gray-200 mt-2 pt-2 flex flex-col gap-1">
                {unreadCount > 0 && (
                  <button
                    onClick={() => goTo('/portal')}
                    className="flex items-center gap-1.5 px-3 py-2.5 text-red-700 text-sm font-medium rounded hover:bg-red-50"
                  >
                    <span className="w-2 h-2 bg-red-600 rounded-full"></span>
                    {unreadCount} new message{unreadCount === 1 ? '' : 's'}
                  </button>
                )}
                <div className="px-3 py-2 sm:hidden">
                  <ThemeToggle />
                </div>
                <button type="button" onClick={handleLogout} className="text-left px-3 py-2.5 rounded text-sm font-medium text-gray-700 hover:bg-gray-100">
                  Logout
                </button>
              </div>
            </div>
          </div>
        )}
      </nav>
      <main className="max-w-4xl mx-auto px-3 sm:px-4 py-6 sm:py-8">{children}</main>
    </div>
  );
}
