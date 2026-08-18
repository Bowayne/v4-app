import { useState, useEffect } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { TextField, SelectField, TextareaField, Button } from '../components/FormFields';
import { DocumentActions } from '../components/DocumentActions';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatPdfFilename } from '../lib/format';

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

export function EditFaultReportPage() {
  const { reportId } = useParams<{ reportId: string }>();
  const navigate = useNavigate();

  const { data: report, isLoading } = useQuery<any>(() => apiClient.getFaultReport(reportId!), [reportId]);

  const [form, setForm] = useState({
    report_date: '',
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
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!report) return;
    setForm({
      report_date: report.report_date || '',
      fault_description: report.fault_description || '',
      diagnosis: report.diagnosis || '',
      cause_assessment: report.cause_assessment || '',
      cause_notes: report.cause_notes || '',
      recommendation: report.recommendation || '',
      device_value: report.device_value != null ? String(report.device_value) : '',
      estimated_repair_cost: report.estimated_repair_cost != null ? String(report.estimated_repair_cost) : '',
      technician_name: report.technician_name || '',
      contact_name: report.contact_name || '',
      contact_address: report.contact_address || '',
      contact_phone: report.contact_phone || '',
      contact_email: report.contact_email || '',
    });
  }, [report]);

  const set = (key: string, value: string) => setForm((s) => ({ ...s, [key]: value }));

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setSubmitting(true);
    setError('');
    try {
      await apiClient.updateFaultReport(reportId!, {
        report_date: form.report_date,
        fault_description: form.fault_description || null,
        diagnosis: form.diagnosis || null,
        cause_assessment: form.cause_assessment || null,
        cause_notes: form.cause_notes || null,
        recommendation: form.recommendation || null,
        device_value: form.device_value ? parseFloat(form.device_value) : null,
        estimated_repair_cost: form.estimated_repair_cost ? parseFloat(form.estimated_repair_cost) : null,
        technician_name: form.technician_name || null,
        contact_name: form.contact_name || null,
        contact_address: form.contact_address || null,
        contact_phone: form.contact_phone || null,
        contact_email: form.contact_email || null,
      });
      navigate('/fault-reports');
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save fault report');
    } finally {
      setSubmitting(false);
    }
  };

  const handleDelete = async () => {
    if (!window.confirm(`Delete fault report ${report.report_number}? This cannot be undone.`)) return;
    setSubmitting(true);
    setError('');
    try {
      await apiClient.deleteFaultReport(reportId!);
      navigate('/fault-reports');
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to delete fault report');
      setSubmitting(false);
    }
  };

  const isNetr =
    form.device_value && form.estimated_repair_cost
      ? parseFloat(form.estimated_repair_cost) >= parseFloat(form.device_value) * 0.8
      : false;

  if (isLoading || !report) return <Layout><div>Loading...</div></Layout>;

  return (
    <Layout>
      <div className="max-w-4xl mx-auto">
        <div className="flex items-center justify-between mb-2">
          <h1 className="text-3xl font-bold">Edit Fault Report {report.report_number}</h1>
          <DocumentActions
            fetchPdf={() => apiClient.getFaultReportPdf(reportId!)}
            pdfUrl={`/api/v4/fault_reports/${reportId}/pdf?token=${localStorage.getItem('auth_token') || ''}`}
            filename={formatPdfFilename(report.customer_name, report.report_number, report.stock_code)}
          />
        </div>
        <p className="text-sm text-gray-600 -mt-1 mb-6">
          {report.customer_name} • {report.device_brand} {report.device_model}
          {report.device_serial_number && <span className="text-gray-500"> (S/N: {report.device_serial_number})</span>}
          {' • '}Job {report.job_number}
        </p>

        {error && <div className="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>}

        <form onSubmit={handleSubmit} className="bg-white p-6 rounded-lg shadow">
          <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 gap-4">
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

          <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 gap-4 p-4 bg-gray-50 rounded">
            <TextField
              label="Contact Name"
              titleCase
              value={form.contact_name}
              onChange={(e) => set('contact_name', e.target.value)}
              placeholder={report.customer_name}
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

          <TextareaField
            label="Fault Description"
            titleCase
            value={form.fault_description}
            onChange={(e) => set('fault_description', e.target.value)}
            rows={3}
            disabled={submitting}
          />

          <TextareaField
            label="Diagnosis"
            titleCase
            value={form.diagnosis}
            onChange={(e) => set('diagnosis', e.target.value)}
            rows={3}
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
              disabled={submitting}
            />
          </div>

          <TextareaField
            label="Recommendation"
            titleCase
            value={form.recommendation}
            onChange={(e) => set('recommendation', e.target.value)}
            rows={2}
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
              {submitting ? 'Saving...' : 'Save Changes'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => navigate('/fault-reports')} disabled={submitting}>
              Cancel
            </Button>
            <Button type="button" variant="danger" onClick={handleDelete} disabled={submitting}>
              Delete
            </Button>
          </div>
        </form>
      </div>
    </Layout>
  );
}
