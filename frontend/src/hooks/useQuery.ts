import { useState, useEffect, useRef } from 'react';

interface UseQueryOptions {
  skip?: boolean;
  refetchInterval?: number;
}

export function useQuery<T>(
  queryFn: () => Promise<any>,
  deps: any[] = [],
  options: UseQueryOptions = {}
) {
  const [data, setData] = useState<T | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [isFetching, setIsFetching] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [refetchTick, setRefetchTick] = useState(0);

  // Keep the latest closure without making it a re-render-triggering dependency
  const queryFnRef = useRef(queryFn);
  queryFnRef.current = queryFn;

  useEffect(() => {
    if (options.skip) {
      setIsLoading(false);
      setIsFetching(false);
      return;
    }

    let cancelled = false;

    const fetchData = async () => {
      try {
        if (data === null) {
          setIsLoading(true);
        }
        setIsFetching(true);
        const response = await queryFnRef.current();
        if (cancelled) return;
        // PHP backend wraps every payload as { success, message, data, pagination? }
        setData(response.data?.data ?? response.data);
        setError(null);
      } catch (err: any) {
        if (cancelled) return;
        setError(err?.response?.data?.message || (err as Error).message || 'An error occurred');
        if (data === null) setData(null);
      } finally {
        if (!cancelled) {
          setIsLoading(false);
          setIsFetching(false);
        }
      }
    };

    fetchData();

    let interval: ReturnType<typeof setInterval> | undefined;
    if (options.refetchInterval) {
      interval = setInterval(fetchData, options.refetchInterval);
    }

    return () => {
      cancelled = true;
      if (interval) clearInterval(interval);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [options.skip, options.refetchInterval, refetchTick, ...deps]);

  const refetch = () => setRefetchTick((t) => t + 1);

  return { data, isLoading, isFetching, error, refetch };
}
