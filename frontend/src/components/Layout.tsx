import { ReactNode, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useLocation } from 'react-router-dom';
import { useAuth } from '../contexts/AuthContext';
import { hasTab, hasAdminCapability } from '../lib/permissions';
import { ThemeToggle } from './ThemeToggle';
import { ZoomControl } from './ZoomControl';
import { TaskSidebar } from './TaskSidebar';

interface LayoutProps {
  children: ReactNode;
}

const NAV_ITEMS: { key: string; href: string; label: string; matchPrefix?: boolean }[] = [
  { key: 'dashboard', href: '/', label: 'Dashboard' },
  { key: 'tasks', href: '/tasks', label: 'Tasks' },
  { key: 'jobs', href: '/jobs', label: 'Jobs', matchPrefix: true },
  { key: 'checklists', href: '/checklists', label: 'Checklists', matchPrefix: true },
  { key: 'quotes', href: '/quotes', label: 'Quotes' },
  { key: 'invoices', href: '/invoices', label: 'Invoices', matchPrefix: true },
  { key: 'recurring_invoices', href: '/recurring-invoices', label: 'Recurring Invoices' },
  { key: 'delivery_notes', href: '/delivery-notes', label: 'Delivery Notes', matchPrefix: true },
  { key: 'fault_reports', href: '/fault-reports', label: 'Fault Reports', matchPrefix: true },
  { key: 'disclaimer', href: '/disclaimer', label: 'Disclaimer' },
  { key: 'price_lists', href: '/price-lists', label: 'Price Lists', matchPrefix: true },
  { key: 'documents', href: '/documents', label: 'Documents', matchPrefix: true },
  { key: 'stock', href: '/stock', label: 'Stock', matchPrefix: true },
  { key: 'payments', href: '/payments', label: 'Payments' },
  { key: 'customers', href: '/customers', label: 'Customers', matchPrefix: true },
  { key: 'recently_deleted', href: '/recently-deleted', label: 'Recently Deleted' },
];

export function Layout({ children }: LayoutProps) {
  const navigate = useNavigate();
  const location = useLocation();
  const { permissions, logout } = useAuth();
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
  const navRef = useRef<HTMLElement>(null);
  const [navHeight, setNavHeight] = useState(0);

  // Nav wraps to a second row at some viewport widths (many tabs), so its rendered height
  // isn't a fixed constant -- measure it so the sidebar starts right below it, not on top of it.
  useEffect(() => {
    if (!navRef.current) return;
    const el = navRef.current;
    const observer = new ResizeObserver(() => setNavHeight(el.getBoundingClientRect().height));
    observer.observe(el);
    setNavHeight(el.getBoundingClientRect().height);
    return () => observer.disconnect();
  }, [mobileMenuOpen]);

  const handleLogout = () => {
    logout();
    navigate('/login');
  };

  const isActive = (path: string) => location.pathname === path;
  const visibleItems = NAV_ITEMS.filter((item) => hasTab(permissions, item.key));
  // Accounting is gated by an admin capability, not a tab (deliberately -- true admin-only,
  // not "any role that happens to have the tab") so it isn't in NAV_ITEMS/hasTab above.
  const showAccounting = hasAdminCapability(permissions, 'accounting_ai');

  const goTo = (href: string) => {
    setMobileMenuOpen(false);
    navigate(href);
  };

  return (
    <div className="min-h-screen bg-gray-100">
      <nav ref={navRef} className="bg-white shadow-sm">
        <div className="max-w-7xl mx-auto px-4">
          {/* Top tier: logo + utility controls -- always a single line, regardless of how the
              nav-links tier below wraps. Keeping these in their own row (rather than sharing
              one items-center flex row with the wrapping nav links) avoids them drifting down
              to vertically center against a now-multi-line sibling once there are enough nav
              items to wrap to 2-3 rows. */}
          <div className="flex items-center justify-between gap-3 py-3">
            <Link to="/" className="text-xl lg:text-2xl font-bold text-primary flex-none">
              Burn V4
            </Link>
            <div className="flex items-center gap-1 sm:gap-3 flex-none">
              <div className="hidden lg:flex items-center gap-1">
                {showAccounting && (
                  <Link
                    to="/accounting"
                    className={`px-3 py-2 rounded text-sm font-medium transition ${
                      location.pathname.startsWith('/accounting') ? 'bg-primary text-white' : 'text-gray-500 hover:bg-gray-100'
                    }`}
                  >
                    Accounting
                  </Link>
                )}
                {hasTab(permissions, 'settings') && (
                  <Link
                    to="/settings"
                    className={`px-3 py-2 rounded text-sm font-medium transition ${
                      location.pathname.startsWith('/settings') ? 'bg-primary text-white' : 'text-gray-500 hover:bg-gray-100'
                    }`}
                  >
                    Settings
                  </Link>
                )}
                {hasTab(permissions, 'backups') && (
                  <Link
                    to="/backups"
                    className={`px-3 py-2 rounded text-sm font-medium transition ${
                      isActive('/backups') ? 'bg-primary text-white' : 'text-gray-500 hover:bg-gray-100'
                    }`}
                  >
                    Backups
                  </Link>
                )}
                <div className="flex items-center gap-2 ml-2 pl-2 border-l border-gray-200">
                  <ZoomControl />
                  <ThemeToggle />
                </div>
                <button
                  onClick={handleLogout}
                  className="px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100 rounded"
                >
                  Logout
                </button>
              </div>
              {/* Hamburger -- shown below lg, opens the same nav as a dropdown/slide-down panel */}
              <button
                type="button"
                onClick={() => setMobileMenuOpen((o) => !o)}
                aria-label="Menu"
                aria-expanded={mobileMenuOpen}
                className="lg:hidden p-2 rounded text-gray-600 hover:bg-gray-100 relative"
              >
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-6 h-6">
                  {mobileMenuOpen ? <path d="M6 6l12 12M18 6L6 18" /> : <path d="M4 6h16M4 12h16M4 18h16" />}
                </svg>
              </button>
            </div>
          </div>

          {/* Bottom tier: primary nav links -- free to wrap to as many rows as needed without
              affecting the top tier's alignment. */}
          <div className="hidden lg:flex flex-wrap gap-1 pb-2.5 border-t border-gray-100 pt-2.5">
            {visibleItems.map((item) => (
              <NavLink
                key={item.key}
                href={item.href}
                active={item.matchPrefix ? location.pathname.startsWith(item.href) : isActive(item.href)}
              >
                {item.label}
              </NavLink>
            ))}
          </div>
        </div>

        {mobileMenuOpen && (
          <div className="lg:hidden border-t border-gray-200 max-h-[70vh] overflow-y-auto">
            <div className="px-2 py-2 flex flex-col">
              {visibleItems.map((item) => (
                <button
                  key={item.key}
                  type="button"
                  onClick={() => goTo(item.href)}
                  className={`text-left px-3 py-2.5 rounded text-sm font-medium flex items-center justify-between ${
                    (item.matchPrefix ? location.pathname.startsWith(item.href) : isActive(item.href))
                      ? 'bg-primary text-white'
                      : 'text-gray-700 hover:bg-gray-100'
                  }`}
                >
                  {item.label}
                </button>
              ))}
              <div className="border-t border-gray-200 mt-2 pt-2 flex flex-col">
                {showAccounting && (
                  <button type="button" onClick={() => goTo('/accounting')} className="text-left px-3 py-2.5 rounded text-sm font-medium text-gray-700 hover:bg-gray-100">
                    Accounting
                  </button>
                )}
                {hasTab(permissions, 'settings') && (
                  <button type="button" onClick={() => goTo('/settings')} className="text-left px-3 py-2.5 rounded text-sm font-medium text-gray-700 hover:bg-gray-100">
                    Settings
                  </button>
                )}
                {hasTab(permissions, 'backups') && (
                  <button type="button" onClick={() => goTo('/backups')} className="text-left px-3 py-2.5 rounded text-sm font-medium text-gray-700 hover:bg-gray-100">
                    Backups
                  </button>
                )}
                <div className="px-3 py-2 sm:hidden flex items-center gap-2">
                  <ZoomControl />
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
      <main className="max-w-7xl mx-auto px-3 sm:px-4 py-6 sm:py-8">{children}</main>
      <TaskSidebar topOffset={navHeight} />
    </div>
  );
}

function NavLink({
  href,
  active,
  children,
}: {
  href: string;
  active: boolean;
  children: ReactNode;
}) {
  return (
    <Link
      to={href}
      className={`px-3 py-2 rounded text-sm font-medium transition ${
        active
          ? 'bg-primary text-white'
          : 'text-gray-700 hover:bg-gray-100'
      }`}
    >
      {children}
    </Link>
  );
}
