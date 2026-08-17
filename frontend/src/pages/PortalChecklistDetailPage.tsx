import { useParams, useNavigate } from 'react-router-dom';
import { PortalLayout } from '../components/PortalLayout';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatDate, formatIssuePrice } from '../lib/format';
import { groupChecklistItems } from '../lib/checklistGroups';

function answerColor(answer: string) {
  const a = (answer || '').toLowerCase();
  if (a.includes('pass')) return 'text-green-700';
  if (a.includes('fail')) return 'text-red-700';
  return 'text-gray-600';
}

export function PortalChecklistDetailPage() {
  const { checklistId } = useParams<{ checklistId: string }>();
  const navigate = useNavigate();

  const { data: checklist, isLoading, error: checklistError, refetch } = useQuery<any>(
    () => apiClient.getPortalChecklist(checklistId!),
    [checklistId]
  );

  if (isLoading) return <PortalLayout><div>Loading...</div></PortalLayout>;
  if (!checklist) {
    return (
      <PortalLayout>
        <div className="max-w-4xl mx-auto">
          <button
            type="button"
            onClick={() => navigate('/portal/checklists')}
            className="px-4 py-2 bg-gray-100 text-gray-700 text-sm font-medium rounded-md hover:bg-gray-200 mb-4"
          >
            Back to Checklists
          </button>
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded text-sm">
            {checklistError || 'Could not load this checklist.'}
            <button type="button" onClick={refetch} className="ml-2 underline font-semibold">Retry</button>
          </div>
        </div>
      </PortalLayout>
    );
  }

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

  const groupedItems = p.checklist_items && typeof p.checklist_items === 'object' ? groupChecklistItems(p.checklist_items) : [];
  const issues: any[] = Array.isArray(p.issues) ? p.issues : [];
  const storageDevices: any[] = Array.isArray(p.storage_devices) ? p.storage_devices : [];
  const ramModules: any[] = Array.isArray(p.ram_modules) ? p.ram_modules : [];

  return (
    <PortalLayout>
      <div className="max-w-4xl mx-auto">
        <div className="flex flex-wrap items-center justify-between gap-3 mb-6">
          <h1 className="text-2xl sm:text-3xl font-bold">Checklist {checklist.checklist_number}</h1>
          <button
            type="button"
            onClick={() => navigate('/portal/checklists')}
            className="px-4 py-2 bg-gray-100 text-gray-700 text-sm font-medium rounded-md hover:bg-gray-200"
          >
            Back to Checklists
          </button>
        </div>

        <div className="bg-white p-6 rounded-lg shadow mb-6">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <p className="text-sm text-gray-600">Device</p>
              <p className="font-semibold uppercase">{checklist.brand} {checklist.model}</p>
            </div>
            <div>
              <p className="text-sm text-gray-600">Serial</p>
              <p className="font-semibold uppercase">{checklist.serial || '-'}</p>
            </div>
            <div>
              <p className="text-sm text-gray-600">Stock Code</p>
              <p className="font-semibold uppercase">{checklist.stock_number || '-'}</p>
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
                  <span className="font-semibold">{String(value)}</span>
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
            <h2 className="text-lg font-bold mb-1">Rough Estimated Quotes</h2>
            <p className="text-xs text-gray-500 mb-4">
              What was found during the checklist and a rough cost to fix it — the actual quote may differ once the repair is assessed in person.
            </p>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="border-b-2 border-gray-300">
                  <tr>
                    <th className="text-left py-2">Item</th>
                    <th className="text-left py-2">What's Wrong</th>
                    <th className="text-right py-2">Rough Estimate</th>
                  </tr>
                </thead>
                <tbody>
                  {issues.map((issue: any, idx: number) => (
                    <tr key={idx} className="border-b">
                      <td className="py-2 font-medium">{issue.customer_label || issue.item}</td>
                      <td className="py-2 text-gray-600">{issue.customer_label ? '' : issue.note}</td>
                      <td className="py-2 text-right font-semibold text-teal-700">
                        {issue.customer_label && (issue.price === null || issue.price === '')
                          ? 'Not Economical to Fix (As-Is)'
                          : formatIssuePrice(issue.price)}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        )}

        {specEntries.length === 0 && groupedItems.length === 0 && issues.length === 0 && (
          <div className="bg-white p-6 rounded-lg shadow mb-6 text-gray-600 text-sm">
            {checklist.notes || 'No hardware scan data on this checklist.'}
          </div>
        )}
      </div>
    </PortalLayout>
  );
}
