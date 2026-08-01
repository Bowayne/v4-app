import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button } from '../components/FormFields';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';

export function QuotesListPage() {
  const navigate = useNavigate();
  const [searchTerm, setSearchTerm] = useState('');

  const { data: quotes, isLoading } = useQuery(() =>
    apiClient.getQuotes({ ordering: '-quote_date' })
  );

  const filteredQuotes = useMemo(() => {
    if (!quotes?.results) return [];
    return quotes.results.filter(
      (quote: any) =>
        quote.quote_number?.includes(searchTerm) ||
        quote.customer?.name?.toLowerCase().includes(searchTerm.toLowerCase())
    );
  }, [quotes?.results, searchTerm]);

  const getStatusColor = (status: string) => {
    const colors: Record<string, string> = {
      draft: 'bg-gray-100 text-gray-800',
      sent: 'bg-blue-100 text-blue-800',
      approved: 'bg-green-100 text-green-800',
      declined: 'bg-red-100 text-red-800',
    };
    return colors[status] || 'bg-gray-100 text-gray-800';
  };

  return (
    <Layout>
      <div className="space-y-6">
        <div className="flex items-center justify-between">
          <h1 className="text-3xl font-bold">Quotes</h1>
          <Button
            type="button"
            variant="primary"
            onClick={() => navigate('/jobs')}
          >
            + New Quote
          </Button>
        </div>

        <div className="bg-white p-4 rounded-lg shadow">
          <input
            type="text"
            placeholder="Search by quote number or customer..."
            value={searchTerm}
            onChange={(e) => setSearchTerm(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
        </div>

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading quotes...</div>
        ) : filteredQuotes.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {quotes?.results?.length === 0 ? 'No quotes yet' : 'No matching quotes'}
          </div>
        ) : (
          <div className="grid gap-4">
            {filteredQuotes.map((quote: any) => (
              <div
                key={quote.quote_uuid}
                onClick={() => navigate(`/quotes/${quote.quote_uuid}`)}
                className="bg-white p-6 rounded-lg shadow hover:shadow-lg transition cursor-pointer"
              >
                <div className="grid grid-cols-5 gap-4 items-center">
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Quote #</p>
                    <p className="font-semibold text-lg">{quote.quote_number}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Customer</p>
                    <p className="font-semibold">{quote.customer?.name}</p>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Status</p>
                    <div
                      className={`inline-block px-3 py-1 rounded-full text-sm font-semibold ${getStatusColor(
                        quote.quote_status
                      )}`}
                    >
                      {quote.quote_status}
                    </div>
                  </div>
                  <div>
                    <p className="text-xs text-gray-600 uppercase">Date</p>
                    <p className="font-semibold">
                      {quote.quote_date
                        ? new Date(quote.quote_date).toLocaleDateString()
                        : '-'}
                    </p>
                  </div>
                  <div className="text-right">
                    <p className="text-xs text-gray-600 uppercase">Total</p>
                    <p className="font-bold text-primary text-lg">
                      R {quote.quote_total?.toFixed(2)}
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
