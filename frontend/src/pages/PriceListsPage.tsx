import { useState } from 'react';
import { Layout } from '../components/Layout';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, toTitleCase } from '../lib/format';
import { CustomerCombobox } from '../components/CustomerCombobox';

export function PriceListsPage() {
  const { data: lists, isLoading: listsLoading, refetch: refetchLists } = useQuery<any[]>(() => apiClient.getPriceLists());
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [newListName, setNewListName] = useState('');
  const [creatingList, setCreatingList] = useState(false);
  const [renaming, setRenaming] = useState(false);
  const [renameValue, setRenameValue] = useState('');
  const [cloning, setCloning] = useState(false);

  const activeId = selectedId ?? lists?.[0]?.id ?? null;
  const activeList = (lists || []).find((l: any) => l.id === activeId);

  const { data: tree, isLoading: treeLoading, refetch: refetchTree } = useQuery<any[]>(
    () => (activeId ? apiClient.getPriceTree(activeId) : Promise.resolve({ data: [] })),
    [activeId],
    { skip: !activeId }
  );

  const { data: listCustomers, refetch: refetchListCustomers } = useQuery<any[]>(
    () => (activeId ? apiClient.getPriceListCustomers(activeId) : Promise.resolve({ data: [] })),
    [activeId],
    { skip: !activeId }
  );
  const { data: allCustomers } = useQuery<any[]>(() => apiClient.getCustomers({ per_page: 1000 }));

  const handleCreateList = async () => {
    if (!newListName.trim()) return;
    setCreatingList(true);
    try {
      const res = await apiClient.createPriceList({ name: toTitleCase(newListName.trim()) });
      setNewListName('');
      await refetchLists();
      setSelectedId(res.data.data.id);
    } finally {
      setCreatingList(false);
    }
  };

  const startRename = () => {
    setRenameValue(activeList?.name || '');
    setRenaming(true);
  };

  const handleRename = async () => {
    if (!activeId || !renameValue.trim()) return;
    await apiClient.renamePriceList(activeId, toTitleCase(renameValue.trim()));
    setRenaming(false);
    refetchLists();
  };

  const handleClone = async () => {
    if (!activeId) return;
    if (!window.confirm('Copy every device/category from the Default price list into this one?')) return;
    setCloning(true);
    try {
      await apiClient.clonePriceList(activeId);
      refetchTree();
    } finally {
      setCloning(false);
    }
  };

  const handleAddRoot = async () => {
    if (!activeId) return;
    await apiClient.createPriceTreeNode({ price_list_id: activeId, answer_label: 'New Device / Category' });
    refetchTree();
  };

  const handleAddCustomer = async (customerId: string) => {
    if (!activeId || !customerId) return;
    await apiClient.updateCustomer(customerId, { price_list_id: activeId });
    refetchListCustomers();
  };

  const handleRemoveCustomer = async (customerId: number) => {
    if (!activeId) return;
    await apiClient.updateCustomer(customerId, { price_list_id: null });
    refetchListCustomers();
  };

  return (
    <Layout>
      <div className="space-y-6">
        <h1 className="text-3xl font-bold">Price Lists</h1>
        <p className="text-sm text-gray-600 -mt-4">
          Interactive repair price estimator — edit the decision tree customers walk through in the client portal.
        </p>

        <div className="grid grid-cols-1 lg:grid-cols-4 gap-6">
          <div className="lg:col-span-1 bg-white p-4 rounded-lg shadow space-y-2">
            <h2 className="text-sm font-semibold text-gray-600 uppercase mb-2">Price Lists</h2>
            {listsLoading ? (
              <p className="text-sm text-gray-500">Loading...</p>
            ) : (
              (lists || []).map((l: any) => (
                <button
                  key={l.id}
                  onClick={() => setSelectedId(l.id)}
                  className={`w-full text-left px-3 py-2 rounded-md text-sm ${
                    activeId === l.id ? 'bg-primary text-white' : 'hover:bg-gray-100'
                  }`}
                >
                  {l.name} {!!l.is_default && <span className="text-xs opacity-70">(default)</span>}
                </button>
              ))
            )}
            <div className="border-t pt-2 mt-2">
              <input
                type="text"
                placeholder="New price list name..."
                value={newListName}
                onChange={(e) => setNewListName(e.target.value)}
                className="w-full px-2 py-1.5 border border-gray-300 rounded text-sm mb-2"
              />
              <button
                type="button"
                onClick={handleCreateList}
                disabled={creatingList || !newListName.trim()}
                className="w-full px-3 py-1.5 bg-gray-100 text-gray-700 text-sm font-medium rounded-md hover:bg-gray-200 disabled:opacity-50"
              >
                + New Price List
              </button>
            </div>
          </div>

          <div className="lg:col-span-3 space-y-6">
            <div className="bg-white p-6 rounded-lg shadow">
              {!activeId ? (
                <p className="text-gray-500 text-sm">Create a price list to get started.</p>
              ) : (
                <>
                  <div className="flex items-center justify-between gap-3 mb-4">
                    {renaming ? (
                      <div className="flex items-center gap-2 flex-1">
                        <input
                          type="text"
                          value={renameValue}
                          onChange={(e) => setRenameValue(e.target.value)}
                          className="px-2 py-1 border border-gray-300 rounded text-sm flex-1"
                          autoFocus
                        />
                        <button type="button" onClick={handleRename} className="text-xs text-primary font-medium hover:underline">Save</button>
                        <button type="button" onClick={() => setRenaming(false)} className="text-xs text-gray-500 hover:underline">Cancel</button>
                      </div>
                    ) : (
                      <h2 className="text-lg font-semibold flex items-center gap-2">
                        {activeList?.name}
                        {!activeList?.is_default && (
                          <button type="button" onClick={startRename} className="text-xs text-gray-500 hover:underline font-normal">Rename</button>
                        )}
                      </h2>
                    )}
                    {!activeList?.is_default && (
                      <button
                        type="button"
                        onClick={handleClone}
                        disabled={cloning}
                        className="px-3 py-1.5 bg-gray-100 text-gray-700 text-xs font-medium rounded-md hover:bg-gray-200 disabled:opacity-50 shrink-0"
                      >
                        {cloning ? 'Cloning...' : 'Clone from Default'}
                      </button>
                    )}
                  </div>

                  {treeLoading ? (
                    <p className="text-gray-500 text-sm">Loading tree...</p>
                  ) : (
                    <div className="space-y-2">
                      {(tree || []).length === 0 && <p className="text-gray-500 text-sm mb-3">No devices/categories yet.</p>}
                      {(tree || []).map((node: any) => (
                        <TreeNode key={node.id} node={node} priceListId={activeId} onRefresh={refetchTree} depth={0} />
                      ))}
                      <button
                        type="button"
                        onClick={handleAddRoot}
                        className="mt-3 px-3 py-1.5 bg-primary text-white text-sm font-medium rounded-md hover:bg-blue-700"
                      >
                        + Add Device / Category
                      </button>
                    </div>
                  )}
                </>
              )}
            </div>

            {activeId && (
              <div className="bg-white p-6 rounded-lg shadow">
                <h2 className="text-sm font-semibold text-gray-600 uppercase mb-3">Customers On This Price List</h2>
                <div className="space-y-2 mb-4">
                  {(listCustomers || []).length === 0 && (
                    <p className="text-sm text-gray-500">No customers assigned{activeList?.is_default ? ' (every customer without an override uses this list)' : ''}.</p>
                  )}
                  {(listCustomers || []).map((c: any) => (
                    <div key={c.id} className="flex items-center justify-between text-sm bg-gray-50 p-2 rounded">
                      <span>{c.name} {c.phone && <span className="text-gray-500">({c.phone})</span>}</span>
                      {!activeList?.is_default && (
                        <button type="button" onClick={() => handleRemoveCustomer(c.id)} className="text-xs text-red-600 hover:underline">
                          Remove
                        </button>
                      )}
                    </div>
                  ))}
                </div>
                {!activeList?.is_default && (
                  <CustomerCombobox
                    customers={allCustomers || []}
                    value=""
                    onChange={handleAddCustomer}
                    label="Add a customer to this price list"
                  />
                )}
              </div>
            )}
          </div>
        </div>
      </div>
    </Layout>
  );
}

const EMPTY_NODE_FORM = {
  answer_label: '',
  question_label: '',
  is_outcome: false,
  price_min: '',
  price_max: '',
  confidence_percent: '',
  notes: '',
};

function NodeForm({
  initial,
  onSave,
  onCancel,
  saving,
}: {
  initial: typeof EMPTY_NODE_FORM;
  onSave: (form: typeof EMPTY_NODE_FORM) => void;
  onCancel: () => void;
  saving: boolean;
}) {
  const [form, setForm] = useState(initial);

  return (
    <div className="bg-gray-50 border border-gray-200 rounded-md p-3 space-y-2 my-1">
      <input
        type="text"
        placeholder="Label (device name, fault, or answer text)..."
        value={form.answer_label}
        onChange={(e) => setForm({ ...form, answer_label: e.target.value })}
        onBlur={(e) => setForm((f) => ({ ...f, answer_label: toTitleCase(e.target.value) }))}
        className="w-full px-2 py-1.5 border border-gray-300 rounded text-sm"
      />
      <label className="flex items-center gap-2 text-sm text-gray-700">
        <input
          type="checkbox"
          checked={form.is_outcome}
          onChange={(e) => setForm({ ...form, is_outcome: e.target.checked })}
        />
        This is a final price (outcome), not a further question
      </label>

      {form.is_outcome ? (
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
          <input
            type="number"
            onWheel={(e) => e.currentTarget.blur()}
            placeholder="Price Min (R)"
            value={form.price_min}
            onChange={(e) => setForm({ ...form, price_min: e.target.value })}
            className="px-2 py-1.5 border border-gray-300 rounded text-sm"
          />
          <input
            type="number"
            onWheel={(e) => e.currentTarget.blur()}
            placeholder="Price Max (R)"
            value={form.price_max}
            onChange={(e) => setForm({ ...form, price_max: e.target.value })}
            className="px-2 py-1.5 border border-gray-300 rounded text-sm"
          />
          <input
            type="number"
            onWheel={(e) => e.currentTarget.blur()}
            placeholder="Confidence %"
            value={form.confidence_percent}
            onChange={(e) => setForm({ ...form, confidence_percent: e.target.value })}
            className="px-2 py-1.5 border border-gray-300 rounded text-sm"
          />
          <textarea
            placeholder="Notes (e.g. part included/excluded)..."
            value={form.notes}
            onChange={(e) => setForm({ ...form, notes: e.target.value })}
            onBlur={(e) => setForm((f) => ({ ...f, notes: toTitleCase(e.target.value) }))}
            rows={2}
            className="sm:col-span-3 px-2 py-1.5 border border-gray-300 rounded text-sm"
          />
        </div>
      ) : (
        <input
          type="text"
          placeholder="Next question to ask (e.g. 'What's the fault or issue?')..."
          value={form.question_label}
          onChange={(e) => setForm({ ...form, question_label: e.target.value })}
          onBlur={(e) => setForm((f) => ({ ...f, question_label: toTitleCase(e.target.value) }))}
          className="w-full px-2 py-1.5 border border-gray-300 rounded text-sm"
        />
      )}

      <div className="flex gap-2">
        <button
          type="button"
          onClick={() => onSave(form)}
          disabled={saving || !form.answer_label.trim()}
          className="px-3 py-1.5 bg-primary text-white text-sm font-medium rounded-md hover:bg-blue-700 disabled:opacity-50"
        >
          {saving ? 'Saving...' : 'Save'}
        </button>
        <button
          type="button"
          onClick={onCancel}
          className="px-3 py-1.5 bg-gray-200 text-gray-700 text-sm font-medium rounded-md hover:bg-gray-300"
        >
          Cancel
        </button>
      </div>
    </div>
  );
}

function TreeNode({
  node,
  priceListId,
  onRefresh,
  depth,
}: {
  node: any;
  priceListId: number;
  onRefresh: () => void;
  depth: number;
}) {
  const [expanded, setExpanded] = useState(depth < 1);
  const [editing, setEditing] = useState(false);
  const [addingChild, setAddingChild] = useState(false);
  const [saving, setSaving] = useState(false);

  const nodeAsForm = () => ({
    answer_label: node.answer_label || '',
    question_label: node.question_label || '',
    is_outcome: !!node.is_outcome,
    price_min: node.price_min ?? '',
    price_max: node.price_max ?? '',
    confidence_percent: node.confidence_percent ?? '',
    notes: node.notes || '',
  });

  const handleSaveEdit = async (form: typeof EMPTY_NODE_FORM) => {
    setSaving(true);
    try {
      await apiClient.updatePriceTreeNode(node.id, form);
      setEditing(false);
      onRefresh();
    } finally {
      setSaving(false);
    }
  };

  const handleAddChild = async (form: typeof EMPTY_NODE_FORM) => {
    setSaving(true);
    try {
      await apiClient.createPriceTreeNode({ ...form, price_list_id: priceListId, parent_id: node.id });
      setAddingChild(false);
      setExpanded(true);
      onRefresh();
    } finally {
      setSaving(false);
    }
  };

  const handleDelete = async () => {
    if (!window.confirm(`Delete "${node.answer_label}" and everything under it?`)) return;
    await apiClient.deletePriceTreeNode(node.id);
    onRefresh();
  };

  return (
    <div className={depth > 0 ? 'ml-5 border-l-2 border-gray-200 pl-3 mt-1' : 'mt-1'}>
      {editing ? (
        <NodeForm initial={nodeAsForm()} onSave={handleSaveEdit} onCancel={() => setEditing(false)} saving={saving} />
      ) : (
        <div className="flex items-center justify-between py-1">
          <div className="flex items-center gap-2 text-sm">
            {node.children?.length > 0 && (
              <button type="button" onClick={() => setExpanded(!expanded)} className="text-gray-400 w-4">
                {expanded ? '▼' : '▶'}
              </button>
            )}
            <span className="font-semibold">{node.answer_label}</span>
            {node.is_outcome ? (
              <span className="text-green-700">
                — {formatCurrency(node.price_min)}–{formatCurrency(node.price_max)}
                {node.confidence_percent != null && <span className="text-gray-500"> ({node.confidence_percent}% confidence)</span>}
                {node.notes && <span className="text-gray-500 italic"> · {node.notes}</span>}
              </span>
            ) : (
              node.question_label && <span className="text-gray-500 italic">asks: "{node.question_label}"</span>
            )}
          </div>
          <div className="flex gap-2 shrink-0">
            <button type="button" onClick={() => setEditing(true)} className="text-xs text-gray-600 hover:underline">
              Edit
            </button>
            {!node.is_outcome && (
              <button type="button" onClick={() => setAddingChild(true)} className="text-xs text-primary hover:underline">
                + Add Child
              </button>
            )}
            <button type="button" onClick={handleDelete} className="text-xs text-red-600 hover:underline">
              Delete
            </button>
          </div>
        </div>
      )}

      {addingChild && (
        <div className="ml-5">
          <NodeForm initial={EMPTY_NODE_FORM} onSave={handleAddChild} onCancel={() => setAddingChild(false)} saving={saving} />
        </div>
      )}

      {expanded &&
        (node.children || []).map((child: any) => (
          <TreeNode key={child.id} node={child} priceListId={priceListId} onRefresh={onRefresh} depth={depth + 1} />
        ))}
    </div>
  );
}
