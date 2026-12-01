import { adminGet, adminWrite } from '@/lib/admin-api';

export type SalesChannel = {
  id: number;
  code: string;
  name: string;
  type: string;
  description: string | null;
  address: string | null;
  contact: string | null;
  is_active: boolean;
};
export type SalesChannelInput = Partial<Omit<SalesChannel, 'id'>>;

export const CHANNEL_TYPES: readonly { value: string; label: string }[] = [
  { value: 'pos_pusat', label: 'POS Pusat' },
  { value: 'offline_store', label: 'Toko Offline' },
  { value: 'marketplace', label: 'Marketplace' },
  { value: 'direct_sales', label: 'Penjualan Langsung' },
  { value: 'whatsapp', label: 'WhatsApp' },
  { value: 'distributor', label: 'Distributor' },
  { value: 'other', label: 'Lainnya' },
];

export const loadSalesChannels = async (token: string): Promise<SalesChannel[]> =>
  (await adminGet<SalesChannel[]>(token, '/admin/sales-channels')).data;

export const createSalesChannel = async (token: string, input: SalesChannelInput): Promise<SalesChannel> =>
  (await adminWrite<SalesChannel>(token, 'POST', '/admin/sales-channels', input)).data;

export const updateSalesChannel = async (token: string, id: number, input: SalesChannelInput): Promise<SalesChannel> =>
  (await adminWrite<SalesChannel>(token, 'PATCH', `/admin/sales-channels/${id}`, input)).data;

export const deleteSalesChannel = async (token: string, id: number): Promise<{ message?: string }> => {
  const result = await adminWrite<SalesChannel | null>(token, 'DELETE', `/admin/sales-channels/${id}`);
  return { message: result.message };
};
