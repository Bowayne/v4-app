import { useEffect, useRef } from 'react';
import { useSearchParams } from 'react-router-dom';

// Keeps a list page's search term, page number, and scroll position stable
// across navigation to a detail view and back — the user's place is never lost.
export function usePreservedListState() {
  const [searchParams, setSearchParams] = useSearchParams();
  const scrollKey = `list-scroll:${window.location.pathname}`;
  const restored = useRef(false);

  const search = searchParams.get('q') || '';
  const page = parseInt(searchParams.get('page') || '1', 10);

  const setSearch = (value: string) => {
    const next = new URLSearchParams(searchParams);
    if (value) next.set('q', value);
    else next.delete('q');
    next.set('page', '1');
    setSearchParams(next, { replace: true });
  };

  const setPage = (value: number) => {
    const next = new URLSearchParams(searchParams);
    next.set('page', String(value));
    setSearchParams(next, { replace: true });
  };

  // Restore scroll position once data has had a chance to render
  useEffect(() => {
    if (restored.current) return;
    const saved = sessionStorage.getItem(scrollKey);
    if (saved) {
      requestAnimationFrame(() => window.scrollTo(0, parseInt(saved, 10)));
    }
    restored.current = true;
  }, [scrollKey]);

  useEffect(() => {
    const handleScroll = () => sessionStorage.setItem(scrollKey, String(window.scrollY));
    window.addEventListener('scroll', handleScroll);
    return () => window.removeEventListener('scroll', handleScroll);
  }, [scrollKey]);

  return { search, setSearch, page, setPage };
}
