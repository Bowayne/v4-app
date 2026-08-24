import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { z } from 'zod';
import { Layout } from '../components/Layout';
import { TextField, SelectField, TextareaField, Button } from '../components/FormFields';
import { CustomerCombobox } from '../components/CustomerCombobox';
import { ExtrasEditor, ExtraItem, DEVICE_TYPE_OPTIONS } from '../components/ExtrasEditor';
import { DocumentActions } from '../components/DocumentActions';
import { useForm } from '../hooks/useForm';
import { useQuery } from '../hooks/useQuery';
import { useAuth } from '../contexts/AuthContext';
import { hasCustomersCapability } from '../lib/permissions';
import { apiClient } from '../lib/api';
import { jobStatusLabel, toTitleCase } from '../lib/format';

const jobIntakeSchema = z.object({
  customer_id: z.string().min(1, 'Customer is required'),
  job_number: z.string().optional(),
  stock_code: z.string().optional(),
  device_type: z.string().min(1, 'Device type is required'),
  device_type_other: z.string().optional(),
  device_brand: z.string().optional(),
  device_model: z.string().optional(),
  device_serial: z.string().optional(),
  intake_condition: z.string().min(1, 'Condition is required'),
  customer_complaint: z.string().optional(),
});

// Jobs in these statuses are considered closed for duplicate-intake warning purposes --
// mirrors the same "closed" set JobsController::list() hides by default.
const CLOSED_STATUSES = ['completed', 'invoiced', 'paid', 'void', 'returned'];

export function JobIntakePage() {
  const navigate = useNavigate();
  const { permissions } = useAuth();
  const canCreateCustomer = hasCustomersCapability(permissions, 'create');
  const [showNewCustomer, setShowNewCustomer] = useState(false);
  const [newCustomer, setNewCustomer] = useState({ name: '', phone: '' });
  const [quickAddError, setQuickAddError] = useState('');

  const [extras, setExtras] = useState<ExtraItem[]>([]);

  const { data: customers, isLoading: customersLoading, refetch: refetchCustomers } = useQuery<any[]>(() =>
    apiClient.getCustomers({ per_page: 1000 })
  );
  // Loaded once for client-side duplicate-intake detection (same serial already has a job).
  const { data: allJobs } = useQuery<any[]>(() => apiClient.getJobs({ show_all: 1, per_page: 1000 }));

  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit, setValue } =
    useForm(jobIntakeSchema, async (data) => {
      const resolvedType = data.device_type === 'Other' ? (data.device_type_other || '').trim() : data.device_type;
      if (!resolvedType) {
        throw new Error('Please specify the device type');
      }
      const deviceRes = await apiClient.createDevice({
        customer_id: data.customer_id,
        type: resolvedType,
        brand: data.device_brand || '',
        model: data.device_model || '',
        serial_number: data.device_serial || '',
      });
      const device = deviceRes.data.data;

      await apiClient.createJob({
        customer_id: data.customer_id,
        job_number: data.job_number || null,
        stock_code: data.stock_code || null,
        device_id: device.id,
        status: 'diagnosis',
        intake_notes: `Condition: ${data.intake_condition}`,
        customer_complaint: data.customer_complaint || null,
        extras,
      });
      navigate(-1);
    });

  const handleCreateCustomer = async () => {
    setQuickAddError('');
    if (!newCustomer.name.trim()) { setQuickAddError('Customer name is required'); return; }
    try {
      const res = await apiClient.createCustomer({
        name: toTitleCase(newCustomer.name.trim()),
        phone: newCustomer.phone.trim(),
      });
      const created = res.data.data;
      await refetchCustomers();
      setValue('customer_id', String(created.id));
      setShowNewCustomer(false);
      setNewCustomer({ name: '', phone: '' });
    } catch (err: any) {
      setQuickAddError(err?.response?.data?.message || 'Failed to create customer');
    }
  };

  // Placeholder text staff type when a device has no legible/visible serial -- every job with
  // one of these "matches" every other one, which isn't a real duplicate-intake signal at all.
  const UNKNOWN_SERIALS = new Set(['unknown', 'n/a', 'na', 'none', 'no serial', 'not visible', 'not found', '-', '*']);
  const serial = (values.device_serial || '').trim().toLowerCase();
  const duplicateMatches = serial && !UNKNOWN_SERIALS.has(serial)
    ? (allJobs || []).filter((j: any) => {
        const other = (j.device_serial_number || '').trim().toLowerCase();
        return other === serial && !UNKNOWN_SERIALS.has(other);
      })
    : [];

  return (
    <Layout>
      <div className="max-w-2xl mx-auto">
        <div className="flex items-center justify-between mb-6">
          <h1 className="text-3xl font-bold">New Job Intake</h1>
          <div className="flex items-center gap-2">
            <Button type="button" variant="secondary" onClick={() => navigate(-1)}>
              ← Back
            </Button>
            <DocumentActions
              fetchPdf={() => apiClient.getDisclaimerPdf()}
              pdfUrl={`/api/v4/disclaimer?token=${localStorage.getItem('auth_token') || ''}`}
              filename="Disclaimer.pdf"
              hideShare
              showLabels
            />
          </div>
        </div>

        {(submitError || quickAddError) && (
          <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">
            {submitError || quickAddError}
          </div>
        )}

        <form onSubmit={handleSubmit} className="bg-white p-6 rounded-lg shadow">
          {/* Customer Selection */}
          <div className="mb-6">
            <h2 className="text-lg font-semibold mb-4">Customer</h2>
            <CustomerCombobox
              customers={customers || []}
              value={values.customer_id || ''}
              onChange={(id) => setValue('customer_id', id)}
              error={errors.customer_id}
              disabled={customersLoading || isSubmitting}
            />
            {canCreateCustomer && (
              <Button
                type="button"
                variant="secondary"
                onClick={() => setShowNewCustomer(!showNewCustomer)}
                className="text-sm"
              >
                {showNewCustomer ? 'Cancel' : '+ New Customer'}
              </Button>
            )}

            {canCreateCustomer && showNewCustomer && (
              <div className="mt-3 p-4 bg-gray-50 rounded border">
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
                <Button type="button" variant="primary" onClick={handleCreateCustomer}>
                  Save Customer
                </Button>
              </div>
            )}
          </div>

          {/* Device -- always a new device at intake, no dropdown of prior devices */}
          <div className="mb-6 pt-6 border-t">
            <h2 className="text-lg font-semibold mb-4">Device</h2>

            <SelectField
              label="Type"
              name="device_type"
              value={values.device_type || ''}
              onChange={handleChange}
              error={errors.device_type}
              disabled={isSubmitting}
            >
              <option value="">-- Select Type --</option>
              {DEVICE_TYPE_OPTIONS.map((t) => (
                <option key={t} value={t}>{t}</option>
              ))}
              <option value="Other">Other...</option>
            </SelectField>
            {values.device_type === 'Other' && (
              <TextField
                label="Specify Type"
                titleCase
                name="device_type_other"
                value={values.device_type_other || ''}
                onChange={handleChange}
                disabled={isSubmitting}
              />
            )}

            <TextField
              titleCase
              label="Brand"
              name="device_brand"
              value={values.device_brand || ''}
              onChange={handleChange}
              disabled={isSubmitting}
            />
            <TextField
              titleCase
              label="Model"
              name="device_model"
              value={values.device_model || ''}
              onChange={handleChange}
              disabled={isSubmitting}
            />
            <TextField
              label="Serial Number"
              name="device_serial"
              value={values.device_serial || ''}
              onChange={handleChange}
              disabled={isSubmitting}
            />
            <TextField
              label="Job Number"
              name="job_number"
              value={values.job_number || ''}
              onChange={handleChange}
              disabled={isSubmitting}
              placeholder="Leave blank to auto-generate (JB-NNNNNN)"
            />
            <TextField
              label="Stock Code"
              name="stock_code"
              value={values.stock_code || ''}
              onChange={handleChange}
              disabled={isSubmitting}
              placeholder="Leave blank to match the job number -- carried over to any checklist created from this job"
            />

            {duplicateMatches.length > 0 && (
              <div className="mb-4 p-3 rounded border border-amber-300 bg-amber-50 text-sm text-amber-800">
                <p className="font-semibold mb-1">⚠ This serial number already has {duplicateMatches.length === 1 ? 'a job' : 'jobs'} on file:</p>
                <ul className="list-disc list-inside">
                  {duplicateMatches.map((j: any) => (
                    <li key={j.id}>
                      {j.job_number} — {j.customer_name} —{' '}
                      <span className={CLOSED_STATUSES.includes(j.status) ? 'text-gray-500' : 'font-semibold text-amber-900'}>
                        {jobStatusLabel(j.status)}
                      </span>
                    </li>
                  ))}
                </ul>
              </div>
            )}

            <ExtrasEditor extras={extras} onChange={setExtras} disabled={isSubmitting} />
          </div>

          {/* Intake Details */}
          <div className="mb-6 pt-6 border-t">
            <h2 className="text-lg font-semibold mb-4">Intake Details</h2>

            <SelectField
              label="Device Condition"
              name="intake_condition"
              value={values.intake_condition || ''}
              onChange={handleChange}
              error={errors.intake_condition}
              disabled={isSubmitting}
            >
              <option value="">-- Select Condition --</option>
              <option value="excellent">Excellent</option>
              <option value="good">Good</option>
              <option value="fair">Fair</option>
              <option value="poor">Poor</option>
              <option value="damaged">Damaged</option>
            </SelectField>

            <TextareaField
              label="Customer Complaint"
              titleCase
              name="customer_complaint"
              value={values.customer_complaint || ''}
              onChange={handleChange}
              rows={4}
              placeholder="What does the customer say is wrong?"
              disabled={isSubmitting}
            />
          </div>

          <div className="flex gap-3 pt-4 border-t">
            <Button type="submit" variant="primary" disabled={isSubmitting} className="flex-1">
              {isSubmitting ? 'Creating Job...' : 'Create Job'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => navigate(-1)} disabled={isSubmitting}>
              Cancel
            </Button>
          </div>
        </form>
      </div>
    </Layout>
  );
}
