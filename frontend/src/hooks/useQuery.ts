import { useState, useEffect } from 'react';

interface UseQueryOptions {
  skip?: boolean;
  refetchInterval?: number;
}

export function useQuery<T>(
  queryFn: () => Promise<any>,
  options: UseQueryOptions = {}
) {
  const [data, setData] = useState<T | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (options.skip) {
      setIsLoading(false);
      return;
    }

    const fetchData = async () => {
      try {
        setIsLoading(true);
        const response = await queryFn();
        setData(response.data);
        setError(null);
      } catch (err) {
        setError((err as Error).message || 'An error occurred');
        setData(null);
      } finally {
        setIsLoading(false);
      }
    };

    fetchData();

    if (options.refetchInterval) {
      const interval = setInterval(fetchData, options.refetchInterval);
      return () => clearInterval(interval);
    }
  }, [queryFn, options.skip, options.refetchInterval]);

  return { data, isLoading, error };
}
