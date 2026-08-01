import { useState, useEffect } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { z } from 'zod';
import { Layout } from '../components/Layout';
import { TextField, SelectField, TextareaField, Button, Modal } from '../components/FormFields';
import { useForm } from '../hooks/useForm';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

const repairSchema = z.object({
  fault_description: z.string().min(1, 'Fault description is required'),
  fault_category: z.string().min(1, 'Category is required'),
  fault_severity: z.string().min(1, 'Severity is required'),
  estimated_cost: z.string().min(1, 'Estimated cost is required'),
  estimated_hours: z.string().optional(),
});

export function JobDetailsPage() {
  const { jobId } = useParams<{ jobId: string }>();
  const navigate = useNavigate();
  const [showRepairModal, setShowRepairModal] = useState(false);

  const { data: job, isLoading: jobLoading } = useQuery(() =>
    apiClient.getJob(jobId!)
  );

  const { data: repairs, isLoading: repairsLoading } = useQuery(() =>
    apiClient.getJobRepairs(jobId!)
  );

  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit } = useForm(
    repairSchema,
    async (data) => {
      await apiClient.addRepair(jobId!, {
        fault_description: data.fault_description,
        fault_category: data.fault_category,
        fault_severity: data.fault_severity,
        estimated_cost: parseFloat(data.estimated_cost),
        estimated_hours: data.estimated_hours ? parseFloat(data.estimated_hours) : 0,
      });
      setShowRepairModal(false);
      // Refetch repairs
      window.location.reload();
    }
  );

  if (jobLoading) return <Layout><div>Loading...</div></Layout>;

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <div className="flex items-center justify-between mb-6">
          <h1 className="text-3xl font-bold">Job Details</h1>
          <Button
            type="button"
            variant="secondary"
            onClick={() => navigate('/jobs')}
          >
            Back to Jobs
          </Button>
        </div>

        {/* Job Summary */}
        <div className="bg-white p-6 rounded-lg shadow mb-6">
          <div className="grid grid-cols-2 gap-4">
            <div>
              <p className="text-sm text-gray-600">Customer</p>
              <p className="text-lg font-semibold">{job?.customer?.name}</p>
            </div>
            <div>
              <p className="text-sm text-gray-600">Device</p>
              <p className="text-lg font-semibold">
                {job?.device?.brand} {job?.device?.model}
              </p>
            </div>
            <div>
              <p className="text-sm text-gray-600">Status</p>
              <p className="text-lg font-semibold uppercase text-primary">
                {job?.job_status}
              </p>
            </div>
            <div>
              <p className="text-sm text-gray-600">Intake Date</p>
              <p className="text-lg font-semibold">
                {job?.intake_date ? new Date(job.intake_date).toLocaleDateString() : '-'}
              </p>
            </div>
          </div>
          {job?.intake_notes && (
            <div className="mt-4 pt-4 border-t">
              <p className="text-sm text-gray-600">Intake Notes</p>
              <p className="text-gray-800">{job.intake_notes}</p>
            </div>
          )}
        </div>

        {/* Repairs List */}
        <div className="bg-white p-6 rounded-lg shadow mb-6">
          <div className="flex items-center justify-between mb-4">
            <h2 className="text-xl font-bold">Identified Repairs</h2>
            <Button
              type="button"
              variant="primary"
              onClick={() => setShowRepairModal(true)}
            >
              + Add Repair
            </Button>
          </div>

          {repairsLoading ? (
            <p>Loading repairs...</p>
          ) : repairs?.length === 0 ? (
            <p className="text-gray-600">No repairs identified yet</p>
          ) : (
            <div className="space-y-3">
              {repairs?.map((repair: any) => (
                <div key={repair.repair_uuid} className="border rounded p-3 bg-gray-50">
                  <div className="flex items-start justify-between">
                    <div>
                      <p className="font-semibold">{repair.fault_description}</p>
                      <p className="text-sm text-gray-600">
                        {repair.fault_category} • Severity: {repair.fault_severity}
                      </p>
                    </div>
                    <div className="text-right">
                      <p className="font-semibold text-primary">
                        R {parseFloat(repair.estimated_cost).toFixed(2)}
                      </p>
                      {repair.estimated_hours && (
                        <p className="text-sm text-gray-600">
                          {repair.estimated_hours} hrs
                        </p>
                      )}
                    </div>
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>

        {/* Action Buttons */}
        <div className="flex gap-3">
          <Button
            type="button"
            variant="primary"
            onClick={() => navigate(`/quotes/new?jobId=${jobId}`)}
          >
            Create Quote
          </Button>
        </div>
      </div>

      {/* Add Repair Modal */}
      <Modal
        isOpen={showRepairModal}
        onClose={() => setShowRepairModal(false)}
        title="Add Repair"
      >
        {submitError && (
          <div className="mb-4 p-3 bg-red-100 border border-red-400 text-red-700 rounded">
            {submitError}
          </div>
        )}
        <form onSubmit={handleSubmit}>
          <TextareaField
            label="Fault Description"
            name="fault_description"
            value={values.fault_description || ''}
            onChange={handleChange}
            error={errors.fault_description}
            rows={3}
            disabled={isSubmitting}
          />

          <SelectField
            label="Category"
            name="fault_category"
            value={values.fault_category || ''}
            onChange={handleChange}
            error={errors.fault_category}
            disabled={isSubmitting}
          >
            <option value="">-- Select Category --</option>
            <option value="hardware">Hardware</option>
            <option value="software">Software</option>
            <option value="power">Power</option>
            <option value="display">Display</option>
            <option value="other">Other</option>
          </SelectField>

          <SelectField
            label="Severity"
            name="fault_severity"
            value={values.fault_severity || ''}
            onChange={handleChange}
            error={errors.fault_severity}
            disabled={isSubmitting}
          >
            <option value="">-- Select Severity --</option>
            <option value="low">Low</option>
            <option value="medium">Medium</option>
            <option value="high">High</option>
            <option value="critical">Critical</option>
          </SelectField>

          <TextField
            label="Estimated Cost (ZAR)"
            name="estimated_cost"
            type="number"
            step="0.01"
            value={values.estimated_cost || ''}
            onChange={handleChange}
            error={errors.estimated_cost}
            disabled={isSubmitting}
          />

          <TextField
            label="Estimated Hours"
            name="estimated_hours"
            type="number"
            step="0.5"
            value={values.estimated_hours || ''}
            onChange={handleChange}
            disabled={isSubmitting}
          />

          <div className="flex gap-3 mt-4">
            <Button
              type="submit"
              variant="primary"
              className="flex-1"
              disabled={isSubmitting}
            >
              {isSubmitting ? 'Adding...' : 'Add Repair'}
            </Button>
            <Button
              type="button"
              variant="secondary"
              className="flex-1"
              onClick={() => setShowRepairModal(false)}
              disabled={isSubmitting}
            >
              Cancel
            </Button>
          </div>
        </form>
      </Modal>
    </Layout>
  );
}
