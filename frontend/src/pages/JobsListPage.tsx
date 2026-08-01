import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

export function JobsListPage() {
  const navigate = useNavigate();
  const [searchTerm, setSearchTerm] = useState('');

  const { data: jobs, isLoading } = useQuery(() =>
    apiClient.getJobs({ ordering: '-intake_date' })
  );

  const filteredJobs = useMemo(() => {
    if (!jobs?.results) return [];
    return jobs.results.filter(
      (job: any) =>
        job.customer?.name?.toLowerCase().includes(searchTerm.toLowerCase()) ||
        job.device?.brand?.toLowerCase().includes(searchTerm.toLowerCase()) ||
        job.device?.model?.toLowerCase().includes(searchTerm.toLowerCase())
    );
  }, [jobs?.results, searchTerm]);

  const getStatusColor = (status: string) => {
    const colors: Record<string, string> = {
      intake: 'bg-yellow-100 text-yellow-800',
      diagnosis: 'bg-blue-100 text-blue-800',
      'in-progress': 'bg-orange-100 text-orange-800',
      completed: 'bg-green-100 text-green-800',
      invoiced: 'bg-purple-100 text-purple-800',
      paid: 'bg-green-100 text-green-800',
      void: 'bg-red-100 text-red-800',
    };
    return colors[status] || 'bg-gray-100 text-gray-800';
  };

  return (
    <Layout>
      <div className="space-y-6">
        <div className="flex items-center justify-between">
          <h1 className="text-3xl font-bold">Jobs</h1>
          <Button
            type="button"
            variant="primary"
            onClick={() => navigate('/jobs/new')}
          >
            + New Job
          </Button>
        </div>

        <div className="bg-white p-4 rounded-lg shadow">
          <input
            type="text"
            placeholder="Search by customer name, brand, or model..."
            value={searchTerm}
            onChange={(e) => setSearchTerm(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
        </div>

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading jobs...</div>
        ) : filteredJobs.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {jobs?.results?.length === 0 ? 'No jobs yet' : 'No matching jobs'}
          </div>
        ) : (
          <div className="grid gap-4">
            {filteredJobs.map((job: any) => (
              <div
                key={job.job_uuid}
                onClick={() => navigate(`/jobs/${job.job_uuid}`)}
                className="bg-white p-6 rounded-lg shadow hover:shadow-lg transition cursor-pointer"
              >
                <div className="grid grid-cols-4 gap-4 items-start">
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Customer</p>
                    <p className="font-semibold">{job.customer?.name}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Device</p>
                    <p className="font-semibold">
                      {job.device?.brand} {job.device?.model}
                    </p>
                    <p className="text-sm text-gray-600">{job.device?.serial_number}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Status</p>
                    <div
                      className={`inline-block px-3 py-1 rounded-full text-sm font-semibold ${getStatusColor(
                        job.job_status
                      )}`}
                    >
                      {job.job_status}
                    </div>
                  </div>
                  <div className="text-right">
                    <p className="text-xs text-gray-600 uppercase">Intake Date</p>
                    <p className="font-semibold">
                      {job.intake_date
                        ? new Date(job.intake_date).toLocaleDateString()
                        : '-'}
                    </p>
                  </div>
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    </Layout>
  );
}
