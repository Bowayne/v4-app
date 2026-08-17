import { createContext, useContext, useEffect, useState, ReactNode, useCallback } from 'react';
import { apiClient } from '../lib/api';
import { Permissions, EMPTY_PERMISSIONS } from '../lib/permissions';

interface CurrentUser {
  id: number;
  username: string;
  email: string;
  full_name: string;
  role: string;
}

interface AuthContextValue {
  user: CurrentUser | null;
  permissions: Permissions;
  isLoading: boolean;
  refetch: () => void;
  logout: () => void;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<CurrentUser | null>(null);
  const [permissions, setPermissions] = useState<Permissions>(EMPTY_PERMISSIONS);
  const [isLoading, setIsLoading] = useState(true);
  const [tick, setTick] = useState(0);

  const refetch = useCallback(() => setTick((t) => t + 1), []);

  useEffect(() => {
    const token = localStorage.getItem('auth_token');
    // Client-portal accounts have no staff permission set (requireStaffAuth rejects
    // role='client' with a 403) -- skip the fetch entirely on portal routes rather than
    // firing a request that's guaranteed to fail.
    const isPortal = window.location.pathname.startsWith('/v4/portal');
    if (!token || isPortal) {
      setUser(null);
      setPermissions(EMPTY_PERMISSIONS);
      setIsLoading(false);
      return;
    }
    let cancelled = false;
    setIsLoading(true);
    apiClient
      .getMe()
      .then((res) => {
        if (cancelled) return;
        setUser(res.data.data.user);
        setPermissions(res.data.data.permissions);
      })
      .catch(() => {
        if (cancelled) return;
        // Interceptor already handles a 401 redirect -- just fall back to deny-all
        // locally so nothing briefly renders as accessible.
        setUser(null);
        setPermissions(EMPTY_PERMISSIONS);
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [tick]);

  const logout = useCallback(() => {
    localStorage.removeItem('auth_token');
    // Reset the task sidebar's collapsed state so it's always visible again on next login,
    // regardless of whether the previous session left it hidden.
    localStorage.removeItem('task_sidebar_hidden');
    setUser(null);
    setPermissions(EMPTY_PERMISSIONS);
  }, []);

  return (
    <AuthContext.Provider value={{ user, permissions, isLoading, refetch, logout }}>
      {children}
    </AuthContext.Provider>
  );
}

export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth must be used within AuthProvider');
  return ctx;
}
