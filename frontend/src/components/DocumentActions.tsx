import { useState } from 'react';

export interface DocumentOption {
  key: string;
  label: string;
  fetchPdf: () => Promise<{ data: any }>;
  filename: string;
  pdfUrl?: string;
  // If omitted, this document has no email capability and the Email icon simply won't
  // offer it (in multi-doc mode) or won't render at all (in single-doc mode). Fires
  // synchronously from DocumentActions' point of view -- the caller owns any async
  // send call and its own busy/success/error feedback (no PDF fetch happens here, unlike
  // print/view/download/share, since "email" always means an existing backend send
  // endpoint, not attaching a client-fetched blob).
  onEmail?: () => void;
}

interface DocumentActionsProps {
  // Single-document mode -- unchanged behavior for every existing caller (Quotes,
  // Invoices, list pages, etc): each button acts immediately, no picker.
  fetchPdf?: () => Promise<{ data: any }>;
  filename?: string;
  pdfUrl?: string;
  onEmail?: () => void;
  // Multi-document mode -- Job Details' "Quick Print" offers Job Card / Quote / Invoice
  // from one shared control instead of one icon row per document. With 2+ documents,
  // each button opens a small "choose document" prompt first; with exactly one it behaves
  // identically to single-document mode.
  documents?: DocumentOption[];
  compact?: boolean;
  showLabels?: boolean;
  hideShare?: boolean;
  onTrack?: (action: 'print' | 'share') => void;
}

const PrintIcon = () => (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-4 h-4">
    <path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" />
    <rect x="6" y="14" width="12" height="8" />
  </svg>
);
const ViewIcon = () => (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-4 h-4">
    <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z" />
    <circle cx="12" cy="12" r="3" />
  </svg>
);
const DownloadIcon = () => (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-4 h-4">
    <path d="M12 3v12m0 0l-4-4m4 4l4-4M4 19h16" />
  </svg>
);
const EmailIcon = () => (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-4 h-4">
    <rect x="2" y="4" width="20" height="16" rx="2" />
    <path d="m22 6-10 7L2 6" />
  </svg>
);

export function DocumentActions({ fetchPdf, filename, pdfUrl, onEmail, documents, compact, showLabels, hideShare, onTrack }: DocumentActionsProps) {
  const docs: DocumentOption[] = documents ?? (fetchPdf && filename ? [{ key: 'default', label: filename, fetchPdf, filename, pdfUrl, onEmail }] : []);
  const isMulti = docs.length > 1;
  const emailDocs = docs.filter((d) => d.onEmail);
  const hasEmailOption = emailDocs.length > 0;

  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState('');
  const [showSharePopup, setShowSharePopup] = useState(false);
  const [pdfBlob, setPdfBlob] = useState<Blob | null>(null);
  const [shareDoc, setShareDoc] = useState<DocumentOption | null>(null);
  // Which action is waiting on a "choose a document" pick -- only ever set when isMulti.
  const [pendingAction, setPendingAction] = useState<'print' | 'view' | 'download' | 'share' | 'email' | null>(null);

  const getBlob = async (doc: DocumentOption) => {
    const res = await doc.fetchPdf();
    return new Blob([res.data], { type: 'application/pdf' });
  };

  // window.open() must be called synchronously inside the click handler to count as
  // triggered by user activation -- calling it after an `await` breaks that and Chrome
  // silently popup-blocks it (no error, tab just never opens). Opening a blank window
  // immediately, then redirecting it once the fetch resolves, keeps the gesture intact.
  // Only needed for the no-pdfUrl fallback path below -- when pdfUrl is available these
  // handlers open it directly and synchronously, no await involved at all.
  const openBlankWindow = () => window.open('', '_blank');

  // Quick print: opens the PDF and tries to auto-trigger its print dialog. Always prefers
  // the direct API URL (pdfUrl) over fetching a blob -- confirmed 2026-08-10 that the blob
  // path has two compounding problems: (1) iframe.contentWindow.print() throws a
  // SecurityError in current Chrome for a blob-URL PDF (silently does nothing), and (2) a
  // manually-created blob: URL carries no filename, so if the browser's PDF setting is
  // "always download" it saves as a random UUID.pdf instead of "{Customer} {DocNumber}.pdf"
  // -- pdfUrl points at the real endpoint, which sets a correct Content-Disposition filename
  // server-side (see DocumentRenderer::*PdfFilename()), so both problems disappear together.
  const runQuickPrint = async (doc: DocumentOption) => {
    if (doc.pdfUrl) {
      const win = window.open(doc.pdfUrl, '_blank');
      win?.addEventListener('load', () => {
        try { win.print(); } catch { /* PDF is still open for the user to print manually */ }
      });
      return;
    }
    const win = openBlankWindow();
    setBusy('print'); setError('');
    try {
      const blob = await getBlob(doc);
      const url = URL.createObjectURL(blob);
      if (win) {
        win.location.href = url;
        win.addEventListener('load', () => {
          try { win.print(); } catch { /* PDF is still open for the user to print manually */ }
        });
      }
      setTimeout(() => URL.revokeObjectURL(url), 60000);
    } catch {
      setError('Failed to load PDF');
    } finally {
      setBusy(null);
    }
  };

  // Print preview: opens PDF in new tab so user can review and use browser print (Ctrl+P).
  // Used by the labelled "Print" button on detail pages.
  const runPrintPreview = async (doc: DocumentOption) => {
    if (doc.pdfUrl) { window.open(doc.pdfUrl, '_blank'); return; }
    const win = openBlankWindow();
    setBusy('print'); setError('');
    try {
      const blob = await getBlob(doc);
      const url = URL.createObjectURL(blob);
      if (win) win.location.href = url;
    } catch {
      setError('Failed to load PDF');
    } finally {
      setBusy(null);
    }
  };

  // View: opens the PDF inline in a new tab — never downloads.
  // Uses the direct API URL (Content-Disposition: inline) so the browser tab
  // shows the real customer filename instead of a blob UUID.
  const runView = async (doc: DocumentOption) => {
    if (doc.pdfUrl) { window.open(doc.pdfUrl, '_blank'); return; }
    const win = openBlankWindow();
    setBusy('view'); setError('');
    try {
      const blob = await getBlob(doc);
      const url = URL.createObjectURL(blob);
      if (win) win.location.href = url;
    } catch {
      setError('Failed to load PDF');
    } finally {
      setBusy(null);
    }
  };

  // Save: downloads the PDF with the correct customer + doc number filename.
  const runDownload = async (doc: DocumentOption) => {
    setBusy('download'); setError('');
    try {
      const blob = await getBlob(doc);
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = doc.filename;
      a.click();
      setTimeout(() => URL.revokeObjectURL(url), 5000);
      onTrack?.('print');
    } catch {
      setError('Failed to load PDF');
    } finally {
      setBusy(null);
    }
  };

  const runShare = async (doc: DocumentOption) => {
    setBusy('share'); setError('');
    try {
      const blob = await getBlob(doc);
      const file = new File([blob], doc.filename, { type: 'application/pdf' });
      const nav = navigator as any;
      if (nav.canShare && nav.canShare({ files: [file] })) {
        try {
          await nav.share({ files: [file], title: doc.filename });
        } catch (shareErr: any) {
          // navigator.share() rejects with AbortError both when the user cancels
          // and when the OS has no share target for the file (common on desktop
          // Chrome/Edge) — fall back to the in-app popup instead of doing nothing.
          setPdfBlob(blob);
          setShareDoc(doc);
          setShowSharePopup(true);
        }
      } else {
        setPdfBlob(blob);
        setShareDoc(doc);
        setShowSharePopup(true);
      }
      onTrack?.('share');
    } catch {
      setError('Failed to share PDF');
    } finally {
      setBusy(null);
    }
  };

  const runEmail = (doc: DocumentOption) => doc.onEmail?.();

  // Multi-document mode routes each button through a "choose a document" prompt first;
  // single-document mode (the vast majority of callers) acts immediately, unchanged.
  const dispatch = (action: 'print' | 'view' | 'download' | 'share' | 'email', run: (doc: DocumentOption) => void, pool: DocumentOption[] = docs) => () => {
    if (pool.length === 0) return;
    if (pool.length > 1) { setPendingAction(action); return; }
    run(pool[0]);
  };
  const handleQuickPrint = dispatch('print', runQuickPrint);
  const handlePrintPreview = dispatch('print', runPrintPreview);
  const handleView = dispatch('view', runView);
  const handleDownload = dispatch('download', runDownload);
  const handleShare = dispatch('share', runShare);
  // Only ever offers documents that actually have onEmail -- e.g. Job Details' Job Card
  // has no send-email endpoint, so it's silently excluded rather than shown and failing.
  const handleEmail = dispatch('email', runEmail, emailDocs);

  const pickerDocs = pendingAction === 'email' ? emailDocs : docs;

  const runPending = (doc: DocumentOption) => {
    const action = pendingAction;
    setPendingAction(null);
    if (action === 'print') runQuickPrint(doc);
    else if (action === 'view') runView(doc);
    else if (action === 'download') runDownload(doc);
    else if (action === 'share') runShare(doc);
    else if (action === 'email') runEmail(doc);
  };

  const downloadBlob = () => {
    if (!pdfBlob || !shareDoc) return;
    const url = URL.createObjectURL(pdfBlob);
    const a = document.createElement('a');
    a.href = url;
    a.download = shareDoc.filename;
    a.click();
  };

  const shareViaWhatsApp = () => {
    const name = shareDoc?.filename || 'document';
    const text = encodeURIComponent(`${name} — I've just downloaded this, one moment while I attach it.`);
    window.open(`https://wa.me/?text=${text}`, '_blank');
  };

  // Pill-group icon-button style, shared with ThemeToggle.tsx's light/dark/system control --
  // one muted family of buttons in a bordered gray-100/gray-800 tray, highlighted white/gray-600
  // on hover, rather than each action having its own distinct color (user's call 2026-08-10:
  // "give a nice unique look ... make it look like the dark light system icons"). Border +
  // shadow added so the group reads as a distinct control at a glance, not just plain text.
  const pillBtnClass = 'inline-flex items-center gap-1 px-2.5 py-1.5 rounded text-xs font-semibold text-gray-600 dark:text-gray-300 hover:bg-white dark:hover:bg-gray-600 hover:text-primary hover:shadow-sm disabled:opacity-50 disabled:hover:bg-transparent disabled:hover:shadow-none transition';
  const pillWrapClass = 'flex items-center gap-0.5 p-0.5 bg-gray-100 dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-md shadow-inner';

  // Compact icon layout (list pages): Quick Print fires immediately, View opens inline, Save downloads
  const iconBtnClass = 'p-1.5 rounded text-gray-600 dark:text-gray-300 hover:bg-white dark:hover:bg-gray-600 hover:text-primary hover:shadow-sm disabled:opacity-50 disabled:hover:bg-transparent disabled:hover:shadow-none transition';
  const shareBtnClass = compact
    ? 'text-xs px-3 py-1 bg-teal-600 text-white rounded hover:bg-teal-700 disabled:opacity-50'
    : 'px-3 py-1.5 text-sm bg-teal-600 text-white font-medium rounded-md hover:bg-teal-700 disabled:opacity-50';

  return (
    <>
      {/* Labelled layout (detail pages): Print opens preview, View opens inline, Save downloads */}
      {showLabels ? (
        <div className="flex flex-wrap items-center gap-1.5">
          <div className={pillWrapClass}>
            <button type="button" title="Print Preview" onClick={handlePrintPreview} disabled={!!busy} className={pillBtnClass}>
              <PrintIcon />
              <span>Print</span>
            </button>
            <button type="button" title="View PDF" onClick={handleView} disabled={!!busy} className={pillBtnClass}>
              <ViewIcon />
              <span>View PDF</span>
            </button>
            <button type="button" title="Save PDF" onClick={handleDownload} disabled={!!busy} className={pillBtnClass}>
              <DownloadIcon />
              <span>Save PDF</span>
            </button>
            {hasEmailOption && (
              <button type="button" title={emailDocs.length > 1 ? 'Email...' : 'Email'} onClick={handleEmail} disabled={!!busy} className={pillBtnClass}>
                <EmailIcon />
                <span>Email</span>
              </button>
            )}
          </div>

          {!hideShare && (
            <button
              type="button"
              onClick={handleShare}
              disabled={!!busy}
              className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium bg-teal-600 text-white hover:bg-teal-700 rounded-md disabled:opacity-50"
            >
              <span>Share</span>
            </button>
          )}
          {error && <span className="text-xs text-red-600 ml-1">{error}</span>}
        </div>
      ) : (
        <div className="flex gap-2 items-center">
          <div className={pillWrapClass}>
            <button type="button" title={isMulti ? 'Quick Print...' : 'Quick Print'} aria-label="Quick Print" onClick={handleQuickPrint} disabled={!!busy} className={iconBtnClass}>
              <PrintIcon />
            </button>
            <button type="button" title={isMulti ? 'View PDF...' : 'View PDF'} aria-label="View PDF" onClick={handleView} disabled={!!busy} className={iconBtnClass}>
              <ViewIcon />
            </button>
            <button type="button" title={isMulti ? 'Save PDF...' : 'Save PDF'} aria-label="Save PDF" onClick={handleDownload} disabled={!!busy} className={iconBtnClass}>
              <DownloadIcon />
            </button>
            {hasEmailOption && (
              <button type="button" title={emailDocs.length > 1 ? 'Email...' : 'Email'} aria-label="Email" onClick={handleEmail} disabled={!!busy} className={iconBtnClass}>
                <EmailIcon />
              </button>
            )}
          </div>
          {!hideShare && (
            <button type="button" onClick={handleShare} disabled={!!busy} className={shareBtnClass}>
              Share
            </button>
          )}
          {error && <span className="text-xs text-red-600">{error}</span>}
        </div>
      )}

      {/* Multi-document mode: which document should this Print/View/Save/Share act on. */}
      {pendingAction && (
        <div
          className="fixed inset-0 bg-black bg-opacity-40 flex items-center justify-center z-50 p-4"
          onClick={() => setPendingAction(null)}
        >
          <div className="bg-white rounded-lg shadow-xl p-4 w-full max-w-xs" onClick={(e) => e.stopPropagation()}>
            <h3 className="font-semibold mb-3 text-sm text-gray-700">Choose a document</h3>
            <div className="space-y-1">
              {pickerDocs.map((doc) => (
                <button
                  key={doc.key}
                  type="button"
                  onClick={() => runPending(doc)}
                  className="w-full px-3 py-2 bg-gray-50 hover:bg-gray-100 text-sm font-medium rounded-md text-left"
                >
                  {doc.label}
                </button>
              ))}
            </div>
            <button
              type="button"
              onClick={() => setPendingAction(null)}
              className="w-full mt-3 px-4 py-2 text-sm text-gray-600 hover:underline"
            >
              Cancel
            </button>
          </div>
        </div>
      )}

      {showSharePopup && (
        <div
          className="fixed inset-0 bg-black bg-opacity-40 flex items-center justify-center z-50 p-4"
          onClick={() => setShowSharePopup(false)}
        >
          <div className="bg-white rounded-lg shadow-xl p-6 w-full max-w-xs" onClick={(e) => e.stopPropagation()}>
            <h3 className="font-semibold mb-3">Share Document</h3>
            <div className="space-y-2">
              <button
                type="button"
                onClick={downloadBlob}
                className="w-full px-4 py-2 bg-gray-100 text-gray-700 text-sm font-medium rounded-md hover:bg-gray-200 text-left"
              >
                Save PDF
              </button>
              <button
                type="button"
                onClick={shareViaWhatsApp}
                className="w-full px-4 py-2 bg-green-500 text-white text-sm font-medium rounded-md hover:bg-green-600 text-left"
              >
                Share via WhatsApp
              </button>
            </div>
            <p className="text-xs text-gray-500 mt-3">
              This browser can't attach files directly — download the PDF, then attach it in the WhatsApp chat that opens.
            </p>
            <button
              type="button"
              onClick={() => setShowSharePopup(false)}
              className="w-full mt-3 px-4 py-2 text-sm text-gray-600 hover:underline"
            >
              Close
            </button>
          </div>
        </div>
      )}
    </>
  );
}
