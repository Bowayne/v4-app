import { useState } from 'react';
import { Layout } from '../components/Layout';
import { Button, TextField } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency } from '../lib/format';

const EMPTY_FORM = { stock_code: '', item: '', brand: '', model: '', price: '', quantity: '0' };

export function StockPage() {
  const [search, setSearch] = useState('');
  const [showNew, setShowNew] = useState(false);
  const [newItem, setNewItem] = useState(EMPTY_FORM);
  const [createError, setCreateError] = useState('');
  const [editingId, setEditingId] = useState<number | null>(null);
  const [editValues, setEditValues] = useState<any>(null);

  const { data, isLoading, error, refetch } = useQuery<any[]>(
    () => apiClient.getStockItems({ search: search || undefined, per_page: 200 }),
    [search]
  );
  const items = data || [];

  const handleCreate = async () => {
    setCreateError('');
    if (!newItem.stock_code.trim() || !newItem.item.trim()) {
      setCreateError('Stock code and item are required');
      return;
    }
    try {
      await apiClient.createStockItem({
        stock_code: newItem.stock_code.trim(),
        item: newItem.item.trim().toUpperCase(),
        brand: newItem.brand.trim().toUpperCase(),
        model: newItem.model.trim().toUpperCase(),
        price: newItem.price === '' ? null : parseFloat(newItem.price),
        quantity: parseInt(newItem.quantity, 10) || 0,
      });
      setNewItem(EMPTY_FORM);
      setShowNew(false);
      refetch();
    } catch (err: any) {
      setCreateError(err?.response?.data?.message || 'Failed to create stock item');
    }
  };

  const startEdit = (item: any) => {
    setEditingId(item.id);
    setEditValues({
      stock_code: item.stock_code || '',
      item: item.item || '',
      brand: item.brand || '',
      model: item.model || '',
      price: item.price ?? '',
      quantity: item.quantity ?? 0,
    });
  };

  const saveEdit = async (id: number) => {
    await apiClient.updateStockItem(id, {
      ...editValues,
      item: (editValues.item || '').toUpperCase(),
      brand: (editValues.brand || '').toUpperCase(),
      model: (editValues.model || '').toUpperCase(),
      price: editValues.price === '' ? null : parseFloat(editValues.price),
      quantity: parseInt(editValues.quantity, 10) || 0,
    });
    setEditingId(null);
    refetch();
  };

  const handleDelete = async (id: number, stockCode: string) => {
    if (!window.confirm(`Delete stock item ${stockCode}? This cannot be undone.`)) return;
    await apiClient.deleteStockItem(id);
    refetch();
  };

  return (
    <Layout>
      <div className="space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Stock</h1>
          <Button type="button" variant="primary" onClick={() => setShowNew(!showNew)}>
            {showNew ? 'Cancel' : '+ New Stock Item'}
          </Button>
        </div>

        {showNew && (
          <div className="bg-white p-4 rounded-lg shadow">
            {createError && <div className="mb-3 p-2 bg-red-100 text-red-700 rounded text-sm">{createError}</div>}
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
              <TextField label="Stock Code" value={newItem.stock_code} onChange={(e) => setNewItem((s) => ({ ...s, stock_code: e.target.value }))} />
              <TextField label="Item" titleCase value={newItem.item} onChange={(e) => setNewItem((s) => ({ ...s, item: e.target.value }))} />
              <TextField label="Brand" titleCase value={newItem.brand} onChange={(e) => setNewItem((s) => ({ ...s, brand: e.target.value }))} />
              <TextField label="Model" titleCase value={newItem.model} onChange={(e) => setNewItem((s) => ({ ...s, model: e.target.value }))} />
              <TextField label="Price (R)" type="number" value={newItem.price} onChange={(e) => setNewItem((s) => ({ ...s, price: e.target.value }))} />
              <TextField label="Quantity" type="number" value={newItem.quantity} onChange={(e) => setNewItem((s) => ({ ...s, quantity: e.target.value }))} />
            </div>
            <Button type="button" variant="primary" onClick={handleCreate}>
              Save Stock Item
            </Button>
          </div>
        )}

        <div className="bg-white p-4 rounded-lg shadow">
          <input
            type="text"
            placeholder="Search by stock code, item, brand, or model..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
        </div>

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading stock...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : items.length === 0 ? (
          <div className="text-center py-12 text-gray-600">No stock items yet.</div>
        ) : (
          <div className="bg-white rounded-lg shadow overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b text-left text-gray-600">
                  <th className="p-3">Stock Code</th>
                  <th className="p-3">Item</th>
                  <th className="p-3">Brand</th>
                  <th className="p-3">Model</th>
                  <th className="p-3 text-right">Price</th>
                  <th className="p-3 text-right">Qty</th>
                  <th className="p-3"></th>
                </tr>
              </thead>
              <tbody>
                {items.map((item: any) => (
                  <tr key={item.id} className="border-b last:border-0">
                    {editingId === item.id ? (
                      <>
                        <td className="p-2"><input className="w-full px-2 py-1 border border-gray-300 rounded text-sm" value={editValues.stock_code} onChange={(e) => setEditValues((s: any) => ({ ...s, stock_code: e.target.value }))} /></td>
                        <td className="p-2"><input className="w-full px-2 py-1 border border-gray-300 rounded text-sm" value={editValues.item} onChange={(e) => setEditValues((s: any) => ({ ...s, item: e.target.value }))} /></td>
                        <td className="p-2"><input className="w-full px-2 py-1 border border-gray-300 rounded text-sm" value={editValues.brand} onChange={(e) => setEditValues((s: any) => ({ ...s, brand: e.target.value }))} /></td>
                        <td className="p-2"><input className="w-full px-2 py-1 border border-gray-300 rounded text-sm" value={editValues.model} onChange={(e) => setEditValues((s: any) => ({ ...s, model: e.target.value }))} /></td>
                        <td className="p-2"><input type="number" className="w-24 px-2 py-1 border border-gray-300 rounded text-sm text-right" value={editValues.price} onChange={(e) => setEditValues((s: any) => ({ ...s, price: e.target.value }))} /></td>
                        <td className="p-2"><input type="number" className="w-16 px-2 py-1 border border-gray-300 rounded text-sm text-right" value={editValues.quantity} onChange={(e) => setEditValues((s: any) => ({ ...s, quantity: e.target.value }))} /></td>
                        <td className="p-2 whitespace-nowrap">
                          <Button type="button" variant="primary" className="text-xs px-2 py-1 mr-1" onClick={() => saveEdit(item.id)}>Save</Button>
                          <Button type="button" variant="secondary" className="text-xs px-2 py-1" onClick={() => setEditingId(null)}>Cancel</Button>
                        </td>
                      </>
                    ) : (
                      <>
                        <td className="p-3 font-mono">{item.stock_code}</td>
                        <td className="p-3">{item.item}</td>
                        <td className="p-3">{item.brand || '-'}</td>
                        <td className="p-3">{item.model || '-'}</td>
                        <td className="p-3 text-right">{formatCurrency(item.price)}</td>
                        <td className="p-3 text-right">{item.quantity}</td>
                        <td className="p-3 whitespace-nowrap">
                          <Button type="button" variant="secondary" className="text-xs px-2 py-1 mr-1" onClick={() => startEdit(item)}>Edit</Button>
                          <Button type="button" variant="danger" className="text-xs px-2 py-1" onClick={() => handleDelete(item.id, item.stock_code)}>Delete</Button>
                        </td>
                      </>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </Layout>
  );
}
