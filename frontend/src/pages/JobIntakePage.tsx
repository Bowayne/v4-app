import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { z } from 'zod';
import { Layout } from '../components/Layout';
import { TextField, SelectField, TextareaField, Button } from '../components/FormFields';
import { useForm } from '../hooks/useForm';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

const jobIntakeSchema = z.object({
  customer_uuid: z.string().min(1, 'Customer is required'),
  device_uuid: z.string().min(1, 'Device is required'),
  intake_condition: z.string().min(1, 'Condition is required'),
  intake_notes: z.string().optional(),
});

export function JobIntakePage() {
  const navigate = useNavigate();
  const [showNewCustomer, setShowNewCustomer] = useState(false);
  const [showNewDevice, setShowNewDevice] = useState(false);

  const { data: customers, isLoading: customersLoading } = useQuery(() =>
    apiClient.getCustomers()
  );
  const { data: devices, isLoading: devicesLoading } = useQuery(() =>
    apiClient.getDevices()
  );

  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit, setValue } =
    useForm(jobIntakeSchema, async (data) => {
      await apiClient.createJob({
        customer: data.customer_uuid,
        device: data.device_uuid,
        intake_condition: data.intake_condition,
        intake_notes: data.intake_notes,
        job_status: 'intake',
      });
      navigate('/jobs');
    });

  return (
    <Layout>
      <div className="max-w-2xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">New Job Intake</h1>

        {submitError && (
          <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">
            {submitError}
          </div>
        )}

        <form onSubmit={handleSubmit} className="bg-white p-6 rounded-lg shadow">
          {/* Customer Selection */}
          <div className="mb-6">
            <h2 className="text-lg font-semibold mb-4">Customer</h2>
            <SelectField
              label="Select Customer"
              name="customer_uuid"
              value={values.customer_uuid || ''}
              onChange={handleChange}
              error={errors.customer_uuid}
              disabled={customersLoading || isSubmitting}
            >
              <option value="">-- Select Customer --</option>
              {customers?.results?.map((customer: any) => (
                <option key={customer.customer_uuid} value={customer.customer_uuid}>
                  {customer.name} ({customer.phone})
                </option>
              ))}
            </SelectField>
            <Button
              type="button"
              variant="secondary"
              onClick={() => setShowNewCustomer(!showNewCustomer)}
              className="text-sm"
            >
              {showNewCustomer ? 'Cancel' : '+ New Customer'}
            </Button>
          </div>

          {/* Device Selection */}
          <div className="mb-6">
            <h2 className="text-lg font-semibold mb-4">Device</h2>
            <SelectField
              label="Select Device"
              name="device_uuid"
              value={values.device_uuid || ''}
              onChange={handleChange}
              error={errors.device_uuid}
              disabled={devicesLoading || isSubmitting}
            >
              <option value="">-- Select Device --</option>
              {devices?.results?.map((device: any) => (
                <option key={device.device_uuid} value={device.device_uuid}>
                  {device.brand} {device.model} ({device.serial_number})
                </option>
              ))}
            </SelectField>
            <Button
              type="button"
              variant="secondary"
              onClick={() => setShowNewDevice(!showNewDevice)}
              className="text-sm"
            >
              {showNewDevice ? 'Cancel' : '+ New Device'}
            </Button>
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
              label="Intake Notes"
              name="intake_notes"
              value={values.intake_notes || ''}
              onChange={handleChange}
              rows={4}
              placeholder="Note any visible damage, customer concerns, etc."
              disabled={isSubmitting}
            />
          </div>

          {/* Actions */}
          <div className="flex gap-3 pt-4 border-t">
            <Button
              type="submit"
              variant="primary"
              disabled={isSubmitting}
              className="flex-1"
            >
              {isSubmitting ? 'Creating Job...' : 'Create Job'}
            </Button>
            <Button
              type="button"
              variant="secondary"
              onClick={() => navigate('/jobs')}
              disabled={isSubmitting}
            >
              Cancel
            </Button>
          </div>
        </form>
      </div>
    </Layout>
  );
}
