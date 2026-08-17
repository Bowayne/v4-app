import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Layout } from '../../components/Layout';
import { FALLBACK_TAB_ORDER, LANDING_PREF_KEY } from '../../App';
import { useAuth } from '../../contexts/AuthContext';
import { hasAdminCapability } from '../../lib/permissions';
import { useQuery } from '../../hooks/useQuery';
import { apiClient } from '../../lib/api';
import { formatDate } from '../../lib/format';

// Extensible-by-design shell: a new settings section is a new entry in this array, not
// a new top-level route pattern -- keeps future settings additions to a data change here.
const SETTINGS_SECTIONS = [
  { href: '/settings/staff', title: 'Staff Accounts', description: 'Add, edit, and deactivate internal staff logins.' },
  { href: '/settings/permissions', title: 'Staff & Permissions', description: 'Fine-tune what each role (and individual staff member) can see and do.' },
];

function UnpaidReminderCard() {
  const { data: settings, isLoading, refetch } = useQuery<any>(() => apiClient.getSettings());
  const [day, setDay] = useState('');
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);
  const [error, setError] = useState('');

  const currentDay = settings?.unpaid_reminder_day_of_month;
  const displayValue = day !== '' ? day : (currentDay ?? '');

  const handleSave = async () => {
    setError(''); setSaving(true);
    const value = parseInt(day || String(currentDay || ''), 10);
    if (!value || value < 1 || value > 31) { setError('Day of month must be between 1 and 31'); setSaving(false); return; }
    try {
      await apiClient.updateSetting('unpaid_reminder_day_of_month', value);
      setSaved(true);
      setDay('');
      refetch();
      setTimeout(() => setSaved(false), 2000);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="bg-white p-5 rounded-lg shadow">
      <div className="flex items-start justify-between mb-3">
        <div>
          <h2 className="text-lg font-semibold text-primary">Unpaid Invoice Reminders</h2>
          <p className="text-sm text-gray-500 mt-0.5">
            Every month, on this day, every customer with an outstanding invoice balance gets one consolidated reminder email automatically.
          </p>
        </div>
        {saved && (
          <span className="text-xs font-semibold text-green-700 bg-green-100 border border-green-300 px-2 py-1 rounded ml-4 whitespace-nowrap">
            ✓ Saved
          </span>
        )}
      </div>
      {isLoading ? (
        <p className="text-sm text-gray-500">Loading...</p>
      ) : (
        <div className="flex items-center gap-2">
          <span className="text-sm text-gray-600">Day of month:</span>
          <input
            type="number"
            min={1}
            max={31}
            value={displayValue}
            onChange={(e) => setDay(e.target.value)}
            disabled={saving}
            className="w-20 px-3 py-1.5 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
          <button
            type="button"
            onClick={handleSave}
            disabled={saving}
            className="px-3 py-1.5 bg-primary text-white text-sm font-medium rounded-md hover:bg-blue-700"
          >
            {saving ? 'Saving...' : 'Save'}
          </button>
        </div>
      )}
      {error && <p className="text-sm text-red-700 mt-2">{error}</p>}
    </div>
  );
}

function ReapprovalPermissionCard() {
  const { data: settings, isLoading, refetch } = useQuery<any>(() => apiClient.getSettings());
  const [saving, setSaving] = useState(false);
  const enabled = settings?.technicians_can_request_reapproval === '1';

  const handleToggle = async () => {
    setSaving(true);
    try {
      await apiClient.updateSetting('technicians_can_request_reapproval', !enabled);
      refetch();
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="bg-white p-5 rounded-lg shadow">
      <h2 className="text-lg font-semibold text-primary">"Please Re-Approve" Status</h2>
      <p className="text-sm text-gray-500 mt-0.5 mb-3">
        Administrators can always mark a job "PLEASE RE-APPROVE ITEM RE-QUOTED" (reopens the client's already-approved quote so a newly-found fault can be added, then re-sent for approval). Control whether technicians can use it too.
      </p>
      {isLoading ? (
        <p className="text-sm text-gray-500">Loading...</p>
      ) : (
        <label className="flex items-center gap-2 text-sm cursor-pointer">
          <input type="checkbox" checked={enabled} onChange={handleToggle} disabled={saving} />
          Allow technicians to request a client re-approval
        </label>
      )}
    </div>
  );
}

function UnclaimedStorageFeeCard() {
  const { data: settings, isLoading, refetch } = useQuery<any>(() => apiClient.getSettings());
  const [days, setDays] = useState('');
  const [rate, setRate] = useState('');
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);
  const [error, setError] = useState('');

  const enabled = settings?.unclaimed_auto_billing_enabled === '1';
  const currentDays = settings?.unclaimed_days_threshold ?? '90';
  const currentRate = settings?.unclaimed_storage_fee_daily ?? '15';
  const displayDays = days !== '' ? days : currentDays;
  const displayRate = rate !== '' ? rate : currentRate;

  const handleToggle = async () => {
    setSaving(true);
    try {
      await apiClient.updateSetting('unclaimed_auto_billing_enabled', !enabled);
      refetch();
    } finally {
      setSaving(false);
    }
  };

  const handleSaveNumbers = async () => {
    setError(''); setSaving(true);
    try {
      await apiClient.updateSetting('unclaimed_days_threshold', parseInt(displayDays, 10));
      await apiClient.updateSetting('unclaimed_storage_fee_daily', parseFloat(displayRate));
      setSaved(true);
      setDays(''); setRate('');
      refetch();
      setTimeout(() => setSaved(false), 2000);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="bg-white p-5 rounded-lg shadow">
      <div className="flex items-start justify-between mb-3">
        <div>
          <h2 className="text-lg font-semibold text-primary">Unclaimed Item Storage Fees</h2>
          <p className="text-sm text-gray-500 mt-0.5">
            A daily cron job marks a job "Unclaimed" once it's sat at "Ready for Collection" past the day threshold below, and accrues a
            per-day storage fee onto its invoice (creating one first if it doesn't have one) until the item is collected.
          </p>
        </div>
        {saved && (
          <span className="text-xs font-semibold text-green-700 bg-green-100 border border-green-300 px-2 py-1 rounded ml-4 whitespace-nowrap">
            ✓ Saved
          </span>
        )}
      </div>

      <div className="mb-3 p-3 bg-amber-50 border border-amber-300 rounded text-sm text-amber-800">
        Only legally sound if this was disclosed to the customer up front. Keep this <strong>off</strong> until you're actually printing
        and getting the intake Disclaimer signed on every drop-off (see the Print Disclaimer button on Job Intake / Job Details).
      </div>

      {isLoading ? (
        <p className="text-sm text-gray-500">Loading...</p>
      ) : (
        <>
          <label className="flex items-center gap-2 text-sm cursor-pointer mb-3">
            <input type="checkbox" checked={enabled} onChange={handleToggle} disabled={saving} />
            Automatically mark unclaimed items and accrue storage fees
          </label>
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-sm text-gray-600">Days before "Unclaimed":</span>
            <input
              type="number"
              min={1}
              value={displayDays}
              onChange={(e) => setDays(e.target.value)}
              disabled={saving}
              className="w-20 px-3 py-1.5 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
            />
            <span className="text-sm text-gray-600 ml-2">Daily fee (R):</span>
            <input
              type="number"
              min={0}
              step="0.01"
              value={displayRate}
              onChange={(e) => setRate(e.target.value)}
              disabled={saving}
              className="w-24 px-3 py-1.5 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
            />
            <button
              type="button"
              onClick={handleSaveNumbers}
              disabled={saving}
              className="px-3 py-1.5 bg-primary text-white text-sm font-medium rounded-md hover:bg-blue-700"
            >
              {saving ? 'Saving...' : 'Save'}
            </button>
          </div>
        </>
      )}
      {error && <p className="text-sm text-red-700 mt-2">{error}</p>}
    </div>
  );
}

function OneDriveIntegrationCard() {
  const { data: status, isLoading } = useQuery<any>(() => apiClient.getOneDriveStatus());

  return (
    <div className="bg-white p-5 rounded-lg shadow">
      <h2 className="text-lg font-semibold text-primary">OneDrive Integration</h2>
      <p className="text-sm text-gray-500 mt-0.5 mb-3">
        Powers the Documents feature -- customer/job folders are created automatically, no manual setup needed.
      </p>
      {isLoading ? (
        <p className="text-sm text-gray-500">Checking...</p>
      ) : status?.connected ? (
        <p className="text-sm text-green-700">
          ✓ Connected{status.connected_by_name && ` by ${status.connected_by_name}`}
          {status.connected_at && ` on ${formatDate(status.connected_at)}`}
        </p>
      ) : (
        <a
          href={apiClient.getOneDriveAuthorizeUrl()}
          className="inline-block px-4 py-2 bg-primary text-white text-sm font-medium rounded-md hover:bg-blue-700"
        >
          Connect OneDrive
        </a>
      )}
    </div>
  );
}

export function SettingsPage() {
  const { permissions } = useAuth();
  const [landing, setLanding] = useState<string>(
    () => localStorage.getItem(LANDING_PREF_KEY) ?? '/'
  );
  const [saved, setSaved] = useState(false);

  const handleSave = (path: string) => {
    localStorage.setItem(LANDING_PREF_KEY, path);
    setLanding(path);
    setSaved(true);
    setTimeout(() => setSaved(false), 2000);
  };

  return (
    <Layout>
      <div className="max-w-3xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">Settings</h1>
        <div className="grid gap-4">

          {/* ── Default Landing Page ─────────────────────────────────── */}
          <div className="bg-white p-5 rounded-lg shadow">
            <div className="flex items-start justify-between mb-3">
              <div>
                <h2 className="text-lg font-semibold text-primary">Default Landing Page</h2>
                <p className="text-sm text-gray-500 mt-0.5">
                  Choose which page opens when you log in or click the logo.
                  Saved for <strong>this device only</strong> — each PC / laptop can have its own.
                </p>
              </div>
              {saved && (
                <span className="text-xs font-semibold text-green-700 bg-green-100 border border-green-300 px-2 py-1 rounded ml-4 whitespace-nowrap">
                  ✓ Saved
                </span>
              )}
            </div>
            <div className="grid grid-cols-2 sm:grid-cols-3 gap-2">
              {FALLBACK_TAB_ORDER.map((item) => {
                const active = landing === item.path;
                return (
                  <button
                    key={item.path}
                    type="button"
                    onClick={() => handleSave(item.path)}
                    className={`flex items-center gap-2 px-3 py-2.5 rounded-lg border text-sm font-medium transition text-left ${
                      active
                        ? 'border-primary bg-primary/10 text-primary shadow-sm'
                        : 'border-gray-200 text-gray-600 hover:border-primary/50 hover:bg-gray-50'
                    }`}
                  >
                    <span className={`w-3 h-3 rounded-full border-2 flex-none ${
                      active ? 'border-primary bg-primary' : 'border-gray-300'
                    }`} />
                    {item.label}
                  </button>
                );
              })}
            </div>
          </div>

          {/* ── Unpaid Invoice Reminders ─────────────────────────────── */}
          <UnpaidReminderCard />

          {/* ── "Please Re-Approve" Permission ───────────────────────── */}
          <ReapprovalPermissionCard />

          {/* ── Unclaimed Item Storage Fees ──────────────────────────── */}
          <UnclaimedStorageFeeCard />

          {/* ── OneDrive Integration ─────────────────────────────────── */}
          {hasAdminCapability(permissions, 'manage_onedrive') && <OneDriveIntegrationCard />}

          {/* ── Other Settings Sections ──────────────────────────────── */}
          {SETTINGS_SECTIONS.map((s) => (
            <Link
              key={s.href}
              to={s.href}
              className="block bg-white p-5 rounded-lg shadow hover:shadow-lg transition"
            >
              <h2 className="text-lg font-semibold text-primary">{s.title}</h2>
              <p className="text-sm text-gray-600 mt-1">{s.description}</p>
            </Link>
          ))}

        </div>
      </div>
    </Layout>
  );
}
