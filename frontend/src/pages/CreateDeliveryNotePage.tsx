import { useState, useMemo } from 'react';
import { useSearchParams, useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { TextField, TextareaField, Button } from '../components/FormFields';
import { CustomerPicker } from '../components/CustomerPicker';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { toTitleCase } from '../lib/format';

export function CreateDeliveryNotePage() {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const preselectedJobIds = useMemo(
    () => (searchParams.get('jobIds') || '').split(',').filter(Boolean).map(Number),
    [searchParams]
  );
  const cameFromJobsPage = preselectedJobIds.length > 0;

  // When not arriving with jobIds already picked on the Jobs page, pick a customer here
  // first, then bulk-select from that customer's jobs -- same end result, different entry point.
  const [pickedCustomerId, setPickedCustomerId] = useState('');
  const [selectedJobIds, setSelectedJobIds] = useState<Set<number>>(new Set());

  const [descriptions, setDescriptions] = useState<Record<number, string>>({});
  const [receivedBy, setReceivedBy] = useState('');
  const [deliveryDate, setDeliveryDate] = useState(new Date().toISOString().split('T')[0]);
  const [notes, setNotes] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  const { data: allJobs, isLoading } = useQuery<any[]>(() => apiClient.getJobs({ show_all: '1', per_page: 200 }));

  const jobIds = cameFromJobsPage ? preselectedJobIds : Array.from(selectedJobIds);

  const jobs = useMemo(
    () => (allJobs || []).filter((j: any) => jobIds.includes(j.id)),
    [allJobs, jobIds]
  );

  const customerJobs = useMemo(
    () => (cameFromJobsPage || !pickedCustomerId ? [] : (allJobs || []).filter((j: any) => String(j.customer_id) === pickedCustomerId)),
    [allJobs, pickedCustomerId, cameFromJobsPage]
  );

  const toggleJob = (id: number) => {
    setSelectedJobIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  };

  const customerId = cameFromJobsPage ? jobs[0]?.customer_id : pickedCustomerId;
  const customerName = cameFromJobsPage ? jobs[0]?.customer_name : customerJobs[0]?.customer_name;
  const mixedCustomers = cameFromJobsPage && jobs.some((j: any) => j.customer_id !== customerId);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!customerId || mixedCustomers) return;
    setSubmitting(true);
    setError('');
    try {
      await apiClient.createDeliveryNote({
        customer_id: customerId,
        job_ids: jobIds,
        descriptions,
        received_by: receivedBy.trim() || undefined,
        delivery_date: deliveryDate,
        notes: notes.trim() || undefined,
      });
      navigate('/delivery-notes');
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to create delivery note');
    } finally {
      setSubmitting(false);
    }
  };

  if (isLoading) return <Layout><div>Loading...</div></Layout>;

  if (cameFromJobsPage && jobIds.length === 0) {
    return (
      <Layout>
        <div className="max-w-4xl mx-auto text-center py-12 text-gray-600">
          Select jobs from the Jobs page to create a delivery note.
        </div>
      </Layout>
    );
  }

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">Create Delivery Note</h1>

        {error && <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>}
        {mixedCustomers && (
          <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">
            Selected jobs belong to different customers — go back and select jobs for one customer only.
          </div>
        )}

        <form onSubmit={handleSubmit} className="bg-white p-6 rounded-lg shadow">
          {cameFromJobsPage ? (
            <div className="mb-6 p-4 bg-gray-50 rounded">
              <h2 className="text-lg font-semibold mb-1">Delivery Note for</h2>
              <p className="text-gray-800 font-semibold">{customerName}</p>
            </div>
          ) : (
            <div className="mb-6">
              <CustomerPicker
                value={pickedCustomerId}
                onChange={(id) => { setPickedCustomerId(id); setSelectedJobIds(new Set()); }}
                disabled={submitting}
              />
              {pickedCustomerId && (
                <div className="mt-4 border-t pt-4">
                  <h2 className="text-lg font-semibold mb-3">Select Jobs ({selectedJobIds.size} selected)</h2>
                  {customerJobs.length === 0 ? (
                    <p className="text-sm text-gray-600">This customer has no jobs on file.</p>
                  ) : (
                    <div className="space-y-2">
                      {customerJobs.map((job: any) => (
                        <label key={job.id} className="flex items-center gap-3 p-3 bg-gray-50 rounded cursor-pointer">
                          <input
                            type="checkbox"
                            checked={selectedJobIds.has(job.id)}
                            onChange={() => toggleJob(job.id)}
                          />
                          <span className="font-medium">
                            {job.job_number} — {job.device_brand} {job.device_model}
                            {job.device_serial_number && <span className="text-gray-500"> (S/N: {job.device_serial_number})</span>}
                          </span>
                          <span className="text-xs text-gray-500 ml-auto capitalize">{job.status?.replace(/_/g, ' ')}</span>
                        </label>
                      ))}
                    </div>
                  )}
                </div>
              )}
            </div>
          )}

          <div className="mb-6 border-t pt-4">
            <h2 className="text-lg font-semibold mb-4">Jobs ({jobs.length})</h2>
            <div className="space-y-3">
              {jobs.map((job: any) => (
                <div key={job.id} className="p-3 bg-gray-50 rounded">
                  <p className="font-medium">
                    {job.job_number} — {job.device_brand} {job.device_model}
                    {job.device_serial_number && <span className="text-gray-500"> (S/N: {job.device_serial_number})</span>}
                  </p>
                  <input
                    type="text"
                    placeholder="Optional description (e.g. what was returned/completed)"
                    value={descriptions[job.id] || ''}
                    onChange={(e) => setDescriptions((s) => ({ ...s, [job.id]: e.target.value }))}
                    onBlur={(e) => setDescriptions((s) => ({ ...s, [job.id]: toTitleCase(e.target.value) }))}
                    className="mt-2 w-full px-3 py-2 border border-gray-300 rounded-md text-sm"
                  />
                </div>
              ))}
            </div>
          </div>

          <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 gap-4 border-t pt-4">
            <TextField
              label="Delivery Date"
              type="date"
              value={deliveryDate}
              onChange={(e) => setDeliveryDate(e.target.value)}
              disabled={submitting}
            />
            <TextField
              label="Received By (optional — leave blank for a signature line on the PDF)"
              titleCase
              value={receivedBy}
              onChange={(e) => setReceivedBy(e.target.value)}
              placeholder="Customer name if signed digitally"
              disabled={submitting}
            />
          </div>

          <div className="mb-6">
            <TextareaField
              label="Notes"
              titleCase
              value={notes}
              onChange={(e) => setNotes(e.target.value)}
              rows={3}
              placeholder="Additional notes..."
              disabled={submitting}
            />
          </div>

          <div className="flex gap-3 border-t pt-4">
            <Button type="submit" variant="primary" disabled={submitting || mixedCustomers || jobs.length === 0} className="flex-1">
              {submitting ? 'Creating...' : 'Create Delivery Note'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => navigate(cameFromJobsPage ? '/jobs' : '/delivery-notes')} disabled={submitting}>
              Cancel
            </Button>
          </div>
        </form>
      </div>
    </Layout>
  );
}
