import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { useQuery } from '../hooks/useQuery';
import { usePreservedListState } from '../hooks/usePreservedListState';
import { apiClient } from '../lib/api';
import { formatDate } from '../lib/format';

type SortMode = 'recent' | 'ref' | 'stock';

export function ChecklistsListPage() {
  const navigate = useNavigate();
  const { search, setSearch } = usePreservedListState();
  const [sortMode, setSortMode] = useState<SortMode>('recent');

  const { data: checklists, isLoading, error } = useQuery<any[]>(() => apiClient.getChecklists({ per_page: 100 }));

  const filtered = useMemo(() => {
    if (!checklists) return [];
    let result = checklists;
    if (search) {
      const term = search.toLowerCase();
      result = result.filter(
        (c: any) =>
          c.checklist_number?.toLowerCase().includes(term) ||
          c.customer_name?.toLowerCase().includes(term) ||
          c.serial?.toLowerCase().includes(term) ||
          c.job_number?.toLowerCase().includes(term) ||
          c.stock_number?.toLowerCase().includes(term) ||
          c.stock_code?.toLowerCase().includes(term) ||
          c.brand?.toLowerCase().includes(term) ||
          c.model?.toLowerCase().includes(term) ||
          c.device_brand?.toLowerCase().includes(term) ||
          c.device_model?.toLowerCase().includes(term)
      );
    }
    if (sortMode === 'ref') {
      result = [...result].sort((a: any, b: any) => (parseInt(a.ref_code, 10) || 0) - (parseInt(b.ref_code, 10) || 0));
    } else if (sortMode === 'stock') {
      result = [...result].sort((a: any, b: any) => (a.stock_number || '').localeCompare(b.stock_number || ''));
    }
    return result;
  }, [checklists, search, sortMode]);

  const sortBtnClass = (mode: SortMode) =>
    `px-3 py-1.5 text-sm font-medium rounded-md border ${
      sortMode === mode ? 'bg-primary text-white border-primary' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50'
    }`;

  return (
    <Layout>
      <div className="space-y-6">
        <h1 className="text-3xl font-bold">Checklists</h1>
        <p className="text-sm text-gray-600 -mt-4">
          Hardware diagnostic scans from BurnSpec/BurnMaxSpec, auto-linked to jobs by device serial number.
        </p>

        <div className="bg-white p-4 rounded-lg shadow space-y-3">
          <input
            type="text"
            placeholder="Search by checklist #, customer, device, serial #, job #, or stock code..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-xs font-medium text-gray-500 uppercase">Sort by:</span>
            <button type="button" className={sortBtnClass('recent')} onClick={() => setSortMode('recent')}>
              Most Recent
            </button>
            <button type="button" className={sortBtnClass('ref')} onClick={() => setSortMode('ref')}>
              Ref Number
            </button>
            <button type="button" className={sortBtnClass('stock')} onClick={() => setSortMode('stock')}>
              Stock Code
            </button>
          </div>
        </div>

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading checklists...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : filtered.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {checklists?.length === 0 ? 'No checklists yet' : 'No matching checklists'}
          </div>
        ) : (
          <div className="grid gap-4">
            {filtered.map((c: any) => (
              <div
                key={c.id}
                onClick={() => navigate(`/checklists/${c.id}`)}
                className="bg-white p-6 rounded-lg shadow hover:shadow-lg transition cursor-pointer"
              >
                <div className="grid grid-cols-2 sm:grid-cols-5 gap-4 items-center">
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Checklist #</p>
                    <p className="font-semibold text-lg">{c.checklist_number}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Stock #</p>
                    <p className="font-semibold uppercase">{c.stock_number || '-'}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Customer</p>
                    <p className="font-semibold">{c.customer_name || <span className="text-orange-600">Unlinked</span>}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Device</p>
                    <p className="font-semibold uppercase">{c.brand} {c.model}</p>
                    <p className="text-sm text-gray-600 uppercase">{c.serial}</p>
                  </div>
                  <div className="text-right">
                    <p className="text-xs text-gray-600 uppercase">Received</p>
                    <p className="font-semibold">{formatDate(c.created_at)}</p>
                  </div>
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    </Layout>
  );
}
