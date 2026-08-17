import { useState } from 'react';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatDate } from '../lib/format';

// Admin/manager review panel (admin.review_deleted_records) -- shows what a restricted
// staff member's soft-deletes actually removed, before it's gone from view for good.
// Checked whenever convenient, not a real-time push notification.
export function RecentlyDeletedPage() {
  const [restoringId, setRestoringId] = useState<string | null>(null);
  const [restoreError, setRestoreError] = useState('');
  const { data: items, isLoading, error, refetch } = useQuery<any[]>(() => apiClient.getRecentlyDeleted('all'));

  const handleRestore = async (item: any) => {
    const key = `${item.type}-${item.id}`;
    setRestoringId(key);
    setRestoreError('');
    try {
      if (item.type === 'job') await apiClient.restoreJob(item.id);
      else await apiClient.restoreChecklist(item.id);
      refetch();
    } catch (err: any) {
      setRestoreError(err?.response?.data?.message || 'Failed to restore item');
    } finally {
      setRestoringId(null);
    }
  };

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">Recently Deleted</h1>

        {restoreError && (
          <div className="mb-4 p-3 bg-red-100 border border-red-400 text-red-700 rounded">{restoreError}</div>
        )}

        {isLoading ? (
          <p className="text-gray-600">Loading...</p>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : !items || items.length === 0 ? (
          <p className="text-gray-600">Nothing deleted recently.</p>
        ) : (
          <div className="bg-white rounded-lg shadow divide-y">
            {items.map((item: any) => {
              const key = `${item.type}-${item.id}`;
              return (
                <div key={key} className="p-4 flex items-center justify-between">
                  <div>
                    <p className="font-semibold">
                      <span className="uppercase text-xs text-gray-500 mr-2">{item.type}</span>
                      {item.label}
                    </p>
                    <p className="text-sm text-gray-600">
                      {item.customer_name || 'No customer'} &middot; deleted by {item.deleted_by_name || 'Unknown'} on {formatDate(item.deleted_at)}
                    </p>
                  </div>
                  <Button type="button" variant="secondary" onClick={() => handleRestore(item)} disabled={restoringId === key}>
                    {restoringId === key ? 'Restoring...' : 'Restore'}
                  </Button>
                </div>
              );
            })}
          </div>
        )}
      </div>
    </Layout>
  );
}
