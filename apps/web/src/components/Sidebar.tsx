'use client';

import Link from 'next/link';
import { useEffect, useState } from 'react';
import { usePathname } from 'next/navigation';
import { apiUrl, authHeaders, getStoredToken } from '@/lib/api';
import { useDummyStore } from '@/dummy/store';
import { useRbacStore } from '@/store/useRbacStore';
import type { RbacLevel } from '@/dummy/rbac';
import NavIcon from '@/components/NavIcon';
import { isNavigationItemActive, resolveNavigationHref, visibleNavigation } from '@/lib/navigation';

type SidebarAuth = { role: string | null; authResolved: boolean; authenticated: boolean };
type AuthChangeDetail = { token?: string | null; role?: string | null };

type MeResponse = { role: string | null; rbac: Record<string, RbacLevel> | null };

async function fetchCurrentMe(token: string): Promise<MeResponse> {
  const response = await fetch(apiUrl('/auth/me'), { headers: authHeaders(token) });
  if (!response.ok) return { role: null, rbac: null };
  const body = await response.json();
  return { role: body?.data?.role ?? null, rbac: body?.data?.rbac ?? null };
}

function authChangeDetail(event: Event): { token: string | null; hintedRole?: string | null } {
  const detail = (event as CustomEvent<AuthChangeDetail>).detail;
  return {
    token: detail?.token === undefined ? getStoredToken() : detail.token,
    hintedRole: detail?.role,
  };
}

/**
 * Resolves the caller's role AND hydrates the RBAC store from `/auth/me`.
 *
 * The store is the single source of menu visibility; the server remains
 * authoritative (a hinted role renders immediately, then is reconciled).
 */
function createRoleSynchronizer(
  setRole: (role: string | null) => void,
  setAuthResolved: (resolved: boolean) => void,
  isActive: () => boolean,
) {
  let requestId = 0;
  return (token: string | null, hintedRole?: string | null) => {
    const currentRequest = ++requestId;
    if (!token) {
      setRole(null);
      useRbacStore.getState().reset();
      setAuthResolved(true);
      return;
    }

    // Show the login response immediately, then let the server remain authoritative.
    setRole(hintedRole ?? null);
    setAuthResolved(Boolean(hintedRole));
    fetchCurrentMe(token)
      .then(({ role, rbac }) => {
        if (isActive() && currentRequest === requestId) {
          setRole(role);
          useRbacStore.getState().hydrateFromMe(rbac, role);
          setAuthResolved(true);
        }
      })
      .catch(() => {
        if (isActive() && currentRequest === requestId) {
          setRole(null);
          useRbacStore.getState().reset();
          setAuthResolved(true);
        }
      });
  };
}

function useSidebarAuth(): SidebarAuth {
  const [role, setRole] = useState<string | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [authenticated, setAuthenticated] = useState(false);

  useEffect(() => {
    let active = true;

    // Dummy ON resolves the role offline (from localStorage); dummy OFF asks /auth/me.
    const isDummy = useDummyStore.getState().isDummy;
    const syncRole = createRoleSynchronizer(setRole, setAuthResolved, () => active);

    const handleToken = (token: string | null, hintedRole?: string | null) => {
      if (!active) return;
      setAuthenticated(Boolean(token));
      if (isDummy) {
        const dummyRole = hintedRole ?? localStorage.getItem('ddp_role');
        setRole(dummyRole);
        // Dummy hydration is pure — `hydrateFromMe` reads the dummy matrix.
        useRbacStore.getState().hydrateFromMe(null, dummyRole);
        setAuthResolved(true);
        return;
      }
      syncRole(token, hintedRole);
    };

    const handleAuthChange = (event: Event) => {
      const { token, hintedRole } = authChangeDetail(event);
      handleToken(token, hintedRole);
    };
    const handleStorageChange = (event: StorageEvent) => {
      if (event.key === 'ddp_token') handleToken(event.newValue);
    };

    handleToken(getStoredToken());
    window.addEventListener('ddp-auth-change', handleAuthChange);
    window.addEventListener('storage', handleStorageChange);
    return () => {
      active = false;
      window.removeEventListener('ddp-auth-change', handleAuthChange);
      window.removeEventListener('storage', handleStorageChange);
    };
  }, []);

  // Note: logout in Topbar does a full page reload, so no in-tab event is needed
  // to clear the menus — remounting with no token empties them.
  return { role, authResolved, authenticated };
}

function SidebarNavigation({ pathname, role, authResolved, authenticated, collapsed, onClose }: { pathname: string; role: string | null; authResolved: boolean; authenticated: boolean; collapsed: boolean; onClose?: () => void }) {
  // Subscribe to the store so visibility re-renders once hydration lands.
  const map = useRbacStore((state) => state.map);
  const groups = !authResolved || !authenticated ? [] : visibleNavigation(map, role);
  return <nav aria-label="Menu utama" className="flex-1 overflow-y-auto slim-scroll px-2 py-3">
    {groups.map((group) => <div key={group.id} className="mb-3" data-menu-group={group.id}>
      <h2 className={collapsed ? 'sr-only' : 'px-3 pb-1 text-[10.5px] font-semibold uppercase tracking-wider text-gray-400'}>{group.label}</h2>
      {collapsed && <div className="mx-3 mb-1 border-t border-gray-100" aria-hidden />}
      <ul className="space-y-0.5">
        {group.items.map((entry) => {
          const href = resolveNavigationHref(entry, role);
          const isActive = isNavigationItemActive(entry, pathname);
          return <li key={entry.id}>
            <Link href={href} onClick={onClose} title={collapsed ? entry.label : undefined} aria-label={collapsed ? entry.label : undefined} aria-current={isActive ? 'page' : undefined} data-menu-id={entry.id}
              className={`flex h-9 items-center gap-2.5 rounded-md px-3 text-[13px] font-medium transition-colors duration-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 ${collapsed ? 'justify-center px-0' : ''} ${isActive ? 'bg-primary-50 text-primary-700 shadow-[inset_3px_0_0_0] shadow-primary-600' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'}`}>
              <NavIcon name={entry.icon} />
              {!collapsed && <span className="truncate">{entry.label}</span>}
              {!collapsed && entry.availability === 'unavailable' && <span aria-hidden="true" className="ml-auto rounded bg-gray-100 px-1.5 py-0.5 text-[9.5px] font-medium uppercase text-gray-500">Belum aktif</span>}
            </Link>
          </li>;
        })}
      </ul>
    </div>)}
  </nav>;
}

function SidebarBrand({ collapsed }: { collapsed: boolean }) {
  return <div className={`flex h-14 shrink-0 items-center gap-2.5 border-b border-gray-100 ${collapsed ? 'justify-center px-0' : 'px-4'}`}>
    <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-600 text-sm font-bold text-white">D</div>
    {!collapsed && <span className="text-[15px] font-semibold text-gray-900 truncate">Digital Dist.</span>}
  </div>;
}

function SidebarFooter({ collapsed, onToggleCollapse }: { collapsed: boolean; onToggleCollapse?: () => void }) {
  return <div className="shrink-0 border-t border-gray-100 px-3 py-2">
    {onToggleCollapse && <button type="button" onClick={onToggleCollapse} aria-label={collapsed ? 'Perluas sidebar' : 'Ciutkan sidebar'} aria-expanded={!collapsed} title={collapsed ? 'Perluas sidebar' : 'Ciutkan sidebar'}
      className="hidden h-8 w-full items-center justify-center gap-2 rounded-md text-[12px] text-gray-500 hover:bg-gray-50 hover:text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 lg:flex">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.75} strokeLinecap="round" strokeLinejoin="round" className={`h-4 w-4 ${collapsed ? 'rotate-180' : ''}`} aria-hidden><path d="M15 6l-6 6 6 6" /></svg>
      {!collapsed && <span>Ciutkan</span>}
    </button>}
    {!collapsed && <p className="mt-1 text-[10.5px] text-gray-400 leading-tight">Digital Distribution<br />Management Platform</p>}
  </div>;
}

export default function Sidebar({ onClose, collapsed = false, onToggleCollapse }: { onClose?: () => void; collapsed?: boolean; onToggleCollapse?: () => void }) {
  const pathname = usePathname();
  const { role, authResolved, authenticated } = useSidebarAuth();

  return <aside className={`fixed inset-y-0 left-0 z-40 flex flex-col bg-white border-r border-gray-200 shadow-sidebar ${collapsed ? 'w-[68px]' : 'w-60'}`}>
    <SidebarBrand collapsed={collapsed} />
    <SidebarNavigation pathname={pathname} role={role} authResolved={authResolved} authenticated={authenticated} collapsed={collapsed} onClose={onClose} />
    <SidebarFooter collapsed={collapsed} onToggleCollapse={onToggleCollapse} />
  </aside>;
}
