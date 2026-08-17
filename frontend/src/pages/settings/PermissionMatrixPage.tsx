import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { Layout } from '../../components/Layout';
import { Button, SelectField } from '../../components/FormFields';
import { Toggle, ScopeSelect } from '../../components/Toggle';
import { useQuery } from '../../hooks/useQuery';
import { apiClient } from '../../lib/api';
import { Permissions } from '../../lib/permissions';

interface PermissionSchema {
  tabs: Record<string, string>;
  resources: Record<string, { label: string; actions: string[] }>;
  customers: Record<string, string>;
  internal_notes: Record<string, string>;
  messaging: Record<string, string>;
  email_sending: Record<string, string>;
  admin: Record<string, string>;
}

const EDITABLE_ROLES = ['manager', 'technician', 'viewer'];

export function PermissionMatrixPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const userIdParam = searchParams.get('userId');

  const [mode, setMode] = useState<'role' | 'user'>(userIdParam ? 'user' : 'role');
  const [selectedRole, setSelectedRole] = useState('technician');
  const [selectedUserId, setSelectedUserId] = useState<string>(userIdParam || '');
  const [value, setValue] = useState<Permissions | null>(null);
  const [editable, setEditable] = useState(true);
  const [saving, setSaving] = useState(false);
  const [savedMsg, setSavedMsg] = useState('');
  const [loadError, setLoadError] = useState('');

  const { data: schema, error: schemaError } = useQuery<PermissionSchema>(() => apiClient.getPermissionSchema());
  const { data: staff } = useQuery<any[]>(() => apiClient.getUsers(), [], { skip: mode !== 'user' });

  useEffect(() => {
    setSavedMsg('');
    setLoadError('');
    if (mode === 'role') {
      apiClient
        .getRole(selectedRole)
        .then((res) => {
          setValue(res.data.data.permissions);
          setEditable(res.data.data.editable);
        })
        .catch((err) => setLoadError(err?.response?.data?.message || 'Failed to load role permissions'));
    } else if (mode === 'user' && selectedUserId) {
      apiClient
        .getUserPermissions(selectedUserId)
        .then((res) => {
          setValue(res.data.data.effective);
          setEditable(res.data.data.editable);
        })
        .catch((err) => setLoadError(err?.response?.data?.message || 'Failed to load staff member permissions'));
    } else {
      setValue(null);
    }
  }, [mode, selectedRole, selectedUserId]);

  const handleSave = async () => {
    if (!value) return;
    setSaving(true);
    setSavedMsg('');
    try {
      if (mode === 'role') {
        await apiClient.updateRolePermissions(selectedRole, value);
      } else {
        await apiClient.updateUserPermissions(selectedUserId, value);
      }
      setSavedMsg('Saved. Takes effect immediately -- no re-login needed.');
    } finally {
      setSaving(false);
    }
  };

  const handleResetOverride = async () => {
    if (mode !== 'user' || !selectedUserId) return;
    if (!window.confirm('Clear this user\'s override? They will go back to their role\'s default permissions.')) return;
    await apiClient.updateUserPermissions(selectedUserId, {});
    const res = await apiClient.getUserPermissions(selectedUserId);
    setValue(res.data.data.effective);
    setSavedMsg('Override cleared -- back to role default.');
  };

  if (schemaError) {
    return (
      <Layout>
        <div className="max-w-4xl mx-auto p-4 bg-red-100 border border-red-400 text-red-700 rounded">
          Failed to load: {schemaError}
        </div>
      </Layout>
    );
  }
  if (!schema) {
    return <Layout><p className="text-gray-600">Loading...</p></Layout>;
  }

  const setTab = (key: string, v: boolean) =>
    setValue((prev) => (prev ? { ...prev, tabs: { ...prev.tabs, [key]: v } } : prev));
  const setResourceAction = (resource: string, action: string, v: 'all' | 'own' | 'none') =>
    setValue((prev) =>
      prev
        ? { ...prev, resources: { ...prev.resources, [resource]: { ...prev.resources[resource], [action]: v } } }
        : prev
    );

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <Link to="/settings" className="text-sm text-gray-500 hover:underline">← Settings</Link>
        <h1 className="text-3xl font-bold mb-6">Staff & Permissions</h1>

        <div className="bg-white p-4 rounded-lg shadow mb-6 flex flex-wrap items-end gap-4">
          <div className="flex flex-wrap gap-2">
            <Button
              type="button"
              variant={mode === 'role' ? 'primary' : 'secondary'}
              onClick={() => { setMode('role'); setSearchParams({}); }}
            >
              Role Defaults
            </Button>
            <Button
              type="button"
              variant={mode === 'user' ? 'primary' : 'secondary'}
              onClick={() => setMode('user')}
            >
              Individual Staff Override
            </Button>
          </div>

          {mode === 'role' ? (
            <SelectField label="Role" value={selectedRole} onChange={(e) => setSelectedRole(e.target.value)} className="mb-0">
              {EDITABLE_ROLES.map((r) => <option key={r} value={r} className="capitalize">{r}</option>)}
              <option value="administrator">Administrator (always full access)</option>
            </SelectField>
          ) : (
            <SelectField
              label="Staff Member"
              value={selectedUserId}
              onChange={(e) => { setSelectedUserId(e.target.value); setSearchParams(e.target.value ? { userId: e.target.value } : {}); }}
            >
              <option value="">-- Select staff member --</option>
              {(staff || []).filter((u: any) => !u.deleted_at).map((u: any) => (
                <option key={u.id} value={u.id}>{u.full_name || u.username} ({u.role})</option>
              ))}
            </SelectField>
          )}
        </div>

        {!editable && (
          <div className="mb-4 p-3 bg-blue-50 border border-blue-200 text-blue-800 rounded text-sm">
            Administrator accounts always have full access and cannot be restricted.
          </div>
        )}

        {loadError && (
          <div className="mb-4 p-3 bg-red-100 border border-red-400 text-red-700 rounded text-sm">{loadError}</div>
        )}

        {!value && !loadError && (mode === 'role' || selectedUserId) && (
          <p className="text-gray-500 text-sm mb-4">Loading...</p>
        )}

        {value && (
          <div className={editable ? '' : 'opacity-60 pointer-events-none'}>
            <Section title="Visible Tabs">
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                {Object.entries(schema.tabs).map(([key, label]) => (
                  <Toggle key={key} checked={!!value.tabs[key]} onChange={(v) => setTab(key, v)} label={label} disabled={!editable} />
                ))}
              </div>
            </Section>

            <Section title="Records">
              <div className="space-y-3">
                {Object.entries(schema.resources).map(([resKey, resDef]) => (
                  <div key={resKey} className="flex items-center gap-4">
                    <span className="w-28 text-sm font-medium">{resDef.label}</span>
                    <div className="flex flex-wrap gap-3">
                      {resDef.actions.map((action) => (
                        <div key={action} className="flex items-center gap-1.5">
                          <span className="text-xs text-gray-500 capitalize">{action}</span>
                          <ScopeSelect
                            value={value.resources[resKey]?.[action] ?? 'none'}
                            onChange={(v) => setResourceAction(resKey, action, v)}
                            disabled={!editable}
                          />
                        </div>
                      ))}
                    </div>
                  </div>
                ))}
              </div>
            </Section>

            <Section title="Customer Information">
              <Toggle
                checked={value.customers.view_contact_info}
                onChange={(v) => setValue((p) => (p ? { ...p, customers: { view_contact_info: v } } : p))}
                label="View customer phone/cell and address (name is always visible on records you can open)"
                disabled={!editable}
              />
            </Section>

            <Section title="Technical Access">
              <Toggle
                checked={value.internal_notes.view}
                onChange={(v) => setValue((p) => (p ? { ...p, internal_notes: { view: v } } : p))}
                label={schema.internal_notes.view}
                disabled={!editable}
              />
            </Section>

            <Section title="Internal Messaging">
              <SelectField
                label=""
                value={value.messaging.mode}
                onChange={(e) => setValue((p) => (p ? { ...p, messaging: { mode: e.target.value as 'full' | 'read_only' } } : p))}
                disabled={!editable}
                className="max-w-xs mb-0"
              >
                <option value="full">Full (read + send)</option>
                <option value="read_only">Read-only (can't send or delete)</option>
              </SelectField>
            </Section>

            <Section title="Email">
              <Toggle
                checked={value.email_sending.enabled}
                onChange={(v) => setValue((p) => (p ? { ...p, email_sending: { enabled: v } } : p))}
                label="Allow sending emails to clients"
                disabled={!editable}
              />
            </Section>

            <Section title="Admin Capabilities">
              <div className="space-y-2">
                {Object.entries(schema.admin).map(([key, label]) => (
                  <Toggle
                    key={key}
                    checked={!!(value.admin as any)[key]}
                    onChange={(v) => setValue((p) => (p ? { ...p, admin: { ...p.admin, [key]: v } } : p))}
                    label={label}
                    disabled={!editable}
                  />
                ))}
              </div>
            </Section>
          </div>
        )}

        {value && editable && (
          <div className="flex items-center gap-3 mt-2">
            <Button type="button" variant="primary" onClick={handleSave} disabled={saving}>
              {saving ? 'Saving...' : 'Save'}
            </Button>
            {mode === 'user' && (
              <Button type="button" variant="secondary" onClick={handleResetOverride}>
                Reset to Role Default
              </Button>
            )}
            {savedMsg && <span className="text-sm text-green-600">{savedMsg}</span>}
          </div>
        )}
      </div>
    </Layout>
  );
}

function Section({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <div className="bg-white p-5 rounded-lg shadow mb-4">
      <h2 className="text-sm font-semibold uppercase text-gray-500 mb-3">{title}</h2>
      {children}
    </div>
  );
}
