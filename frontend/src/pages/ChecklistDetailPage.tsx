import { useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button, TextField } from '../components/FormFields';
import { DocumentActions } from '../components/DocumentActions';
import { ChecklistItemsEditor } from '../components/ChecklistItemsEditor';
import { ChecklistIssuesEditor, ChecklistIssue } from '../components/ChecklistIssuesEditor';
import { PermissionGate } from '../components/PermissionGate';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatDate, formatIssuePrice, formatPdfFilename } from '../lib/format';
import { groupChecklistItems } from '../lib/checklistGroups';

function answerColor(answer: string) {
  const a = (answer || '').toLowerCase();
  if (a.includes('pass')) return 'text-green-700';
  if (a.includes('fail')) return 'text-red-700';
  return 'text-gray-600';
}

export function ChecklistDetailPage() {
  const { checklistId } = useParams<{ checklistId: string }>();
  const navigate = useNavigate();
  const [sending, setSending] = useState(false);
  const [sendResult, setSendResult] = useState<string[] | null>(null);
  const [error, setError] = useState('');
  const [editing, setEditing] = useState(false);
  const [editItems, setEditItems] = useState<Record<string, string>>({});
  const [editIssues, setEditIssues] = useState<ChecklistIssue[]>([]);
  const [editBrand, setEditBrand] = useState('');
  const [editModel, setEditModel] = useState('');
  const [editSerial, setEditSerial] = useState('');
  const [saving, setSaving] = useState(false);

  const { data: checklist, isLoading, refetch } = useQuery<any>(
    () => apiClient.getChecklist(checklistId!),
    [checklistId]
  );

  const handleSend = async () => {
    setSending(true);
    setError('');
    setSendResult(null);
    try {
      const res = await apiClient.sendChecklistEmail(checklistId!);
      setSendResult(res.data.data.sent_to);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to send checklist');
    } finally {
      setSending(false);
    }
  };

  const startEdit = () => {
    const p = checklist.parsed || {};
    setEditItems(p.checklist_items && typeof p.checklist_items === 'object' ? { ...p.checklist_items } : {});
    setEditIssues(
      Array.isArray(p.issues)
        ? p.issues.map((i: any) => ({ item: i.item || '', note: i.note || '', price: i.price ?? '' }))
        : []
    );
    setEditBrand(checklist.brand || '');
    setEditModel(checklist.model || '');
    setEditSerial(checklist.serial || '');
    setEditing(true);
  };

  const handleSaveEdit = async () => {
    setSaving(true);
    setError('');
    try {
      await apiClient.updateChecklist(checklistId!, {
        checklist_items: editItems,
        issues: editIssues
          .filter((i) => i.item.trim())
          .map((i) => ({ item: i.item, note: i.note, price: i.price === '' ? null : i.price })),
        brand: editBrand,
        model: editModel,
        serial: editSerial,
      });
      setEditing(false);
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save changes');
    } finally {
      setSaving(false);
    }
  };

  const handleDelete = async () => {
    if (!window.confirm(`Delete checklist ${checklist.checklist_number}? This cannot be undone.`)) return;
    await apiClient.deleteChecklist(checklistId!);
    navigate('/checklists');
  };

  if (isLoading || !checklist) return <Layout><div>Loading...</div></Layout>;

  const p = checklist.parsed || {};
  const specEntries: [string, any][] = ([
    ['CPU', p.cpu], ['GPU', p.gpu], ['RAM', p.ram], ['Storage', p.storage], ['OS', p.os],
    ['Battery Health', p.battery_health], ['Battery Wear', p.battery_wear != null ? `${p.battery_wear}%` : null],
    ['Battery Cycles', p.battery_cycles], ['Battery Est. Runtime', p.battery_estimated_runtime],
    ['Battery Charge Remaining', p.battery_charge_remaining != null ? `${p.battery_charge_remaining}%` : null],
    ['BIOS', p.bios], ['TPM', p.tpm], ['Secure Boot', p.secure_boot],
    ['BitLocker', p.bitlocker], ['Antivirus', p.antivirus], ['MS Office', p.office],
    ['Charger', p.charger_watt],
  ] as [string, any][]).filter(([, v]) => v !== null && v !== undefined && v !== '');

  const checklistItems = p.checklist_items && typeof p.checklist_items === 'object' ? Object.entries(p.checklist_items) : [];
  const groupedItems = p.checklist_items && typeof p.checklist_items === 'object' ? groupChecklistItems(p.checklist_items) : [];
  const issues: any[] = Array.isArray(p.issues) ? p.issues : [];
  const storageDevices: any[] = Array.isArray(p.storage_devices) ? p.storage_devices : [];
  const ramModules: any[] = Array.isArray(p.ram_modules) ? p.ram_modules : [];

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <div className="flex flex-wrap items-center justify-between gap-3 mb-6">
          <div>
            <h1 className="text-2xl sm:text-3xl font-bold">Checklist {checklist.checklist_number}</h1>
            {checklist.created_by_name && <p className="text-xs text-gray-500">Added by {checklist.created_by_name}</p>}
          </div>
          <div className="flex flex-wrap gap-2 items-center">
            <PermissionGate resource="checklists" action="pdf" recordOwnerId={checklist.created_by}>
              <DocumentActions
                fetchPdf={() => apiClient.getChecklistPdf(checklistId!)}
                pdfUrl={`/api/v4/checklists/${checklistId}/pdf?token=${localStorage.getItem('auth_token') || ''}`}
                filename={formatPdfFilename(checklist.customer_name, checklist.checklist_number, checklist.stock_number)}
              />
            </PermissionGate>
            {!editing && (
              <PermissionGate resource="checklists" action="edit" recordOwnerId={checklist.created_by}>
                <Button type="button" variant="secondary" onClick={startEdit}>
                  Edit Checklist
                </Button>
              </PermissionGate>
            )}
            <PermissionGate resource="checklists" action="delete" recordOwnerId={checklist.created_by}>
              <Button type="button" variant="danger" onClick={handleDelete}>
                Delete
              </Button>
            </PermissionGate>
            <Button type="button" variant="secondary" onClick={() => navigate('/checklists')}>
              Back to Checklists
            </Button>
          </div>
        </div>

        {error && <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>}
        {sendResult && (
          <div className="mb-4 p-4 bg-green-100 border border-green-400 text-green-700 rounded">
            Sent to: {sendResult.join(', ')}
          </div>
        )}

        <div className="bg-white p-6 rounded-lg shadow mb-6">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-4">
            <div>
              <p className="text-sm text-gray-600">Customer</p>
              <p className="font-semibold">{checklist.customer_name || <span className="text-orange-600">Not linked to a job/customer yet</span>}</p>
            </div>
            <div>
              <p className="text-sm text-gray-600">Job #</p>
              <p className="font-semibold">
                {checklist.job_number ? (
                  <button className="text-primary hover:underline" onClick={() => navigate(`/jobs/${checklist.job_id}`)}>
                    {checklist.job_number}
                  </button>
                ) : '-'}
              </p>
            </div>
            {editing ? (
              <>
                <div className="grid grid-cols-2 gap-2">
                  <TextField titleCase label="Brand" value={editBrand} onChange={(e) => setEditBrand(e.target.value)} disabled={saving} />
                  <TextField titleCase label="Model" value={editModel} onChange={(e) => setEditModel(e.target.value)} disabled={saving} />
                </div>
                <TextField label="Serial" value={editSerial} onChange={(e) => setEditSerial(e.target.value)} disabled={saving} />
              </>
            ) : (
              <>
                <div>
                  <p className="text-sm text-gray-600">Device</p>
                  <p className="font-semibold">{checklist.brand} {checklist.model}</p>
                </div>
                <div>
                  <p className="text-sm text-gray-600">Serial</p>
                  <p className="font-semibold">{checklist.serial || '-'}</p>
                </div>
              </>
            )}
            <div>
              <p className="text-sm text-gray-600">Stock #</p>
              <p className="font-semibold">{checklist.stock_number || '-'}</p>
            </div>
            <div>
              <p className="text-sm text-gray-600">Received</p>
              <p className="font-semibold">{formatDate(checklist.created_at)}</p>
            </div>
          </div>

        </div>

        {specEntries.length > 0 && (
          <div className="bg-white p-6 rounded-lg shadow mb-6">
            <h2 className="text-lg font-bold mb-4">Hardware Specs</h2>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-x-8 gap-y-2 text-sm">
              {specEntries.map(([label, value]) => (
                <div key={label} className="flex justify-between border-b pb-1">
                  <span className="text-gray-600">{label}</span>
                  <span className="font-medium">{String(value)}</span>
                </div>
              ))}
            </div>
          </div>
        )}

        {storageDevices.length > 0 && (
          <div className="bg-white p-6 rounded-lg shadow mb-6">
            <h2 className="text-lg font-bold mb-4">Storage Devices</h2>
            <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="border-b-2 border-gray-300">
                <tr>
                  <th className="text-left py-2">Name</th>
                  <th className="text-left py-2">Type</th>
                  <th className="text-left py-2">Size</th>
                  <th className="text-left py-2">Health</th>
                </tr>
              </thead>
              <tbody>
                {storageDevices.map((d: any, idx: number) => (
                  <tr key={idx} className="border-b">
                    <td className="py-2">{d.name}</td>
                    <td className="py-2">{d.type}</td>
                    <td className="py-2">{d.size}</td>
                    <td className="py-2">{d.health}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            </div>
          </div>
        )}

        {ramModules.length > 0 && (
          <div className="bg-white p-6 rounded-lg shadow mb-6">
            <h2 className="text-lg font-bold mb-4">RAM Modules</h2>
            <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="border-b-2 border-gray-300">
                <tr>
                  <th className="text-left py-2">Bank</th>
                  <th className="text-left py-2">Size</th>
                  <th className="text-left py-2">Speed</th>
                  <th className="text-left py-2">Manufacturer</th>
                </tr>
              </thead>
              <tbody>
                {ramModules.map((m: any, idx: number) => (
                  <tr key={idx} className="border-b">
                    <td className="py-2">{m.bank ?? m.slot}</td>
                    <td className="py-2">{m.size}</td>
                    <td className="py-2">{m.speed ?? m.configuredSpeed}</td>
                    <td className="py-2">{m.manufacturer}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            </div>
          </div>
        )}

        {editing ? (
          <>
            <div className="bg-white p-6 rounded-lg shadow mb-6">
              <h2 className="text-lg font-bold mb-4">Edit Checklist Items</h2>
              <ChecklistItemsEditor values={editItems} onChange={setEditItems} disabled={saving} />
            </div>
            <div className="bg-white p-6 rounded-lg shadow mb-6">
              <h2 className="text-lg font-bold mb-4">Edit Issues Found</h2>
              <ChecklistIssuesEditor issues={editIssues} onChange={setEditIssues} disabled={saving} />
            </div>
            <div className="flex gap-3">
              <Button type="button" variant="primary" onClick={handleSaveEdit} disabled={saving}>
                {saving ? 'Saving...' : 'Save Changes'}
              </Button>
              <Button type="button" variant="secondary" onClick={() => setEditing(false)} disabled={saving}>
                Cancel
              </Button>
            </div>
          </>
        ) : (
          <>
            {groupedItems.length > 0 && (
              <div className="bg-white p-6 rounded-lg shadow mb-6">
                <h2 className="text-lg font-bold mb-4">Checklist Items</h2>
                {groupedItems.map((group) => (
                  <div key={group.title} className="mb-4 last:mb-0">
                    <h3 className="text-sm font-bold uppercase mb-2" style={{ color: group.color }}>
                      {group.title}
                    </h3>
                    <div className="space-y-1 text-sm">
                      {group.rows.map(([question, answer]) => (
                        <div key={question} className="flex justify-between border-b py-1">
                          <span>{question}</span>
                          <span className={`font-semibold ${answerColor(String(answer))}`}>{String(answer)}</span>
                        </div>
                      ))}
                    </div>
                  </div>
                ))}
              </div>
            )}

            {issues.length > 0 && (
              <div className="bg-white p-6 rounded-lg shadow mb-6">
                <h2 className="text-lg font-bold mb-4">Issues Found</h2>
                <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="border-b-2 border-gray-300">
                    <tr>
                      <th className="text-left py-2">Item</th>
                      <th className="text-left py-2">Note</th>
                      <th className="text-right py-2">Price</th>
                    </tr>
                  </thead>
                  <tbody>
                    {issues.map((issue: any, idx: number) => (
                      <tr key={idx} className="border-b">
                        <td className="py-2">{issue.item}</td>
                        <td className="py-2">{issue.note}</td>
                        <td className="py-2 text-right">{formatIssuePrice(issue.price)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
                </div>
              </div>
            )}

            {specEntries.length === 0 && checklistItems.length === 0 && (
              <div className="bg-white p-6 rounded-lg shadow mb-6 text-gray-600 text-sm">
                {checklist.notes || 'No hardware scan data yet — click "Edit Checklist" to fill it in manually.'}
              </div>
            )}

            <div className="flex gap-3">
              <Button type="button" variant="primary" onClick={handleSend} disabled={sending || !checklist.customer_id}>
                {sending ? 'Sending...' : 'Email Checklist'}
              </Button>
            </div>
          </>
        )}
      </div>
    </Layout>
  );
}
