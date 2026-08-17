import { useState, useEffect, useCallback } from 'react';
import { Layout } from '../../components/Layout';
import { Button } from '../../components/FormFields';
import { SplitEditor } from '../../components/SplitEditor';
import { useQuery } from '../../hooks/useQuery';
import { apiClient } from '../../lib/api';
import { formatCurrency, formatDate, toTitleCase } from '../../lib/format';

const SOURCE_BADGE: Record<string, string> = {
  unclassified: 'bg-gray-100 text-gray-600',
  rule: 'bg-blue-100 text-blue-700',
  manual: 'bg-green-100 text-green-700',
};

// A raw description is often too specific to reuse as a rule pattern -- FNB card
// transactions especially carry a "  485442*4001  01 AUG"-style card+date suffix that's
// unique to that one row, so using the full text verbatim as a description_contains
// pattern would never match any other transaction (confirmed as a real bug: a rule
// created from one transaction failed to match 4 other genuinely-similar ones because
// their raw descriptions differed only in date). Strip that known suffix shape, and any
// trailing long digit/reference sequence, to suggest a pattern likely to generalize --
// still just a suggestion, the user can edit or accept it via the prompt.
function suggestRulePattern(description: string): string {
  let s = description
    .replace(/\s+\d{6}\*\d{4}\s+\d{1,2}\s+[A-Z]{3}$/i, '') // card ref + date, e.g. " 485442*4001  01 AUG"
    .replace(/\s*\(\S+\)\s*$/, '') // trailing parenthetical reference, e.g. " (KTX26114360)"
    .replace(/\s+\d{5,}$/, '') // trailing long digit reference with no parens
    .trim();
  return s || description.trim();
}

export function AccountingTransactionsPage() {
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [categoryFilter, setCategoryFilter] = useState('');
  const [needsReviewOnly, setNeedsReviewOnly] = useState(false);
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);

  const [rows, setRows] = useState<any[]>([]);
  const [pagination, setPagination] = useState<{ total: number; total_pages: number } | null>(null);
  const [loading, setLoading] = useState(true);
  const [selected, setSelected] = useState<Set<number>>(new Set());
  const [savingId, setSavingId] = useState<number | null>(null);

  const { data: categories } = useQuery<any[]>(() => apiClient.getAccountingCategories(), []);
  const categoryById = new Map((categories || []).map((c: any) => [c.id, c]));

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const res = await apiClient.getAccountingTransactions({
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        category_id: categoryFilter || undefined,
        needs_review: needsReviewOnly ? '1' : undefined,
        q: search || undefined,
        page,
        per_page: 100,
      });
      setRows(res.data.data);
      setPagination(res.data.pagination);
    } finally {
      setLoading(false);
    }
  }, [dateFrom, dateTo, categoryFilter, needsReviewOnly, search, page]);

  useEffect(() => { load(); }, [load]);
  useEffect(() => { setPage(1); }, [dateFrom, dateTo, categoryFilter, needsReviewOnly, search]);

  const patchRow = async (id: number, data: any) => {
    setSavingId(id);
    try {
      const res = await apiClient.updateAccountingTransaction(id, data);
      // Reload from the server rather than merging `data` into local state -- the PATCH
      // body uses `category_id` but the row object (from the list endpoint) has
      // `burn_category_id`, and a naive merge left the category dropdown showing stale
      // "Uncategorized" even though the save succeeded server-side (confirmed via screenshot:
      // split/source updated correctly since those field names do match, category didn't).
      // The backend has no single-row-by-id filter, so reload the current page/filters.
      await load();
      return res.data.data;
    } finally {
      setSavingId(null);
    }
  };

  const handleCategoryChange = async (row: any, categoryId: string) => {
    const cat = categoryById.get(Number(categoryId));
    const base = {
      category_id: categoryId ? Number(categoryId) : null,
      business_personal: cat ? cat.business_personal : undefined,
      business_percent: null, // reset to inherit the new category's default
    };

    // Clearing the category back to "Uncategorized" -- nothing to offer a rule for.
    if (!categoryId) { patchRow(row.id, base); return; }

    const applyToAll = window.confirm(
      `Apply "${cat?.name}" to just this transaction, or to all transactions with a similar description (existing and future) too?\n\n` +
      `OK = All similar\n` +
      `Cancel = Just this one`
    );
    if (!applyToAll) { patchRow(row.id, base); return; }

    // Raw descriptions are often too specific to reuse verbatim (card/date suffixes unique
    // to this one row) -- suggest a cleaned-up pattern but let the user see/edit it, since a
    // silently-wrong guess here would either match nothing or match too much.
    const suggested = suggestRulePattern(row.description);
    const pattern = window.prompt(
      `Match future and existing transactions whose description contains:`,
      suggested
    );
    if (pattern === null) return; // cancelled the prompt -- abandon, don't save even the single-row change
    if (!pattern.trim()) { patchRow(row.id, base); return; }

    const result = await patchRow(row.id, { ...base, create_rule: true, rule_match_value: pattern.trim() });
    if (result && result.applied_to_existing > 0) {
      alert(`Also applied "${cat?.name}" to ${result.applied_to_existing} other existing transaction(s) matching "${pattern.trim()}".`);
    }
  };

  const toggleSelect = (id: number) => {
    setSelected((s) => {
      const next = new Set(s);
      if (next.has(id)) next.delete(id); else next.add(id);
      return next;
    });
  };

  const [bulkCategoryId, setBulkCategoryId] = useState('');
  const applyBulk = async () => {
    if (!bulkCategoryId || selected.size === 0) return;
    const cat = categoryById.get(Number(bulkCategoryId));
    await apiClient.bulkClassifyAccountingTransactions(Array.from(selected), {
      category_id: Number(bulkCategoryId),
      business_personal: cat ? cat.business_personal : undefined,
    });
    setSelected(new Set());
    setBulkCategoryId('');
    load();
  };

  const categoryOptions = (categories || []).map((c: any) => (
    <option key={c.id} value={c.id}>{c.parent_id ? `  ${c.name}` : c.name}</option>
  ));

  return (
    <Layout>
      <div className="space-y-4">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Transactions</h1>
          {pagination && <p className="text-sm text-gray-500">{pagination.total} total</p>}
        </div>

        <div className="bg-white p-4 rounded-lg shadow flex flex-wrap items-end gap-3">
          <div>
            <label className="block text-xs font-medium text-gray-600 mb-1">From</label>
            <input type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} className="px-2 py-1.5 border border-gray-300 rounded text-sm" />
          </div>
          <div>
            <label className="block text-xs font-medium text-gray-600 mb-1">To</label>
            <input type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} className="px-2 py-1.5 border border-gray-300 rounded text-sm" />
          </div>
          <div>
            <label className="block text-xs font-medium text-gray-600 mb-1">Category</label>
            <select value={categoryFilter} onChange={(e) => setCategoryFilter(e.target.value)} className="px-2 py-1.5 border border-gray-300 rounded text-sm">
              <option value="">All</option>
              {categoryOptions}
            </select>
          </div>
          <label className="flex items-center gap-1.5 text-sm text-gray-700 pb-1.5">
            <input type="checkbox" checked={needsReviewOnly} onChange={(e) => setNeedsReviewOnly(e.target.checked)} />
            Needs review only
          </label>
          <input
            type="text"
            placeholder="Search description..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="px-3 py-1.5 border border-gray-300 rounded text-sm flex-1 min-w-[180px]"
          />
        </div>

        {selected.size > 0 && (
          <div className="bg-blue-50 border border-blue-200 p-3 rounded-lg flex flex-wrap items-center gap-3">
            <span className="text-sm font-medium">{selected.size} selected</span>
            <select value={bulkCategoryId} onChange={(e) => setBulkCategoryId(e.target.value)} className="px-2 py-1.5 border border-gray-300 rounded text-sm">
              <option value="">Choose category...</option>
              {categoryOptions}
            </select>
            <Button type="button" variant="primary" className="text-xs px-3 py-1.5" onClick={applyBulk} disabled={!bulkCategoryId}>
              Apply to Selected
            </Button>
            <Button type="button" variant="secondary" className="text-xs px-3 py-1.5" onClick={() => setSelected(new Set())}>
              Clear
            </Button>
          </div>
        )}

        <div className="bg-white rounded-lg shadow overflow-x-auto">
          {loading ? (
            <div className="text-center py-12 text-gray-600">Loading...</div>
          ) : rows.length === 0 ? (
            <div className="text-center py-12 text-gray-600">No transactions match these filters.</div>
          ) : (
            <table className="w-full text-sm min-w-[1100px]">
              <thead>
                <tr className="border-b text-left text-gray-600">
                  <th className="p-2 w-8"></th>
                  <th className="p-2">Date</th>
                  <th className="p-2">Description</th>
                  <th className="p-2">Account</th>
                  <th className="p-2 text-right">Amount</th>
                  <th className="p-2 w-48">Category</th>
                  <th className="p-2 w-40">Split</th>
                  <th className="p-2 w-48">Explanation</th>
                  <th className="p-2">Source</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((row: any) => {
                  const cat = categoryById.get(row.burn_category_id);
                  return (
                    <tr key={row.id} className={`border-b last:border-0 ${savingId === row.id ? 'opacity-50' : ''}`}>
                      <td className="p-2">
                        <input type="checkbox" checked={selected.has(row.id)} onChange={() => toggleSelect(row.id)} />
                      </td>
                      <td className="p-2 whitespace-nowrap">{formatDate(row.posting_date)}</td>
                      <td className="p-2 max-w-[220px] relative group">
                        <div className="truncate">{row.description}</div>
                        {row.description && row.description.length > 28 && (
                          <div className="pointer-events-none absolute left-0 top-full z-20 mt-1 hidden group-hover:block
                                           whitespace-normal break-words rounded-md bg-gray-900 text-white text-xs px-2.5 py-1.5
                                           shadow-lg max-w-xs">
                            {row.description}
                          </div>
                        )}
                      </td>
                      <td className="p-2 text-xs text-gray-500 whitespace-nowrap">{row.nickname || row.account_number}</td>
                      <td className={`p-2 text-right whitespace-nowrap ${Number(row.amount) < 0 ? 'text-red-700' : 'text-green-700'}`}>
                        {formatCurrency(row.amount)}
                      </td>
                      <td className="p-2">
                        <select
                          value={row.burn_category_id || ''}
                          onChange={(e) => handleCategoryChange(row, e.target.value)}
                          className="w-full px-2 py-1 border border-gray-300 rounded text-sm"
                        >
                          <option value="">Uncategorized</option>
                          {categoryOptions}
                        </select>
                      </td>
                      <td className="p-2">
                        <SplitEditor
                          value={row.business_percent}
                          inheritedPercent={cat?.default_business_percent ?? (cat?.business_personal === 'personal' ? 0 : 100)}
                          onChange={(v) => patchRow(row.id, { business_percent: v })}
                        />
                      </td>
                      <td className="p-2">
                        <input
                          type="text"
                          defaultValue={row.explanation || ''}
                          onBlur={(e) => { if (e.target.value !== (row.explanation || '')) patchRow(row.id, { explanation: toTitleCase(e.target.value) }); }}
                          placeholder="e.g. once-off, home office rent..."
                          className="w-full px-2 py-1 border border-gray-300 rounded text-sm"
                        />
                      </td>
                      <td className="p-2">
                        <span className={`px-1.5 py-0.5 rounded text-xs font-medium ${SOURCE_BADGE[row.classification_source] || SOURCE_BADGE.unclassified}`}>
                          {row.classification_source}
                        </span>
                        {row.is_internal_transfer === 1 && (
                          <span className="ml-1 px-1.5 py-0.5 rounded text-xs font-medium bg-purple-100 text-purple-700">transfer</span>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          )}
        </div>

        {pagination && pagination.total_pages > 1 && (
          <div className="flex items-center justify-center gap-3">
            <Button type="button" variant="secondary" className="text-xs px-3 py-1.5" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>
              Previous
            </Button>
            <span className="text-sm text-gray-600">Page {page} of {pagination.total_pages}</span>
            <Button type="button" variant="secondary" className="text-xs px-3 py-1.5" disabled={page >= pagination.total_pages} onClick={() => setPage((p) => p + 1)}>
              Next
            </Button>
          </div>
        )}
      </div>
    </Layout>
  );
}
