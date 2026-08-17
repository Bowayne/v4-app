import { useEffect, useState } from 'react';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatDate } from '../lib/format';
import { PermissionGate } from './PermissionGate';

const CATEGORY_OPTIONS = [
  { value: 'before_repair', label: 'Before Repair' },
  { value: 'after_repair', label: 'After Repair' },
  { value: 'invoice', label: 'Invoice' },
  { value: 'bios', label: 'BIOS Dump' },
  { value: 'firmware', label: 'Firmware' },
  { value: 'other', label: 'Other' },
];

function categoryLabel(value: string) {
  return CATEGORY_OPTIONS.find((c) => c.value === value)?.label || value;
}

function downloadBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  a.click();
  URL.revokeObjectURL(url);
}

function isImage(doc: any) {
  return (doc.mime_type || '').startsWith('image/');
}

function fileExt(filename: string) {
  const parts = (filename || '').split('.');
  return parts.length > 1 ? parts[parts.length - 1].toUpperCase() : 'FILE';
}

// Reused by CustomerDetailPage (customerId fixed) and the standalone staff DocumentsPage
// (customerId comes from a picker there). jobs is that customer's own job list, used only
// to populate the optional "attach to a job" dropdown at upload time.
export function DocumentsSection({ customerId, jobs }: { customerId: string; jobs: any[] }) {
  const { data: documents, isLoading, refetch } = useQuery<any[]>(
    () => apiClient.getDocuments({ customer_id: customerId }),
    [customerId]
  );

  const [file, setFile] = useState<File | null>(null);
  const [jobId, setJobId] = useState('');
  const [category, setCategory] = useState('other');
  const [uploading, setUploading] = useState(false);
  const [error, setError] = useState('');
  const [previews, setPreviews] = useState<Record<number, string>>({});
  const [lightboxDoc, setLightboxDoc] = useState<any | null>(null);

  // Thumbnails: fetch each image doc's bytes once and cache as an object URL. The download
  // endpoint sends Content-Disposition: attachment, but that only affects direct browser
  // navigation -- fetching as a blob and using it for an <img src> ignores it entirely.
  useEffect(() => {
    let cancelled = false;
    const urls: string[] = [];

    (documents || []).filter((d: any) => isImage(d) && !previews[d.id]).forEach(async (doc: any) => {
      try {
        const res = await apiClient.downloadDocument(doc.id);
        if (cancelled) return;
        const url = URL.createObjectURL(res.data);
        urls.push(url);
        setPreviews((prev) => ({ ...prev, [doc.id]: url }));
      } catch {
        // Leave it without a thumbnail -- falls back to the generic file icon.
      }
    });

    return () => {
      cancelled = true;
      urls.forEach((u) => URL.revokeObjectURL(u));
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [documents]);

  const handleUpload = async () => {
    if (!file) return;
    setUploading(true);
    setError('');
    try {
      await apiClient.uploadDocument({
        file,
        customer_id: customerId,
        job_id: jobId || undefined,
        category,
      });
      setFile(null);
      setJobId('');
      setCategory('other');
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Upload failed');
    } finally {
      setUploading(false);
    }
  };

  const handleDownload = async (doc: any) => {
    const res = await apiClient.downloadDocument(doc.id);
    downloadBlob(res.data, doc.original_filename);
  };

  const handleDelete = async (doc: any) => {
    if (!window.confirm(`Delete "${doc.original_filename}"? (The file itself stays in OneDrive.)`)) return;
    await apiClient.deleteDocument(doc.id);
    refetch();
  };

  return (
    <div className="bg-white p-6 rounded-lg shadow">
      <h2 className="text-lg font-bold mb-4">Documents</h2>

      {isLoading ? (
        <p className="text-sm text-gray-500">Loading...</p>
      ) : (
        <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-3 mb-4">
          {(documents || []).length === 0 && <p className="text-sm text-gray-500 col-span-full">No documents yet.</p>}
          {(documents || []).map((doc: any) => (
            <div key={doc.id} className="group relative bg-gray-50 rounded-lg overflow-hidden border border-gray-200">
              <PermissionGate resource="documents" action="delete">
                <button
                  type="button"
                  onClick={() => handleDelete(doc)}
                  title="Delete"
                  className="absolute top-1 right-1 z-10 w-5 h-5 flex items-center justify-center rounded-full bg-black/60 text-white text-xs opacity-0 group-hover:opacity-100 transition hover:bg-red-600"
                >
                  ×
                </button>
              </PermissionGate>

              {isImage(doc) ? (
                <button
                  type="button"
                  onClick={() => setLightboxDoc(doc)}
                  className="w-full h-24 flex items-center justify-center bg-gray-100"
                >
                  {previews[doc.id] ? (
                    <img src={previews[doc.id]} alt={doc.original_filename} className="w-full h-24 object-cover" />
                  ) : (
                    <span className="text-xs text-gray-400">Loading...</span>
                  )}
                </button>
              ) : (
                <button
                  type="button"
                  onClick={() => handleDownload(doc)}
                  className="w-full h-24 flex flex-col items-center justify-center gap-1 bg-gray-100 text-gray-500"
                >
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" className="w-8 h-8">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                    <path d="M14 2v6h6" />
                  </svg>
                  <span className="text-[10px] font-semibold">{fileExt(doc.original_filename)}</span>
                </button>
              )}

              <div className="p-1.5">
                <p className="text-[11px] truncate" title={doc.original_filename}>{doc.original_filename}</p>
                <p className="text-[10px] text-gray-500 truncate">
                  {categoryLabel(doc.category)}{doc.job_number ? ` · ${doc.job_number}` : ''}
                </p>
                <p className="text-[10px] text-gray-400 truncate">{formatDate(doc.uploaded_at)}</p>
              </div>
            </div>
          ))}
        </div>
      )}

      {lightboxDoc && (
        <div
          className="fixed inset-0 z-50 bg-black/80 flex items-center justify-center p-6"
          onClick={() => setLightboxDoc(null)}
        >
          <div className="max-w-3xl max-h-full flex flex-col items-center gap-3" onClick={(e) => e.stopPropagation()}>
            {previews[lightboxDoc.id] && (
              <img src={previews[lightboxDoc.id]} alt={lightboxDoc.original_filename} className="max-w-full max-h-[75vh] object-contain rounded" />
            )}
            <div className="flex items-center gap-3 text-white text-sm">
              <span className="truncate max-w-xs">{lightboxDoc.original_filename}</span>
              <button
                type="button"
                onClick={() => handleDownload(lightboxDoc)}
                className="px-3 py-1 bg-primary rounded hover:bg-blue-700"
              >
                Download
              </button>
              <button
                type="button"
                onClick={() => setLightboxDoc(null)}
                className="px-3 py-1 bg-white/20 rounded hover:bg-white/30"
              >
                Close
              </button>
            </div>
          </div>
        </div>
      )}

      <PermissionGate resource="documents" action="upload">
        <div className="border-t pt-3 space-y-2">
          {error && <p className="text-xs text-red-600">{error}</p>}
          <div className="flex flex-wrap gap-2">
            <input
              type="file"
              onChange={(e) => setFile(e.target.files?.[0] || null)}
              className="text-xs flex-1 min-w-[180px]"
            />
            <select value={category} onChange={(e) => setCategory(e.target.value)} className="px-2 py-1.5 border border-gray-300 rounded text-xs">
              {CATEGORY_OPTIONS.map((c) => (
                <option key={c.value} value={c.value}>{c.label}</option>
              ))}
            </select>
            {jobs.length > 0 && (
              <select value={jobId} onChange={(e) => setJobId(e.target.value)} className="px-2 py-1.5 border border-gray-300 rounded text-xs">
                <option value="">No job (customer-level)</option>
                {jobs.map((j: any) => (
                  <option key={j.id} value={j.id}>{j.job_number}</option>
                ))}
              </select>
            )}
            <button
              type="button"
              onClick={handleUpload}
              disabled={!file || uploading}
              className="px-3 py-1.5 bg-primary text-white text-xs font-medium rounded-md hover:bg-blue-700 disabled:opacity-50"
            >
              {uploading ? 'Uploading...' : 'Upload'}
            </button>
          </div>
        </div>
      </PermissionGate>
    </div>
  );
}
