import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Layout } from '../../components/Layout';
import { Button, Modal, TextField, SelectField } from '../../components/FormFields';
import { useQuery } from '../../hooks/useQuery';
import { apiClient } from '../../lib/api';

const ROLE_OPTIONS = ['administrator', 'manager', 'technician', 'viewer'];

interface StaffFormState {
  id?: number;
  username: string;
  email: string;
  full_name: string;
  role: string;
  password: string;
}

const emptyForm: StaffFormState = { username: '', email: '', full_name: '', role: 'technician', password: '' };

export function StaffListPage() {
  const { data: staff, isLoading, error: loadError, refetch } = useQuery<any[]>(() => apiClient.getUsers({ include_archived: '1' }));
  const [modalOpen, setModalOpen] = useState(false);
  const [form, setForm] = useState<StaffFormState>(emptyForm);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  const openCreate = () => {
    setForm(emptyForm);
    setError('');
    setModalOpen(true);
  };

  const openEdit = (user: any) => {
    setForm({ id: user.id, username: user.username, email: user.email, full_name: user.full_name || '', role: user.role, password: '' });
    setError('');
    setModalOpen(true);
  };

  const handleSave = async () => {
    setSaving(true);
    setError('');
    try {
      if (form.id) {
        const payload: any = { full_name: form.full_name, email: form.email, role: form.role };
        if (form.password) payload.password = form.password;
        await apiClient.updateUser(form.id, payload);
      } else {
        await apiClient.createUser(form);
      }
      setModalOpen(false);
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save staff account');
    } finally {
      setSaving(false);
    }
  };

  const handleDeactivate = async (user: any) => {
    if (!window.confirm(`Deactivate ${user.full_name || user.username}? They will no longer be able to log in.`)) return;
    try {
      await apiClient.deleteUser(user.id);
      refetch();
    } catch (err: any) {
      window.alert(err?.response?.data?.message || 'Failed to deactivate account');
    }
  };

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <div className="flex flex-wrap items-center justify-between gap-3 mb-6">
          <div>
            <Link to="/settings" className="text-sm text-gray-500 hover:underline">← Settings</Link>
            <h1 className="text-2xl sm:text-3xl font-bold">Staff Accounts</h1>
          </div>
          <Button type="button" variant="primary" onClick={openCreate}>+ New Staff Account</Button>
        </div>

        {isLoading ? (
          <p className="text-gray-600">Loading...</p>
        ) : loadError ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{loadError}</div>
        ) : (
          <div className="bg-white rounded-lg shadow divide-y">
            {(staff || []).map((user: any) => (
              <div key={user.id} className={`p-4 flex flex-wrap items-center justify-between gap-3 ${user.deleted_at ? 'opacity-50' : ''}`}>
                <div>
                  <p className="font-semibold">
                    {user.full_name || user.username}
                    {user.deleted_at && <span className="ml-2 text-xs text-red-600 uppercase">Deactivated</span>}
                  </p>
                  <p className="text-sm text-gray-600">{user.username} &middot; {user.email} &middot; <span className="capitalize">{user.role}</span></p>
                </div>
                <div className="flex items-center gap-3">
                  <Link to={`/settings/permissions?userId=${user.id}`} className="text-sm text-primary hover:underline">
                    Permissions
                  </Link>
                  <button type="button" onClick={() => openEdit(user)} className="text-sm text-gray-700 hover:underline">
                    Edit
                  </button>
                  {!user.deleted_at && (
                    <button type="button" onClick={() => handleDeactivate(user)} className="text-sm text-red-600 hover:underline">
                      Deactivate
                    </button>
                  )}
                </div>
              </div>
            ))}
          </div>
        )}
      </div>

      <Modal isOpen={modalOpen} onClose={() => setModalOpen(false)} title={form.id ? 'Edit Staff Account' : 'New Staff Account'}>
        {error && <div className="mb-4 p-3 bg-red-100 border border-red-400 text-red-700 rounded text-sm">{error}</div>}
        {!form.id && (
          <TextField label="Username" value={form.username} onChange={(e) => setForm((f) => ({ ...f, username: e.target.value }))} />
        )}
        <TextField label="Full Name" titleCase value={form.full_name} onChange={(e) => setForm((f) => ({ ...f, full_name: e.target.value }))} />
        <TextField label="Email" type="email" value={form.email} onChange={(e) => setForm((f) => ({ ...f, email: e.target.value }))} />
        <SelectField label="Role" value={form.role} onChange={(e) => setForm((f) => ({ ...f, role: e.target.value }))}>
          {ROLE_OPTIONS.map((r) => <option key={r} value={r} className="capitalize">{r}</option>)}
        </SelectField>
        <TextField
          label={form.id ? 'New Password (leave blank to keep current)' : 'Password'}
          type="password"
          value={form.password}
          onChange={(e) => setForm((f) => ({ ...f, password: e.target.value }))}
        />
        <Button type="button" variant="primary" className="w-full" onClick={handleSave} disabled={saving}>
          {saving ? 'Saving...' : 'Save'}
        </Button>
      </Modal>
    </Layout>
  );
}
