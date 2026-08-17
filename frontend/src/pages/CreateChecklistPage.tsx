import { useState } from 'react';
import { useSearchParams, useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { TextField, Button } from '../components/FormFields';
import { ChecklistItemsEditor } from '../components/ChecklistItemsEditor';
import { ChecklistIssuesEditor, ChecklistIssue } from '../components/ChecklistIssuesEditor';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

export function CreateChecklistPage() {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const jobId = searchParams.get('jobId');

  const [technician, setTechnician] = useState('');
  const [items, setItems] = useState<Record<string, string>>({});
  const [issues, setIssues] = useState<ChecklistIssue[]>([]);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  const { data: job, isLoading } = useQuery<any>(() => apiClient.getJob(jobId || ''), [jobId], { skip: !jobId });

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!jobId) return;
    setSubmitting(true);
    setError('');
    try {
      await apiClient.createChecklist({
        job_id: jobId,
        technician: technician || undefined,
        brand: job?.device_brand,
        model: job?.device_model,
        serial: job?.device_serial_number,
        checklistData: items,
        issueNotes: issues
          .filter((i) => i.item.trim())
          .map((i) => ({ item: i.item, note: i.note, price: i.price === '' ? null : i.price })),
      });
      navigate('/checklists');
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to create checklist');
    } finally {
      setSubmitting(false);
    }
  };

  if (isLoading) return <Layout><div>Loading...</div></Layout>;

  if (!jobId) {
    return (
      <Layout>
        <div className="max-w-4xl mx-auto text-center py-12 text-gray-600">
          Select a job from the Jobs page to create a checklist for it.
        </div>
      </Layout>
    );
  }

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">Create Checklist (Manual)</h1>
        <p className="text-sm text-gray-600 -mt-4 mb-6">
          For devices without a BurnSpec/BurnMaxSpec scan — fill in the checklist by hand.
        </p>

        {error && <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>}

        <form onSubmit={handleSubmit} className="bg-white p-6 rounded-lg shadow">
          <div className="mb-6 p-4 bg-gray-50 rounded">
            <h2 className="text-lg font-semibold mb-3">Checklist for</h2>
            <p className="text-gray-800">
              <span className="font-semibold">{job?.customer_name}</span> •{' '}
              <span>{job?.device_brand} {job?.device_model}</span>
              {job?.device_serial_number && <span className="text-gray-500"> (S/N: {job.device_serial_number})</span>}
            </p>
          </div>

          <div className="mb-6 border-t pt-4">
            <TextField
              label="Technician"
              titleCase
              value={technician}
              onChange={(e) => setTechnician(e.target.value)}
              disabled={submitting}
            />
          </div>

          <div className="mb-6 border-t pt-4">
            <h2 className="text-lg font-semibold mb-4">Checklist Items</h2>
            <ChecklistItemsEditor values={items} onChange={setItems} disabled={submitting} />
          </div>

          <div className="mb-6 border-t pt-4">
            <h2 className="text-lg font-semibold mb-4">Issues Found</h2>
            <ChecklistIssuesEditor issues={issues} onChange={setIssues} disabled={submitting} />
          </div>

          <div className="flex gap-3 border-t pt-4">
            <Button type="submit" variant="primary" disabled={submitting} className="flex-1">
              {submitting ? 'Creating...' : 'Create Checklist'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => navigate(`/jobs/${jobId}`)} disabled={submitting}>
              Cancel
            </Button>
          </div>
        </form>
      </div>
    </Layout>
  );
}
