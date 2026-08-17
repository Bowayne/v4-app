import { ReactNode } from 'react';
import { useAuth } from '../contexts/AuthContext';
import { hasTab, canOnRecord } from '../lib/permissions';

interface PermissionGateProps {
  children: ReactNode;
  // Either check a tab, or check a resource action (optionally against a specific
  // record's owner) -- pass one or the other, not both.
  tab?: string;
  resource?: string;
  action?: string;
  recordOwnerId?: number | null;
  fallback?: ReactNode;
}

// Renders children only if the current user is allowed; otherwise renders `fallback`
// (default null). This is UI convenience, not the security boundary -- the backend
// enforces the same rule independently on every request.
export function PermissionGate({ children, tab, resource, action, recordOwnerId, fallback = null }: PermissionGateProps) {
  const { user, permissions } = useAuth();

  let allowed = true;
  if (tab) {
    allowed = hasTab(permissions, tab);
  } else if (resource && action) {
    allowed = canOnRecord(permissions, resource, action, recordOwnerId, user?.id);
  }

  return <>{allowed ? children : fallback}</>;
}
