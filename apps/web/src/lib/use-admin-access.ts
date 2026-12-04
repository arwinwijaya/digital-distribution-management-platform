'use client';

import { useEffect, useState } from 'react';
import { getStoredToken } from '@/lib/api';
import { useDummyStore } from '@/dummy/store';
import { useRbacStore, type RbacStatus } from '@/store/useRbacStore';

export type AdminAccess = {
  ready: boolean;
  token: string | null;
  isDummy: boolean;
  /** RBAC level for `menuKey` (UI hint only — the API enforces it). */
  level: 'none' | 'read' | 'edit';
  /** Whether `level` is a real server answer. Only `ready` makes `level === 'none'` a permission decision. */
  rbacStatus: RbacStatus;
};

/** Token + dummy flag + RBAC level for one menu key, hydrated after mount (SSR-safe). */
export function useAdminAccess(menuKey: string): AdminAccess {
  const [token, setToken] = useState<string | null>(null);
  const [ready, setReady] = useState(false);
  const isDummy = useDummyStore((state) => state.isDummy);
  const level = useRbacStore((state) => state.map?.[menuKey] ?? 'none');
  const rbacStatus = useRbacStore((state) => state.status);

  useEffect(() => {
    setToken(getStoredToken());
    setReady(true);
  }, []);

  return { ready, token, isDummy, level: level as AdminAccess['level'], rbacStatus };
}
