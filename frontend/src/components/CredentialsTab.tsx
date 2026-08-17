import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { toTitleCase } from '../lib/format';

// ─── Types ────────────────────────────────────────────────────────────────────

interface StaffRow {
  id: number;
  customer_id: number;
  name: string;
  pin: string | null;
  is_admin?: boolean | number;
}

interface PortalLogin {
  user_id: number;
  username: string;
  portal_email: string;
  password: string | null;
}

interface CredentialEntry {
  customer_id: number;
  customer_name: string;
  portal_login: PortalLogin | null;
  staff: StaffRow[];
}

// ─── Inline-edit helpers ──────────────────────────────────────────────────────

function SaveCancelBtns({
  onSave,
  onCancel,
  busy,
  saveLabel = 'Save',
}: {
  onSave: () => void;
  onCancel: () => void;
  busy: boolean;
  saveLabel?: string;
}) {
  return (
    <div className="flex gap-1">
      <button
        type="button"
        onClick={onSave}
        disabled={busy}
        className="px-2 py-0.5 text-xs rounded bg-primary text-white hover:opacity-90 disabled:opacity-50"
      >
        {busy ? '...' : saveLabel}
      </button>
      <button
        type="button"
        onClick={onCancel}
        disabled={busy}
        className="px-2 py-0.5 text-xs rounded border border-gray-300 hover:bg-gray-100 disabled:opacity-50"
      >
        Cancel
      </button>
    </div>
  );
}

// ─── Portal Login Cell ────────────────────────────────────────────────────────

function LoginCell({
  customerId,
  login,
  onRefetch,
}: {
  customerId: number;
  login: PortalLogin | null;
  onRefetch: () => void;
}) {
  const [editing, setEditing] = useState(false);
  const [creating, setCreating] = useState(false);
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const startEdit = () => {
    setUsername(login?.username ?? '');
    setPassword('');
    setEditing(true);
  };

  const startCreate = () => {
    setUsername('');
    setPassword('');
    setCreating(true);
  };

  const cancel = () => { setEditing(false); setCreating(false); setError(''); };

  const save = async () => {
    setBusy(true); setError('');
    try {
      await apiClient.updatePortalLogin(customerId, {
        username: username.trim() || undefined,
        password: password.trim() || undefined,
      });
      setEditing(false); setCreating(false); setPassword('');
      onRefetch();
    } catch (e: any) {
      setError(e?.response?.data?.message || 'Failed');
    } finally {
      setBusy(false);
    }
  };

  if (editing || creating) {
    return (
      <div className="space-y-1">
        <input
          type="text"
          value={username}
          onChange={(e) => setUsername(e.target.value)}
          placeholder={login ? 'New username (blank = keep)' : 'Username'}
          className="w-full px-2 py-1 border border-gray-300 rounded text-xs"
          disabled={busy}
          autoFocus
        />
        <input
          type="text"
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          placeholder={login ? 'New password (blank = keep)' : 'Password'}
          className="w-full px-2 py-1 border border-gray-300 rounded text-xs font-mono"
          disabled={busy}
        />
        {error && <p className="text-xs text-red-600">{error}</p>}
        <SaveCancelBtns onSave={save} onCancel={cancel} busy={busy} saveLabel={creating ? 'Create Login' : 'Save'} />
      </div>
    );
  }

  if (login) {
    return (
      <div className="flex items-center justify-between gap-2 group">
        <div className="min-w-0">
          <span className="font-mono text-xs font-semibold text-gray-800">{login.username}</span>
          <span className={`ml-2 font-mono text-xs ${login.password ? 'text-gray-700' : 'text-orange-500 italic'}`}>
            {login.password || '(hidden -- set before this feature; edit to reveal)'}
          </span>
        </div>
        <button
          type="button"
          onClick={startEdit}
          className="text-xs text-primary hover:underline opacity-0 group-hover:opacity-100 transition-opacity shrink-0"
        >
          Edit
        </button>
      </div>
    );
  }

  return (
    <button
      type="button"
      onClick={startCreate}
      className="text-xs text-gray-400 hover:text-primary hover:underline italic"
    >
      + Create login
    </button>
  );
}

// ─── Staff Row Cell ───────────────────────────────────────────────────────────

function StaffRowCell({
  s,
  customerId,
  onRefetch,
}: {
  s: StaffRow;
  customerId: number;
  onRefetch: () => void;
}) {
  const [editing, setEditing] = useState(false);
  const [name, setName] = useState(s.name);
  const [pin, setPin] = useState(s.pin ?? '');
  const [isAdmin, setIsAdmin] = useState(s.is_admin !== undefined ? !!s.is_admin : true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const startEdit = () => { setName(s.name); setPin(s.pin ?? ''); setIsAdmin(s.is_admin !== undefined ? !!s.is_admin : true); setEditing(true); };
  const cancel = () => { setEditing(false); setError(''); };

  const save = async () => {
    setBusy(true); setError('');
    try {
      await apiClient.updateCustomerStaff(customerId, s.id, { name: name.trim(), pin: pin.trim() || undefined, is_admin: isAdmin });
      setEditing(false);
      onRefetch();
    } catch (e: any) {
      setError(e?.response?.data?.message || 'Failed');
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    if (s.name === 'HR') return; // HR is protected
    setBusy(true);
    try {
      await apiClient.deleteCustomerStaff(customerId, s.id);
      onRefetch();
    } finally {
      setBusy(false);
    }
  };

  if (editing) {
    return (
      <div className="flex items-center gap-1 flex-wrap">
        <input
          type="text"
          value={name}
          onChange={(e) => setName(e.target.value)}
          onBlur={(e) => setName(toTitleCase(e.target.value))}
          className="flex-1 min-w-0 px-2 py-0.5 border border-gray-300 rounded text-xs"
          disabled={busy}
          autoFocus
        />
        <input
          type="text"
          value={pin}
          onChange={(e) => setPin(e.target.value)}
          placeholder="PIN"
          className="w-16 px-2 py-0.5 border border-gray-300 rounded text-xs font-mono"
          disabled={busy}
        />
        <label className="flex items-center gap-1 text-[11px] cursor-pointer select-none">
          <input
            type="checkbox"
            checked={isAdmin}
            onChange={(e) => setIsAdmin(e.target.checked)}
            className="rounded"
          />
          <span>Admin</span>
        </label>
        {error && <p className="text-xs text-red-600 w-full">{error}</p>}
        <SaveCancelBtns onSave={save} onCancel={cancel} busy={busy} />
      </div>
    );
  }

  return (
    <div className="flex items-center gap-2 group">
      <span className="flex-1 text-xs font-medium text-gray-800 truncate flex items-center gap-1.5">
        {s.name}
        {s.is_admin !== 0 && s.is_admin !== false ? (
          <span className="text-[9px] font-bold bg-teal-100 text-teal-800 px-1 py-0.2 rounded border border-teal-200 uppercase">Admin</span>
        ) : (
          <span className="text-[9px] text-gray-400 bg-gray-100 px-1 py-0.2 rounded">Std</span>
        )}
      </span>
      <span className={`font-mono text-xs ${s.pin ? 'text-gray-700' : 'text-orange-500 italic'}`}>
        {s.pin || 'no PIN'}
      </span>
      <div className="flex gap-1 opacity-0 group-hover:opacity-100 transition-opacity shrink-0">
        <button type="button" onClick={startEdit} className="text-xs text-primary hover:underline">
          Edit
        </button>
        {s.name !== 'HR' && (
          <button type="button" onClick={remove} disabled={busy} className="text-xs text-red-500 hover:underline">
            ✕
          </button>
        )}
      </div>
    </div>
  );
}

// ─── Add Staff Row ────────────────────────────────────────────────────────────

function AddStaffRow({ customerId, onRefetch }: { customerId: number; onRefetch: () => void }) {
  const [open, setOpen] = useState(false);
  const [name, setName] = useState('');
  const [pin, setPin] = useState('');
  const [busy, setBusy] = useState(false);

  const save = async () => {
    if (!name.trim()) return;
    setBusy(true);
    try {
      await apiClient.addCustomerStaff(customerId, { name: name.trim(), pin: pin.trim() || undefined });
      setName(''); setPin(''); setOpen(false);
      onRefetch();
    } finally {
      setBusy(false);
    }
  };

  if (!open) {
    return (
      <button
        type="button"
        onClick={() => setOpen(true)}
        className="text-xs text-gray-400 hover:text-primary hover:underline italic"
      >
        + Add staff
      </button>
    );
  }

  return (
    <div className="flex items-center gap-1 flex-wrap pt-1">
      <input
        type="text"
        value={name}
        onChange={(e) => setName(e.target.value)}
        onBlur={(e) => setName(toTitleCase(e.target.value))}
        placeholder="Staff name"
        className="flex-1 min-w-0 px-2 py-0.5 border border-gray-300 rounded text-xs"
        disabled={busy}
        autoFocus
      />
      <input
        type="text"
        value={pin}
        onChange={(e) => setPin(e.target.value)}
        placeholder="PIN"
        className="w-20 px-2 py-0.5 border border-gray-300 rounded text-xs font-mono"
        disabled={busy}
      />
      <SaveCancelBtns onSave={save} onCancel={() => { setOpen(false); setName(''); setPin(''); }} busy={busy} saveLabel="Add" />
    </div>
  );
}

// ─── Main CredentialsTab ──────────────────────────────────────────────────────

export function CredentialsTab() {
  const navigate = useNavigate();
  const [search, setSearch] = useState('');

  const { data, isLoading, refetch } = useQuery<CredentialEntry[]>(
    () => apiClient.getAllCredentials(),
    []
  );

  const filtered = (data || []).filter((entry) =>
    entry.customer_name.toLowerCase().includes(search.toLowerCase())
  );

  return (
    <div className="space-y-4">
      {/* Search */}
      <div className="bg-white p-4 rounded-lg shadow">
        <input
          type="text"
          placeholder="Search customers..."
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
        />
        {data && (
          <p className="text-xs text-gray-500 mt-1">
            {filtered.length} of {data.length} customers with credentials
          </p>
        )}
      </div>

      {isLoading ? (
        <div className="text-center py-12 text-gray-500">Loading credentials...</div>
      ) : filtered.length === 0 ? (
        <div className="text-center py-12 text-gray-500">
          {search ? 'No matching customers' : 'No customers with credentials yet'}
        </div>
      ) : (
        /* Table header */
        <div className="bg-white rounded-lg shadow overflow-hidden">
          <div className="grid grid-cols-12 gap-4 px-4 py-2 border-b bg-gray-50 text-xs font-semibold uppercase text-gray-500 tracking-wide">
            <div className="col-span-3">Customer</div>
            <div className="col-span-4">Portal Login</div>
            <div className="col-span-5">Staff / PINs</div>
          </div>

          <div className="divide-y divide-gray-100">
            {filtered.map((entry) => (
              <div
                key={entry.customer_id}
                className="grid grid-cols-12 gap-4 px-4 py-3 hover:bg-gray-50 transition-colors items-start"
              >
                {/* Customer name */}
                <div className="col-span-3">
                  <button
                    type="button"
                    onClick={() => navigate(`/customers/${entry.customer_id}`)}
                    className="text-sm font-semibold text-primary hover:underline text-left leading-snug"
                  >
                    {entry.customer_name}
                  </button>
                </div>

                {/* Portal login */}
                <div className="col-span-4">
                  <LoginCell
                    customerId={entry.customer_id}
                    login={entry.portal_login}
                    onRefetch={refetch}
                  />
                </div>

                {/* Staff + PINs */}
                <div className="col-span-5 space-y-1">
                  {entry.staff.map((s) => (
                    <StaffRowCell
                      key={s.id}
                      s={s}
                      customerId={entry.customer_id}
                      onRefetch={refetch}
                    />
                  ))}
                  <AddStaffRow customerId={entry.customer_id} onRefetch={refetch} />
                </div>
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}
