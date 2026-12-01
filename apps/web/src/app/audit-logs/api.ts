import { adminGet, type ListMeta } from '@/lib/admin-api';

export type AuditEvent = {
  id: number;
  action: string;
  entity_type: string;
  entity_id: string | null;
  result: string;
  summary: Record<string, string | number | boolean | null> | null;
  created_at: string;
  user: { id: number; name: string; role: string } | null;
};

export async function loadAuditLogs(token: string, page: number, filters: { action?: string; entity_type?: string }): Promise<{ rows: AuditEvent[]; meta?: ListMeta }> {
  const query = new URLSearchParams({ page: String(page), limit: '25' });
  if (filters.action?.trim()) query.set('action', filters.action.trim());
  if (filters.entity_type?.trim()) query.set('entity_type', filters.entity_type.trim());
  const result = await adminGet<AuditEvent[]>(token, `/admin/audit-logs?${query}`);
  return { rows: result.data, meta: result.meta };
}
