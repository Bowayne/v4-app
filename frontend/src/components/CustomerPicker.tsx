import { useState } from 'react';
import { TextField, Button } from './FormFields';
import { CustomerCombobox } from './CustomerCombobox';
import { useQuery } from '../hooks/useQuery';
import { useAuth } from '../contexts/AuthContext';
import { hasTab } from '../lib/permissions';
import { apiClient } from '../lib/api';
import { toTitleCase } from '../lib/format';

interface CustomerPickerProps {
  value: string;
  onChange: (customerId: string) => void;
  disabled?: boolean;
  error?: string;
}

export function CustomerPicker({ value, onChange, disabled, error }: CustomerPickerProps) {
  const { permissions } = useAuth();
  const canCreateCustomer = hasTab(permissions, 'customers');
  const [showNew, setShowNew] = useState(false);
  const [newCustomer, setNewCustomer] = useState({ name: '', phone: '' });
  const [createError, setCreateError] = useState('');

  const { data: customers, isLoading, refetch } = useQuery<any[]>(() =>
    apiClient.getCustomers({ per_page: 1000 })
  );

  const handleCreate = async () => {
    setCreateError('');
    if (!newCustomer.name.trim()) { setCreateError('Name is required'); return; }
    try {
      const res = await apiClient.createCustomer({
        name: toTitleCase(newCustomer.name.trim()),
        phone: newCustomer.phone.trim(),
      });
      const created = res.data.data;
      await refetch();
      onChange(String(created.id));
      setShowNew(false);
      setNewCustomer({ name: '', phone: '' });
    } catch (err: any) {
      setCreateError(err?.response?.data?.message || 'Failed to create customer');
    }
  };

  return (
    <div>
      <CustomerCombobox
        customers={customers || []}
        value={value}
        onChange={onChange}
        error={error}
        disabled={isLoading || disabled}
      />
      {canCreateCustomer && (
        <Button type="button" variant="secondary" className="text-sm" onClick={() => setShowNew(!showNew)}>
          {showNew ? 'Cancel' : '+ New Customer'}
        </Button>
      )}

      {canCreateCustomer && showNew && (
        <div className="mt-3 p-4 bg-gray-50 rounded border">
          {createError && <p className="text-sm text-red-600 mb-2">{createError}</p>}
          <TextField
            label="Customer Name"
            titleCase
            value={newCustomer.name}
            onChange={(e) => setNewCustomer((s) => ({ ...s, name: e.target.value }))}
          />
          <TextField
            label="Phone"
            value={newCustomer.phone}
            onChange={(e) => setNewCustomer((s) => ({ ...s, phone: e.target.value }))}
          />
          <Button type="button" variant="primary" onClick={handleCreate}>
            Save Customer
          </Button>
        </div>
      )}
    </div>
  );
}
