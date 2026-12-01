import { adminGet, adminWrite } from '@/lib/admin-api';

export type AppSettings = {
  company_name: string;
  company_address: string;
  company_phone: string;
  receipt_footer: string;
  receipt_default_paper: 'a4' | '80' | '58';
  /** POS-2A: `unconfigured` keeps POS delivery disabled; it is never treated as free. */
  pos_delivery_fee_mode: 'unconfigured' | 'free' | 'fixed';
  pos_delivery_fee_amount: string;
};
export type DeliveryFeeInput = { pos_delivery_fee_mode: 'free' | 'fixed'; pos_delivery_fee_amount?: string };
export type PaymentMethod = { id: number; code: string; name: string; type: 'cash' | 'transfer' | 'other'; is_active: boolean };

export const PAYMENT_TYPES: readonly { value: PaymentMethod['type']; label: string }[] = [
  { value: 'cash', label: 'Tunai' },
  { value: 'transfer', label: 'Transfer' },
  { value: 'other', label: 'Lainnya' },
];

export const loadSettings = async (token: string): Promise<AppSettings> => (await adminGet<AppSettings>(token, '/admin/settings')).data;
export const saveSettings = async (token: string, input: Partial<AppSettings>): Promise<AppSettings> =>
  (await adminWrite<AppSettings>(token, 'PATCH', '/admin/settings', input)).data;

/** Identity/receipt fields only: the delivery fee has its own explicit save so `unconfigured` is never sent back. */
export const saveIdentity = (token: string, settings: AppSettings): Promise<AppSettings> => {
  const { pos_delivery_fee_mode: _mode, pos_delivery_fee_amount: _amount, ...identity } = settings;
  void _mode; void _amount;
  return saveSettings(token, identity);
};
export const saveDeliveryFee = (token: string, input: DeliveryFeeInput): Promise<AppSettings> => saveSettings(token, input);

export const loadPaymentMethods = async (token: string): Promise<PaymentMethod[]> =>
  (await adminGet<PaymentMethod[]>(token, '/admin/payment-methods')).data;
export const createPaymentMethod = async (token: string, input: Pick<PaymentMethod, 'code' | 'name' | 'type'>): Promise<PaymentMethod> =>
  (await adminWrite<PaymentMethod>(token, 'POST', '/admin/payment-methods', input)).data;
export const updatePaymentMethod = async (token: string, id: number, input: Partial<Pick<PaymentMethod, 'name' | 'type' | 'is_active'>>): Promise<PaymentMethod> =>
  (await adminWrite<PaymentMethod>(token, 'PATCH', `/admin/payment-methods/${id}`, input)).data;
