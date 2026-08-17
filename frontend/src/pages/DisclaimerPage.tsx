import { useState, useMemo } from 'react';
import { Layout } from '../components/Layout';
import { TextField } from '../components/FormFields';
import { DocumentActions } from '../components/DocumentActions';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

// Standalone intake disclaimer/consent PDF -- printed for a walk-in, posted, or regular
// client to sign when a device is handed in. Its own nav page rather than an icon row
// tacked onto Job Details, since backend-php/controllers/DisclaimerController.php supports
// it with or without a job_id: it's just as often printed at intake, before a job record
// exists, as it is pulled up for one that already does.
export function DisclaimerPage() {
  const [finderTerm, setFinderTerm] = useState('');
  const [selectedJob, setSelectedJob] = useState<any | null>(null);

  const { data: allJobs } = useQuery<any[]>(() => apiClient.getJobs({ show_all: '1', per_page: 1000 }));

  const finderResults = useMemo(() => {
    const term = finderTerm.trim().toLowerCase();
    if (!term) return [];
    return (allJobs || [])
      .filter((j: any) =>
        j.job_number?.toLowerCase().includes(term) ||
        j.customer_name?.toLowerCase().includes(term) ||
        j.device_brand?.toLowerCase().includes(term) ||
        j.device_model?.toLowerCase().includes(term) ||
        j.device_serial_number?.toLowerCase().includes(term)
      )
      .slice(0, 15);
  }, [finderTerm, allJobs]);

  const token = localStorage.getItem('auth_token') || '';

  return (
    <Layout>
      <div className="max-w-2xl mx-auto space-y-6">
        <div>
          <h1 className="text-3xl font-bold">Disclaimer</h1>
          <p className="text-sm text-gray-600 mt-1">
            Intake disclaimer / consent form for a customer to sign when a device is handed in.
          </p>
        </div>

        <div className="bg-white p-6 rounded-lg shadow">
          <h2 className="text-lg font-semibold mb-1">Blank Disclaimer</h2>
          <p className="text-sm text-gray-600 mb-3">For a new walk-in intake, before a job exists yet.</p>
          <DocumentActions
            showLabels
            hideShare
            fetchPdf={() => apiClient.getDisclaimerPdf()}
            pdfUrl={`/api/v4/disclaimer?token=${token}`}
            filename="Disclaimer.pdf"
          />
        </div>

        <div className="bg-white p-6 rounded-lg shadow">
          <h2 className="text-lg font-semibold mb-3">Disclaimer For An Existing Job</h2>
          <TextField
            label="Find by job #, customer, or device"
            value={finderTerm}
            onChange={(e) => { setFinderTerm(e.target.value); setSelectedJob(null); }}
            placeholder="e.g. JB-000123 or a customer name..."
          />

          {finderTerm.trim() && !selectedJob && (
            <div className="mt-3 space-y-2">
              {finderResults.length === 0 ? (
                <p className="text-sm text-gray-500">No matching job found.</p>
              ) : (
                finderResults.map((j: any) => (
                  <div
                    key={j.id}
                    onClick={() => setSelectedJob(j)}
                    className="p-3 bg-gray-50 hover:bg-gray-100 rounded cursor-pointer flex items-center justify-between"
                  >
                    <div>
                      <p className="font-medium">{j.job_number} — {j.customer_name}</p>
                      <p className="text-sm text-gray-600">{j.device_brand} {j.device_model}</p>
                    </div>
                  </div>
                ))
              )}
            </div>
          )}

          {selectedJob && (
            <div className="mt-4 p-4 bg-gray-50 rounded">
              <div className="flex items-center justify-between mb-3">
                <div>
                  <p className="font-semibold">{selectedJob.job_number} — {selectedJob.customer_name}</p>
                  <p className="text-sm text-gray-600">{selectedJob.device_brand} {selectedJob.device_model}</p>
                </div>
                <button
                  type="button"
                  onClick={() => { setSelectedJob(null); setFinderTerm(''); }}
                  className="text-xs text-primary hover:underline"
                >
                  Change
                </button>
              </div>
              <DocumentActions
                showLabels
                hideShare
                fetchPdf={() => apiClient.getDisclaimerPdf(selectedJob.id)}
                pdfUrl={`/api/v4/disclaimer?job_id=${selectedJob.id}&token=${token}`}
                filename="Disclaimer.pdf"
              />
            </div>
          )}
        </div>
      </div>
    </Layout>
  );
}
