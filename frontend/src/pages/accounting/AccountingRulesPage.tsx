import { useState } from 'react';
import { Layout } from '../../components/Layout';
import { Button, TextField, SelectField } from '../../components/FormFields';
import { SplitEditor } from '../../components/SplitEditor';
import { useQuery } from '../../hooks/useQuery';
import { apiClient } from '../../lib/api';
import { toTitleCase } from '../../lib/format';

const MATCH_TYPES = [
  { value: 'description_contains', label: 'Description contains' },
  { value: 'exact_description', label: 'Description is exactly' },
  { value: 'bank_category_equals', label: "Bank's category equals" },
  { value: 'bank_parent_category_equals', label: "Bank's parent category equals" },
];

const EMPTY_RULE = { match_type: 'description_contains', match_value: '', category_id: '', business_percent: '', explanation_template: '', priority: '0' };
const EMPTY_CATEGORY = { name: '', parent_id: '', business_personal: 'business', default_business_percent: '' };

export function AccountingRulesPage() {
  const { data: categories, refetch: refetchCategories } = useQuery<any[]>(() => apiClient.getAccountingCategories(), []);
  const { data: rules, refetch: refetchRules } = useQuery<any[]>(() => apiClient.getAccountingRules(), []);

  const [newRule, setNewRule] = useState<any>(EMPTY_RULE);
  const [showNewRule, setShowNewRule] = useState(false);
  const [reapplyResult, setReapplyResult] = useState<Record<number, string>>({});

  const [newCategory, setNewCategory] = useState<any>(EMPTY_CATEGORY);
  const [showNewCategory, setShowNewCategory] = useState(false);
  const [editingCategoryId, setEditingCategoryId] = useState<number | null>(null);
  const [editCategoryValues, setEditCategoryValues] = useState<any>(null);

  const categoryOptions = (categories || []).map((c: any) => (
    <option key={c.id} value={c.id}>{c.parent_id ? `  ${c.name}` : c.name}</option>
  ));
  const categoryById = new Map((categories || []).map((c: any) => [c.id, c]));

  const createRule = async () => {
    if (!newRule.match_value.trim()) return;
    await apiClient.createAccountingRule({
      match_type: newRule.match_type,
      match_value: newRule.match_value.trim(),
      category_id: newRule.category_id ? Number(newRule.category_id) : null,
      business_percent: newRule.business_percent === '' ? null : Number(newRule.business_percent),
      explanation_template: newRule.explanation_template || null,
      priority: Number(newRule.priority) || 0,
    });
    setNewRule(EMPTY_RULE);
    setShowNewRule(false);
    refetchRules();
  };

  const toggleRuleActive = async (rule: any) => {
    await apiClient.updateAccountingRule(rule.id, { active: rule.active ? 0 : 1 });
    refetchRules();
  };

  const deleteRule = async (rule: any) => {
    if (!window.confirm(`Delete rule "${rule.match_value}"?`)) return;
    await apiClient.deleteAccountingRule(rule.id);
    refetchRules();
  };

  const reapplyRule = async (rule: any) => {
    const res = await apiClient.reapplyAccountingRule(rule.id);
    setReapplyResult((r) => ({ ...r, [rule.id]: res.data.data.transactions_updated }));
  };

  const createCategory = async () => {
    if (!newCategory.name.trim()) return;
    await apiClient.createAccountingCategory({
      name: toTitleCase(newCategory.name.trim()),
      parent_id: newCategory.parent_id ? Number(newCategory.parent_id) : null,
      business_personal: newCategory.business_personal,
      default_business_percent: newCategory.default_business_percent === '' ? null : Number(newCategory.default_business_percent),
    });
    setNewCategory(EMPTY_CATEGORY);
    setShowNewCategory(false);
    refetchCategories();
  };

  const startEditCategory = (c: any) => {
    setEditingCategoryId(c.id);
    setEditCategoryValues({ name: c.name, default_business_percent: c.default_business_percent });
  };

  const saveEditCategory = async (id: number) => {
    await apiClient.updateAccountingCategory(id, { ...editCategoryValues, name: toTitleCase(editCategoryValues.name) });
    setEditingCategoryId(null);
    refetchCategories();
  };

  return (
    <Layout>
      <div className="max-w-5xl mx-auto space-y-6">
        <h1 className="text-2xl sm:text-3xl font-bold">Rules & Categories</h1>

        {/* ── Rules ─────────────────────────────────────────── */}
        <div className="bg-white p-4 rounded-lg shadow">
          <div className="flex items-center justify-between mb-3">
            <h2 className="text-lg font-semibold text-primary">Rules</h2>
            <Button type="button" variant="primary" className="text-sm" onClick={() => setShowNewRule(!showNewRule)}>
              {showNewRule ? 'Cancel' : '+ New Rule'}
            </Button>
          </div>
          <p className="text-sm text-gray-500 mb-3">
            Rules run automatically on every future import, and can be run on-demand from the Accounting home page.
            A manual correction on a transaction always takes priority over a rule.
          </p>

          {showNewRule && (
            <div className="border border-gray-200 rounded-lg p-3 mb-4 grid grid-cols-1 sm:grid-cols-2 gap-x-4">
              <SelectField label="When" value={newRule.match_type} onChange={(e) => setNewRule((r: any) => ({ ...r, match_type: e.target.value }))}>
                {MATCH_TYPES.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
              </SelectField>
              <TextField label="Value" value={newRule.match_value} onChange={(e) => setNewRule((r: any) => ({ ...r, match_value: e.target.value }))} placeholder="e.g. BURN COMPUTERS LOAN" />
              <SelectField label="Set category to" value={newRule.category_id} onChange={(e) => setNewRule((r: any) => ({ ...r, category_id: e.target.value }))}>
                <option value="">(don't change category)</option>
                {categoryOptions}
              </SelectField>
              <TextField label="Business % (blank = category default)" type="number" min={0} max={100} value={newRule.business_percent} onChange={(e) => setNewRule((r: any) => ({ ...r, business_percent: e.target.value }))} />
              <TextField label="Explanation template" value={newRule.explanation_template} onChange={(e) => setNewRule((r: any) => ({ ...r, explanation_template: e.target.value }))} />
              <TextField label="Priority (higher wins ties)" type="number" value={newRule.priority} onChange={(e) => setNewRule((r: any) => ({ ...r, priority: e.target.value }))} />
              <div className="sm:col-span-2">
                <Button type="button" variant="primary" onClick={createRule}>Save Rule</Button>
              </div>
            </div>
          )}

          {!rules || rules.length === 0 ? (
            <p className="text-sm text-gray-500 py-4">No rules yet. Create one from a transaction ("+ Rule" button) or here.</p>
          ) : (
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b text-left text-gray-600">
                  <th className="p-2">Match</th>
                  <th className="p-2">Category</th>
                  <th className="p-2">Split</th>
                  <th className="p-2">Active</th>
                  <th className="p-2"></th>
                </tr>
              </thead>
              <tbody>
                {rules.map((rule: any) => (
                  <tr key={rule.id} className="border-b last:border-0">
                    <td className="p-2">
                      <span className="text-gray-500">{MATCH_TYPES.find((m) => m.value === rule.match_type)?.label}</span>{' '}
                      <span className="font-medium">"{rule.match_value}"</span>
                    </td>
                    <td className="p-2">{rule.category_name || '-'}</td>
                    <td className="p-2 text-gray-500">{rule.business_percent !== null ? `${rule.business_percent}% Biz` : 'category default'}</td>
                    <td className="p-2">
                      <input type="checkbox" checked={!!rule.active} onChange={() => toggleRuleActive(rule)} />
                    </td>
                    <td className="p-2 whitespace-nowrap">
                      <button type="button" onClick={() => reapplyRule(rule)} className="text-xs text-primary hover:underline mr-3">
                        Reapply{reapplyResult[rule.id] !== undefined ? ` (${reapplyResult[rule.id]} updated)` : ''}
                      </button>
                      <button type="button" onClick={() => deleteRule(rule)} className="text-xs text-danger hover:underline">Delete</button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>

        {/* ── Categories ────────────────────────────────────── */}
        <div className="bg-white p-4 rounded-lg shadow">
          <div className="flex items-center justify-between mb-3">
            <h2 className="text-lg font-semibold text-primary">Categories</h2>
            <Button type="button" variant="primary" className="text-sm" onClick={() => setShowNewCategory(!showNewCategory)}>
              {showNewCategory ? 'Cancel' : '+ New Category'}
            </Button>
          </div>

          {showNewCategory && (
            <div className="border border-gray-200 rounded-lg p-3 mb-4 grid grid-cols-1 sm:grid-cols-2 gap-x-4">
              <TextField label="Name" value={newCategory.name} onChange={(e) => setNewCategory((c: any) => ({ ...c, name: e.target.value }))} />
              <SelectField label="Parent (blank = top-level group)" value={newCategory.parent_id} onChange={(e) => setNewCategory((c: any) => ({ ...c, parent_id: e.target.value }))}>
                <option value="">(none)</option>
                {(categories || []).filter((c: any) => !c.parent_id).map((c: any) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </SelectField>
              <SelectField label="Type" value={newCategory.business_personal} onChange={(e) => setNewCategory((c: any) => ({ ...c, business_personal: e.target.value }))}>
                <option value="business">Business</option>
                <option value="personal">Personal</option>
                <option value="transfer">Transfer</option>
              </SelectField>
              <TextField label="Default Business % (blank = not split)" type="number" min={0} max={100} value={newCategory.default_business_percent} onChange={(e) => setNewCategory((c: any) => ({ ...c, default_business_percent: e.target.value }))} />
              <div className="sm:col-span-2">
                <Button type="button" variant="primary" onClick={createCategory}>Save Category</Button>
              </div>
            </div>
          )}

          <table className="w-full text-sm">
            <thead>
              <tr className="border-b text-left text-gray-600">
                <th className="p-2">Name</th>
                <th className="p-2">Type</th>
                <th className="p-2">Tax</th>
                <th className="p-2">Default Split</th>
                <th className="p-2"></th>
              </tr>
            </thead>
            <tbody>
              {(categories || []).map((c: any) => (
                <tr key={c.id} className="border-b last:border-0">
                  <td className={`p-2 ${!c.parent_id ? 'font-semibold' : 'pl-6'}`}>
                    {editingCategoryId === c.id ? (
                      <input className="px-2 py-1 border border-gray-300 rounded text-sm" value={editCategoryValues.name} onChange={(e) => setEditCategoryValues((v: any) => ({ ...v, name: e.target.value }))} />
                    ) : c.name}
                  </td>
                  <td className="p-2 text-gray-500 capitalize">{c.business_personal}</td>
                  <td className="p-2 text-gray-500 text-xs">{c.tax_category || '-'}</td>
                  <td className="p-2">
                    {editingCategoryId === c.id ? (
                      <SplitEditor
                        value={editCategoryValues.default_business_percent}
                        onChange={(v) => setEditCategoryValues((val: any) => ({ ...val, default_business_percent: v }))}
                        inheritedPercent={c.business_personal === 'personal' ? 0 : 100}
                      />
                    ) : c.default_business_percent !== null ? `${c.default_business_percent}% Biz` : '-'}
                  </td>
                  <td className="p-2 whitespace-nowrap">
                    {editingCategoryId === c.id ? (
                      <>
                        <button type="button" onClick={() => saveEditCategory(c.id)} className="text-xs text-primary hover:underline mr-3">Save</button>
                        <button type="button" onClick={() => setEditingCategoryId(null)} className="text-xs text-gray-500 hover:underline">Cancel</button>
                      </>
                    ) : (
                      <button type="button" onClick={() => startEditCategory(c)} className="text-xs text-primary hover:underline">Edit</button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </Layout>
  );
}
