import { useState, useMemo } from 'react';
import { useSearchParams, useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { TextField, SelectField, TextareaField, Button } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

const CAUSE_OPTIONS = [
  { value: '', label: '-- Select Cause --' },
  { value: 'accidental_damage', label: 'Accidental Damage' },
  { value: 'manufacturing_defect', label: 'Manufacturing Defect' },
  { value: 'wear_and_tear', label: 'Wear and Tear' },
  { value: 'liquid_damage', label: 'Liquid Damage' },
  { value: 'power_surge', label: 'Power Surge' },
  { value: 'misuse', label: 'Misuse' },
  { value: 'undetermined', label: 'Undetermined' },
  { value: 'other', label: 'Other' },
];

export function CreateFaultReportPage() {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const preselectedJobId = searchParams.get('jobId');

  // No job pre-selected (arrived via "+ New Report" on the list page, not from a job's own
  // page) -- let staff find the right job by its own number, or by a quote/invoice number
  // that's linked to it (fault reports always anchor to a job/device, so a quote or invoice
  // match just resolves through to *its* job_id).
  const [pickedJobId, setPickedJobId] = useState<string | null>(null);
  const [finderTerm, setFinderTerm] = useState('');
  const jobId = preselectedJobId || pickedJobId;

  const { data: allJobs } = useQuery<any[]>(() => apiClient.getJobs({ show_all: '1', per_page: 1000 }), [], { skip: !!preselectedJobId });
  const { data: allQuotes } = useQuery<any[]>(() => apiClient.getQuotes({ per_page: 1000 }), [], { skip: !!preselectedJobId });
  const { data: allInvoices } = useQuery<any[]>(() => apiClient.getInvoices({ per_page: 1000 }), [], { skip: !!preselectedJobId });

  const finderResults = useMemo(() => {
    const term = finderTerm.trim().toLowerCase();
    if (!term || preselectedJobId) return [];

    const jobsById = new Map((allJobs || []).map((j: any) => [j.id, j]));
    const matches = new Map<number, { job: any; via: string }>();

    for (const j of allJobs || []) {
      if (
        j.job_number?.toLowerCase().includes(term) ||
        j.stock_code?.toLowerCase().includes(term) ||
        j.customer_name?.toLowerCase().includes(term) ||
        j.device_brand?.toLowerCase().includes(term) ||
        j.device_model?.toLowerCase().includes(term) ||
        j.device_serial_number?.toLowerCase().includes(term)
      ) {
        matches.set(j.id, { job: j, via: j.job_number });
      }
    }
    for (const q of allQuotes || []) {
      if (q.job_id && q.quote_number?.toLowerCase().includes(term) && jobsById.has(q.job_id) && !matches.has(q.job_id)) {
        matches.set(q.job_id, { job: jobsById.get(q.job_id), via: `Quote ${q.quote_number}` });
      }
    }
    for (const i of allInvoices || []) {
      if (i.job_id && i.invoice_number?.toLowerCase().includes(term) && jobsById.has(i.job_id) && !matches.has(i.job_id)) {
        matches.set(i.job_id, { job: jobsById.get(i.job_id), via: `Invoice ${i.invoice_number}` });
      }
    }
    return Array.from(matches.values()).slice(0, 15);
  }, [finderTerm, allJobs, allQuotes, allInvoices, preselectedJobId]);

  const [form, setForm] = useState({
    report_date: new Date().toISOString().split('T')[0],
    fault_description: '',
    diagnosis: '',
    cause_assessment: '',
    cause_notes: '',
    recommendation: '',
    device_value: '',
    estimated_repair_cost: '',
    technician_name: '',
    contact_name: '',
    contact_address: '',
    contact_phone: '',
    contact_email: '',
  });
  const [showContactOverride, setShowContactOverride] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  const { data: job, isLoading: jobLoading } = useQuery<any>(
    () => apiClient.getJob(jobId || ''),
    [jobId],
    { skip: !jobId }
  );

  const set = (key: string, value: string) => setForm((s) => ({ ...s, [key]: value }));

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!jobId) return;
    setSubmitting(true);
    setError('');
    try {
      await apiClient.createFaultReport({
        job_id: jobId,
        report_date: form.report_date,
        fault_description: form.fault_description || undefined,
        diagnosis: form.diagnosis || undefined,
        cause_assessment: form.cause_assessment || undefined,
        cause_notes: form.cause_notes || undefined,
        recommendation: form.recommendation || undefined,
        device_value: form.device_value ? parseFloat(form.device_value) : undefined,
        estimated_repair_cost: form.estimated_repair_cost ? parseFloat(form.estimated_repair_cost) : undefined,
        technician_name: form.technician_name || undefined,
        contact_name: form.contact_name || undefined,
        contact_address: form.contact_address || undefined,
        contact_phone: form.contact_phone || undefined,
        contact_email: form.contact_email || undefined,
      });
      navigate('/fault-reports');
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to create fault report');
    } finally {
      setSubmitting(false);
    }
  };

  if (jobLoading) return <Layout><div>Loading...</div></Layout>;

  if (!jobId) {
    return (
      <Layout>
        <div className="max-w-2xl mx-auto">
          <h1 className="text-3xl font-bold mb-6">New Fault Report</h1>
          <div className="bg-white p-6 rounded-lg shadow">
            <TextField
              label="Find by job #, quote #, invoice #, customer, or device"
              value={finderTerm}
              onChange={(e) => setFinderTerm(e.target.value)}
              placeholder="e.g. JB-000123, QT-000045, INV-000067, or a customer name..."
            />
            {finderTerm.trim() && (
              <div className="mt-3 space-y-2">
                {finderResults.length === 0 ? (
                  <p className="text-sm text-gray-500">No matching job, quote, or invoice found.</p>
                ) : (
                  finderResults.map(({ job: j, via }) => (
                    <div
                      key={j.id}
                      onClick={() => setPickedJobId(String(j.id))}
                      className="p-3 bg-gray-50 hover:bg-gray-100 rounded cursor-pointer flex items-center justify-between"
                    >
                      <div>
                        <p className="font-medium">{j.job_number} — {j.customer_name}</p>
                        <p className="text-sm text-gray-600">{j.device_brand} {j.device_model}</p>
                      </div>
                      <span className="text-xs text-gray-500">via {via}</span>
                    </div>
                  ))
                )}
              </div>
            )}
          </div>
        </div>
      </Layout>
    );
  }

  const isNetr =
    form.device_value && form.estimated_repair_cost
      ? parseFloat(form.estimated_repair_cost) >= parseFloat(form.device_value) * 0.8
      : false;

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">Create Fault Report</h1>
        <p className="text-sm text-gray-600 -mt-4 mb-6">
          For insurance claims and formal diagnostic assessments.
        </p>

        {error && <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>}

        <form onSubmit={handleSubmit} className="bg-white p-6 rounded-lg shadow">
          <div className="mb-6 p-4 bg-gray-50 rounded">
            <h2 className="text-lg font-semibold mb-3">Report for</h2>
            <p className="text-gray-800">
              <span className="font-semibold">{job?.customer_name}</span> •{' '}
              <span>{job?.device_brand} {job?.device_model}</span>
              {job?.device_serial_number && <span className="text-gray-500"> (S/N: {job.device_serial_number})</span>}
            </p>
          </div>

          <div className="mb-6">
            <label className="flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
              <input
                type="checkbox"
                checked={showContactOverride}
                onChange={(e) => setShowContactOverride(e.target.checked)}
                disabled={submitting}
              />
              Show a different contact on this report (e.g. an individual within a company account)
            </label>
            {showContactOverride && (
              <div className="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-4 p-4 bg-gray-50 rounded">
                <TextField
                  label="Contact Name"
                  titleCase
                  value={form.contact_name}
                  onChange={(e) => set('contact_name', e.target.value)}
                  placeholder={job?.customer_name || 'Overrides the account name on the PDF'}
                  disabled={submitting}
                />
                <TextField
                  label="Contact Phone"
                  value={form.contact_phone}
                  onChange={(e) => set('contact_phone', e.target.value)}
                  disabled={submitting}
                />
                <TextField
                  label="Contact Address"
                  titleCase
                  value={form.contact_address}
                  onChange={(e) => set('contact_address', e.target.value)}
                  disabled={submitting}
                />
                <TextField
                  label="Contact Email"
                  value={form.contact_email}
                  onChange={(e) => set('contact_email', e.target.value)}
                  disabled={submitting}
                />
              </div>
            )}
          </div>

          <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 gap-4 border-t pt-4">
            <TextField
              label="Report Date"
              type="date"
              value={form.report_date}
              onChange={(e) => set('report_date', e.target.value)}
              disabled={submitting}
            />
            <TextField
              label="Technician Name"
              titleCase
              value={form.technician_name}
              onChange={(e) => set('technician_name', e.target.value)}
              disabled={submitting}
            />
          </div>

          <TextareaField
            label="Fault Description"
            titleCase
            value={form.fault_description}
            onChange={(e) => set('fault_description', e.target.value)}
            rows={3}
            placeholder="What fault was reported / observed..."
            disabled={submitting}
          />

          <TextareaField
            label="Diagnosis"
            titleCase
            value={form.diagnosis}
            onChange={(e) => set('diagnosis', e.target.value)}
            rows={3}
            placeholder="Technical findings from inspection/testing..."
            disabled={submitting}
          />

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <SelectField
              label="Cause Assessment"
              value={form.cause_assessment}
              onChange={(e) => set('cause_assessment', e.target.value)}
              disabled={submitting}
            >
              {CAUSE_OPTIONS.map((o) => (
                <option key={o.value} value={o.value}>{o.label}</option>
              ))}
            </SelectField>
            <TextField
              label="Cause Notes"
              titleCase
              value={form.cause_notes}
              onChange={(e) => set('cause_notes', e.target.value)}
              placeholder="Optional detail..."
              disabled={submitting}
            />
          </div>

          <TextareaField
            label="Recommendation"
            titleCase
            value={form.recommendation}
            onChange={(e) => set('recommendation', e.target.value)}
            rows={2}
            placeholder="e.g. repair, replace, write off..."
            disabled={submitting}
          />

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <TextField
              label="Device Value (ZAR)"
              type="number"
              step="0.01"
              value={form.device_value}
              onChange={(e) => set('device_value', e.target.value)}
              disabled={submitting}
            />
            <TextField
              label="Estimated Repair Cost (ZAR)"
              type="number"
              step="0.01"
              value={form.estimated_repair_cost}
              onChange={(e) => set('estimated_repair_cost', e.target.value)}
              disabled={submitting}
            />
          </div>

          {isNetr && (
            <div className="mb-6 p-3 bg-red-100 border border-red-400 text-red-700 rounded text-sm">
              Repair cost is ≥ 80% of device value — this will be flagged as <strong>Not Economically Repairable</strong>.
            </div>
          )}

          <div className="flex gap-3 border-t pt-4 mt-4">
            <Button type="submit" variant="primary" disabled={submitting} className="flex-1">
              {submitting ? 'Creating...' : 'Create Fault Report'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => navigate(preselectedJobId ? `/jobs/${jobId}` : '/fault-reports')} disabled={submitting}>
              Cancel
            </Button>
          </div>
        </form>
      </div>
    </Layout>
  );
}
