import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { PortalLayout } from '../components/PortalLayout';
import { useQuery } from '../hooks/useQuery';
import { usePreservedListState } from '../hooks/usePreservedListState';
import { apiClient } from '../lib/api';
import { formatDate, formatCurrency, toTitleCase } from '../lib/format';

type Tab = 'checklists' | 'non_repair' | 'presumed_returned';

export function PortalChecklistsPage() {
  const [tab, setTab] = useState<Tab>('checklists');

  const tabClass = (t: Tab) =>
    `px-4 py-2 text-sm font-medium rounded-t-md border-b-2 ${
      tab === t ? 'border-teal-600 text-teal-700' : 'border-transparent text-gray-500 hover:text-gray-700'
    }`;

  return (
    <PortalLayout>
      <div className="space-y-6">
        <h1 className="text-3xl font-bold">Checklists</h1>

        <div className="border-b border-gray-300 flex gap-2">
          <button type="button" className={tabClass('checklists')} onClick={() => setTab('checklists')}>
            Checklists
          </button>
          <button type="button" className={tabClass('non_repair')} onClick={() => setTab('non_repair')}>
            Broken (Not Able to Check)
          </button>
          <button type="button" className={tabClass('presumed_returned')} onClick={() => setTab('presumed_returned')}>
            Returned Items
          </button>
        </div>

        {tab === 'checklists' && <ChecklistsTab />}
        {tab === 'non_repair' && <SupplementalItemsTab category="non_repair" showIssueAndQuote />}
        {tab === 'presumed_returned' && <SupplementalItemsTab category="presumed_returned" showIssueAndQuote={false} />}
      </div>
    </PortalLayout>
  );
}

function ChecklistsTab() {
  const navigate = useNavigate();
  const { search, setSearch } = usePreservedListState();
  const { data: checklists, isLoading } = useQuery<any[]>(() => apiClient.getPortalChecklists());
  const { data: brokenItems } = useQuery<any[]>(() => apiClient.getPortalChecklistExtras('non_repair'));
  const { data: returnedItems } = useQuery<any[]>(() => apiClient.getPortalChecklistExtras('presumed_returned'));

  const brokenRefs = useMemo(() => new Set((brokenItems || []).map((i: any) => i.ref_code).filter(Boolean)), [brokenItems]);
  const returnedRefs = useMemo(() => new Set((returnedItems || []).map((i: any) => i.ref_code).filter(Boolean)), [returnedItems]);

  const statusFor = (c: any): { label: string; className: string } => {
    if (c.ref_code && brokenRefs.has(c.ref_code)) return { label: 'Broken', className: 'bg-red-100 text-red-800' };
    if (c.ref_code && returnedRefs.has(c.ref_code)) return { label: 'Returned', className: 'bg-blue-100 text-blue-800' };
    return { label: 'Full Checklist', className: 'bg-green-100 text-green-800' };
  };

  const filtered = useMemo(() => {
    if (!checklists) return [];
    if (!search) return checklists;
    const term = search.toLowerCase();
    return checklists.filter(
      (c: any) =>
        c.checklist_number?.toLowerCase().includes(term) ||
        c.brand?.toLowerCase().includes(term) ||
        c.model?.toLowerCase().includes(term) ||
        c.serial?.toLowerCase().includes(term) ||
        c.job_number?.toLowerCase().includes(term) ||
        c.stock_number?.toLowerCase().includes(term)
    );
  }, [checklists, search]);

  return (
    <div className="space-y-6">
      <p className="text-sm text-gray-600">
        Diagnostic checklists run on your devices, including ones requested before repair approval.
      </p>

      <div className="bg-white p-4 rounded-lg shadow">
        <input
          type="text"
          placeholder="Search by checklist number, device, serial, stock #, or job #..."
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-teal-600"
        />
      </div>

      {isLoading ? (
        <div className="text-center py-12 text-gray-600">Loading checklists...</div>
      ) : filtered.length === 0 ? (
        <div className="text-center py-12 text-gray-600">
          {checklists?.length === 0 ? 'No checklists yet' : 'No matching checklists'}
        </div>
      ) : (
        <div className="grid gap-4">
          {filtered.map((c: any) => {
            const status = statusFor(c);
            return (
              <div
                key={c.id}
                onClick={() => navigate(`/portal/checklists/${c.id}`)}
                className="bg-white p-6 rounded-lg shadow hover:shadow-lg transition cursor-pointer"
              >
                <div className="grid grid-cols-2 sm:grid-cols-5 gap-4 items-center">
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Checklist #</p>
                    <p className="font-semibold text-lg">{c.checklist_number}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Stock Code</p>
                    <p className="font-semibold uppercase">{c.stock_number || '-'}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Device</p>
                    <p className="font-semibold uppercase">{c.brand} {c.model}</p>
                    <p className="text-sm text-gray-600 uppercase">{c.serial}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Status</p>
                    <span className={`inline-block px-2 py-1 rounded text-xs font-semibold ${status.className}`}>
                      {status.label}
                    </span>
                  </div>
                  <div className="text-right">
                    <p className="text-xs text-gray-600 uppercase">Received</p>
                    <p className="font-semibold">{formatDate(c.created_at)}</p>
                  </div>
                </div>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}

const EMPTY_FORM = { ref_code: '', stock_code: '', description: '', serial: '', issue: '', quote: '' };

function SupplementalItemsTab({ category, showIssueAndQuote }: { category: string; showIssueAndQuote: boolean }) {
  const { data: items, isLoading, refetch } = useQuery<any[]>(() => apiClient.getPortalChecklistExtras(category), [category]);

  const [showForm, setShowForm] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(EMPTY_FORM);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const startAdd = () => {
    setForm(EMPTY_FORM);
    setEditingId(null);
    setShowForm(true);
    setError('');
  };

  const startEdit = (item: any) => {
    setForm({
      ref_code: item.ref_code || '',
      stock_code: item.stock_code || '',
      description: item.description || '',
      serial: item.serial || '',
      issue: item.issue || '',
      quote: item.quote ?? '',
    });
    setEditingId(item.id);
    setShowForm(true);
    setError('');
  };

  const cancel = () => {
    setShowForm(false);
    setEditingId(null);
    setForm(EMPTY_FORM);
    setError('');
  };

  const save = async () => {
    setSaving(true);
    setError('');
    try {
      if (editingId) {
        await apiClient.updatePortalChecklistExtra(editingId, form);
      } else {
        await apiClient.createPortalChecklistExtra({ ...form, category });
      }
      cancel();
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  };

  const remove = async (id: number) => {
    if (!window.confirm('Remove this item?')) return;
    try {
      await apiClient.deletePortalChecklistExtra(id);
      refetch();
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Failed to remove this item');
    }
  };

  return (
    <div className="space-y-6">
      <div className="flex justify-end">
        {!showForm && (
          <button
            type="button"
            onClick={startAdd}
            className="px-4 py-2 bg-teal-600 text-white text-sm font-medium rounded-md hover:bg-teal-700"
          >
            + Add Item
          </button>
        )}
      </div>

      {showForm && (
        <div className="bg-white p-6 rounded-lg shadow space-y-3">
          {error && <div className="p-3 bg-red-100 border border-red-400 text-red-700 rounded text-sm">{error}</div>}
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label className="block text-xs text-gray-600 mb-1">Ref</label>
              <input
                type="text"
                value={form.ref_code}
                onChange={(e) => setForm({ ...form, ref_code: e.target.value })}
                className="w-full px-3 py-2 border border-gray-300 rounded-md"
              />
            </div>
            <div>
              <label className="block text-xs text-gray-600 mb-1">Stock Code</label>
              <input
                type="text"
                value={form.stock_code}
                onChange={(e) => setForm({ ...form, stock_code: e.target.value })}
                className="w-full px-3 py-2 border border-gray-300 rounded-md"
              />
            </div>
            <div className="col-span-2">
              <label className="block text-xs text-gray-600 mb-1">Description</label>
              <input
                type="text"
                value={form.description}
                onChange={(e) => setForm({ ...form, description: e.target.value })}
                onBlur={(e) => setForm((f) => ({ ...f, description: toTitleCase(e.target.value) }))}
                className="w-full px-3 py-2 border border-gray-300 rounded-md"
              />
            </div>
            <div>
              <label className="block text-xs text-gray-600 mb-1">Serial</label>
              <input
                type="text"
                value={form.serial}
                onChange={(e) => setForm({ ...form, serial: e.target.value })}
                className="w-full px-3 py-2 border border-gray-300 rounded-md"
              />
            </div>
            {showIssueAndQuote && (
              <div>
                <label className="block text-xs text-gray-600 mb-1">Quote (R)</label>
                <input
                  type="number"
                  value={form.quote}
                  onChange={(e) => setForm({ ...form, quote: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md"
                />
              </div>
            )}
            {showIssueAndQuote && (
              <div className="col-span-2">
                <label className="block text-xs text-gray-600 mb-1">Issue</label>
                <textarea
                  value={form.issue}
                  onChange={(e) => setForm({ ...form, issue: e.target.value })}
                  onBlur={(e) => setForm((f) => ({ ...f, issue: toTitleCase(e.target.value) }))}
                  rows={2}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md"
                />
              </div>
            )}
          </div>
          <div className="flex gap-2">
            <button
              type="button"
              onClick={save}
              disabled={saving}
              className="px-4 py-2 bg-teal-600 text-white text-sm font-medium rounded-md hover:bg-teal-700 disabled:opacity-50"
            >
              {saving ? 'Saving...' : editingId ? 'Save Changes' : 'Add'}
            </button>
            <button
              type="button"
              onClick={cancel}
              className="px-4 py-2 bg-gray-200 text-gray-700 text-sm font-medium rounded-md hover:bg-gray-300"
            >
              Cancel
            </button>
          </div>
        </div>
      )}

      {isLoading ? (
        <div className="text-center py-12 text-gray-600">Loading...</div>
      ) : !items || items.length === 0 ? (
        <div className="text-center py-12 text-gray-600">No items yet</div>
      ) : (
        <div className="grid gap-3">
          {items.map((item: any) => (
            <div key={item.id} className="bg-white p-4 rounded-lg shadow flex flex-wrap items-center justify-between gap-4">
              <div className="grid grid-cols-2 sm:grid-cols-4 gap-4 flex-1 min-w-[12rem]">
                <div>
                  <p className="text-xs text-gray-600 uppercase">Ref</p>
                  <p className="font-semibold">{item.ref_code || '-'}</p>
                </div>
                <div>
                  <p className="text-xs text-gray-600 uppercase">Stock Code</p>
                  <p className="font-semibold">{item.stock_code || '-'}</p>
                </div>
                <div className="col-span-2">
                  <p className="text-xs text-gray-600 uppercase">Description</p>
                  <p className="font-semibold">{item.description || '-'}</p>
                  {item.serial && <p className="text-sm text-gray-600 uppercase">S/N: {item.serial}</p>}
                </div>
                {showIssueAndQuote && (item.issue || item.quote) && (
                  <div className="col-span-4">
                    {item.issue && <p className="text-sm text-orange-700">{item.issue}</p>}
                    {item.quote && <p className="text-sm font-semibold">{formatCurrency(item.quote)}</p>}
                  </div>
                )}
              </div>
              <div className="flex gap-2 shrink-0">
                <button
                  type="button"
                  onClick={() => startEdit(item)}
                  className="px-3 py-1.5 text-sm bg-gray-100 text-gray-700 rounded-md hover:bg-gray-200"
                >
                  Edit
                </button>
                <button
                  type="button"
                  onClick={() => remove(item.id)}
                  className="px-3 py-1.5 text-sm bg-red-100 text-red-700 rounded-md hover:bg-red-200"
                >
                  Remove
                </button>
              </div>
            </div>
          ))}
        </div>
      )}
    </div>
  );
}
