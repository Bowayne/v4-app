import { useState, useEffect, useMemo } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { TextField, TextareaField, Button } from '../components/FormFields';
import { DocumentActions } from '../components/DocumentActions';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatPdfFilename, toTitleCase } from '../lib/format';

export function EditDeliveryNotePage() {
  const { noteId } = useParams<{ noteId: string }>();
  const navigate = useNavigate();

  const { data: note, isLoading: noteLoading } = useQuery<any>(() => apiClient.getDeliveryNote(noteId!), [noteId]);
  const { data: allJobs, isLoading: jobsLoading } = useQuery<any[]>(() => apiClient.getJobs({ show_all: '1', per_page: 200 }));

  const [selectedJobIds, setSelectedJobIds] = useState<Set<number>>(new Set());
  const [descriptions, setDescriptions] = useState<Record<number, string>>({});
  const [receivedBy, setReceivedBy] = useState('');
  const [deliveryDate, setDeliveryDate] = useState('');
  const [notes, setNotes] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!note) return;
    setSelectedJobIds(new Set((note.jobs || []).map((j: any) => j.job_id)));
    const descs: Record<number, string> = {};
    (note.jobs || []).forEach((j: any) => { if (j.description) descs[j.job_id] = j.description; });
    setDescriptions(descs);
    setReceivedBy(note.received_by || '');
    setDeliveryDate(note.delivery_date || '');
    setNotes(note.notes || '');
  }, [note]);

  const customerJobs = useMemo(
    () => (allJobs || []).filter((j: any) => j.customer_id === note?.customer_id),
    [allJobs, note?.customer_id]
  );

  const toggleJob = (id: number) => {
    setSelectedJobIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  };

  const handleSave = async () => {
    if (selectedJobIds.size === 0) { setError('At least one job is required'); return; }
    setSubmitting(true);
    setError('');
    try {
      await apiClient.updateDeliveryNote(noteId!, {
        job_ids: Array.from(selectedJobIds),
        descriptions,
        received_by: receivedBy.trim() || undefined,
        delivery_date: deliveryDate,
        notes: notes.trim() || undefined,
      });
      navigate(-1);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save delivery note');
    } finally {
      setSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!window.confirm(`Delete delivery note ${note.delivery_note_number}? This cannot be undone.`)) return;
    setSubmitting(true);
    setError('');
    try {
      await apiClient.deleteDeliveryNote(noteId!);
      navigate(-1);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to delete delivery note');
      setSubmitting(false);
    }
  };

  if (noteLoading || jobsLoading || !note) return <Layout><div>Loading...</div></Layout>;

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <div className="flex items-center justify-between mb-6">
          <h1 className="text-3xl font-bold">Edit Delivery Note {note.delivery_note_number}</h1>
          <DocumentActions
            fetchPdf={() => apiClient.getDeliveryNotePdf(noteId!)}
            pdfUrl={`/api/v4/delivery_notes/${noteId}/pdf?token=${localStorage.getItem('auth_token') || ''}`}
            filename={formatPdfFilename(note.customer_name, note.delivery_note_number)}
          />
        </div>

        {error && <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>}

        <div className="bg-white p-6 rounded-lg shadow">
          <div className="mb-6 p-4 bg-gray-50 rounded">
            <h2 className="text-lg font-semibold mb-1">Customer</h2>
            <p className="text-gray-800 font-semibold">{note.customer_name}</p>
          </div>

          <div className="mb-6 border-t pt-4">
            <h2 className="text-lg font-semibold mb-3">Jobs ({selectedJobIds.size} selected)</h2>
            {customerJobs.length === 0 ? (
              <p className="text-sm text-gray-600">This customer has no jobs on file.</p>
            ) : (
              <div className="space-y-2">
                {customerJobs.map((job: any) => (
                  <div key={job.id} className={`p-3 rounded ${selectedJobIds.has(job.id) ? 'bg-blue-50' : 'bg-gray-50'}`}>
                    <label className="flex items-center gap-3 cursor-pointer">
                      <input type="checkbox" checked={selectedJobIds.has(job.id)} onChange={() => toggleJob(job.id)} disabled={submitting} />
                      <span className="font-medium">
                        {job.job_number} — {job.device_brand} {job.device_model}
                        {job.device_serial_number && <span className="text-gray-500"> (S/N: {job.device_serial_number})</span>}
                      </span>
                      <span className="text-xs text-gray-500 ml-auto capitalize">{job.status?.replace(/_/g, ' ')}</span>
                    </label>
                    {selectedJobIds.has(job.id) && (
                      <input
                        type="text"
                        placeholder="Optional description (e.g. what was returned/completed)"
                        value={descriptions[job.id] || ''}
                        onChange={(e) => setDescriptions((s) => ({ ...s, [job.id]: e.target.value }))}
                        onBlur={(e) => setDescriptions((s) => ({ ...s, [job.id]: toTitleCase(e.target.value) }))}
                        disabled={submitting}
                        className="mt-2 w-full px-3 py-2 border border-gray-300 rounded-md text-sm"
                      />
                    )}
                  </div>
                ))}
              </div>
            )}
          </div>

          <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 gap-4 border-t pt-4">
            <TextField label="Delivery Date" type="date" value={deliveryDate} onChange={(e) => setDeliveryDate(e.target.value)} disabled={submitting} />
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
            <TextareaField label="Notes" titleCase value={notes} onChange={(e) => setNotes(e.target.value)} rows={3} disabled={submitting} />
          </div>

          <div className="flex gap-3 border-t pt-4">
            <Button type="button" variant="primary" className="flex-1" disabled={submitting} onClick={handleSave}>
              {submitting ? 'Saving...' : 'Save Changes'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => navigate(-1)} disabled={submitting}>
              Cancel
            </Button>
            <Button type="button" variant="danger" onClick={handleDelete} disabled={submitting}>
              Delete
            </Button>
          </div>
        </div>
      </div>
    </Layout>
  );
}
