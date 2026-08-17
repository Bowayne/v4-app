import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { usePreservedListState } from '../hooks/usePreservedListState';
import { apiClient } from '../lib/api';
import { formatDate, formatPdfFilename } from '../lib/format';
import { DocumentActions } from '../components/DocumentActions';

export function DeliveryNotesListPage() {
  const navigate = useNavigate();
  const { search, setSearch } = usePreservedListState();
  const [busyId, setBusyId] = useState<number | null>(null);
  const [sentInfo, setSentInfo] = useState<{ id: number; to: string[] } | null>(null);
  const [actionError, setActionError] = useState('');

  const { data: notes, isLoading, error } = useQuery<any[]>(() => apiClient.getDeliveryNotes({ per_page: 100 }));

  const filtered = useMemo(() => {
    if (!notes) return [];
    if (!search) return notes;
    const term = search.toLowerCase();
    return notes.filter(
      (n: any) =>
        n.delivery_note_number?.toLowerCase().includes(term) ||
        n.customer_name?.toLowerCase().includes(term) ||
        n.customer_phone?.toLowerCase().includes(term) ||
        (n.jobs || []).some(
          (j: any) =>
            j.job_number?.toLowerCase().includes(term) ||
            j.stock_code?.toLowerCase().includes(term) ||
            j.device_brand?.toLowerCase().includes(term) ||
            j.device_model?.toLowerCase().includes(term) ||
            j.device_serial_number?.toLowerCase().includes(term)
        )
    );
  }, [notes, search]);

  const handleEmail = async (id: number) => {
    setBusyId(id); setActionError(''); setSentInfo(null);
    try {
      const res = await apiClient.sendDeliveryNoteEmail(id);
      setSentInfo({ id, to: res.data.data.sent_to });
    } catch (err: any) {
      setActionError(err?.response?.data?.message || 'Failed to email delivery note');
    } finally {
      setBusyId(null);
    }
  };

  return (
    <Layout>
      <div className="space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Delivery Notes</h1>
          <Button type="button" variant="primary" onClick={() => navigate('/delivery-notes/new')}>
            + New Delivery Note
          </Button>
        </div>
        <p className="text-sm text-gray-600 -mt-4">
          Pick a customer and select jobs here, or select jobs first on the Jobs page and click "Create Delivery Note".
        </p>

        <div className="bg-white p-4 rounded-lg shadow">
          <input
            type="text"
            placeholder="Search by delivery note #, customer, device, serial #, job #, or stock code..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
        </div>

        {actionError && (
          <div className="p-3 bg-red-100 border border-red-400 text-red-700 rounded">{actionError}</div>
        )}

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading delivery notes...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : filtered.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {notes?.length === 0 ? 'No delivery notes yet' : 'No matching delivery notes'}
          </div>
        ) : (
          <div className="grid gap-4">
            {filtered.map((note: any) => (
              <div
                key={note.id}
                onClick={() => navigate(`/delivery-notes/${note.id}/edit`)}
                className="bg-white p-6 rounded-lg shadow hover:shadow-lg transition cursor-pointer"
              >
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-4 items-center mb-3">
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Delivery Note #</p>
                    <p className="font-semibold text-lg">{note.delivery_note_number}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Customer</p>
                    <p className="font-semibold">{note.customer_name}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Date</p>
                    <p className="font-semibold">{formatDate(note.delivery_date)}</p>
                  </div>
                  <div className="text-right">
                    <p className="text-xs text-gray-600 uppercase">Jobs</p>
                    <p className="font-bold text-primary text-lg">{note.job_count}</p>
                  </div>
                </div>

                {sentInfo?.id === note.id && (
                  <div className="mb-2 p-2 bg-green-100 border border-green-400 text-green-700 rounded text-xs">
                    Emailed to: {sentInfo.to.join(', ')}
                  </div>
                )}

                <div className="flex items-center gap-2 pt-3 border-t" onClick={(e) => e.stopPropagation()}>
                  <button
                    onClick={() => handleEmail(note.id)}
                    disabled={busyId === note.id}
                    className="text-xs px-3 py-1 bg-teal-100 text-teal-800 rounded hover:bg-teal-200"
                  >
                    {busyId === note.id ? 'Sending...' : 'Email Delivery Note'}
                  </button>
                  <DocumentActions
                    compact
                    fetchPdf={() => apiClient.getDeliveryNotePdf(note.id)}
                    pdfUrl={`/api/v4/delivery_notes/${note.id}/pdf?token=${localStorage.getItem('auth_token') || ''}`}
                    filename={formatPdfFilename(note.customer_name, note.delivery_note_number)}
                  />
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    </Layout>
  );
}
