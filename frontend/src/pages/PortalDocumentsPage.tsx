import { PortalLayout } from '../components/PortalLayout';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatDate } from '../lib/format';

const CATEGORY_LABELS: Record<string, string> = {
  before_repair: 'Before Repair',
  after_repair: 'After Repair',
  invoice: 'Invoice',
  bios: 'BIOS Dump',
  firmware: 'Firmware',
  other: 'Other',
};

// Read-only, flat, and scoped server-side to this customer's own documents (see
// PortalController::listDocuments()) -- there is no OneDrive link or browsing UI here at
// all, just this list, so a client can never navigate outside their own folder.
export function PortalDocumentsPage() {
  const { data: documents, isLoading, error } = useQuery<any[]>(() => apiClient.getPortalDocuments());

  const handleDownload = async (doc: any) => {
    try {
      const res = await apiClient.getPortalDocumentDownload(doc.id);
      const url = URL.createObjectURL(res.data);
      const a = document.createElement('a');
      a.href = url;
      a.download = doc.original_filename;
      a.click();
      URL.revokeObjectURL(url);
    } catch {
      alert('Failed to download this document. Please try again.');
    }
  };

  return (
    <PortalLayout>
      <div className="space-y-6">
        <h1 className="text-3xl font-bold">Documents</h1>
        <p className="text-sm text-gray-600 -mt-4">Photos, invoices, and other files from your repairs.</p>

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : !documents || documents.length === 0 ? (
          <div className="text-center py-12 text-gray-600">No documents yet</div>
        ) : (
          <div className="grid gap-3">
            {documents.map((doc: any) => (
              <div key={doc.id} className="bg-white p-4 rounded-lg shadow flex items-center justify-between gap-4">
                <div className="min-w-0">
                  <p className="font-semibold truncate">{doc.original_filename}</p>
                  <p className="text-xs text-gray-500">
                    {CATEGORY_LABELS[doc.category] || doc.category}
                    {doc.job_number && ` · ${doc.job_number}`} · {formatDate(doc.uploaded_at)}
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => handleDownload(doc)}
                  className="px-3 py-1.5 bg-teal-600 text-white text-sm font-medium rounded-md hover:bg-teal-700 shrink-0"
                >
                  Download
                </button>
              </div>
            ))}
          </div>
        )}
      </div>
    </PortalLayout>
  );
}
