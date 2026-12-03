import { accessNotice } from './AccessNotice';
import type { AdminAccess } from '@/lib/use-admin-access';

const access = (overrides: Partial<AdminAccess> = {}): AdminAccess => ({ ready: true, token: 't', isDummy: false, level: 'edit', ...overrides });

describe('accessNotice', () => {
  it('asks the page to wait until the session is hydrated', () => {
    expect(accessNotice(access({ ready: false }), 'Kasir / POS')).toBe('Memuat...');
  });

  it('asks an unauthenticated visitor to sign in, naming the module', () => {
    expect(accessNotice(access({ token: null }), 'Audit Log')).toBe('Masuk terlebih dahulu untuk membuka Audit Log.');
  });

  it('refuses a role without access to the module', () => {
    expect(accessNotice(access({ level: 'none' }), 'Persediaan')).toBe('Peran Anda tidak memiliki akses ke Persediaan.');
  });

  it('lets the page render in Dummy Mode: simulation is decided per request by the Dummy transport and guarded by the network guard', () => {
    // Regression: a blanket Dummy notice here made POS, Persediaan and Audit Log unusable in Dummy Mode although each is simulated.
    expect(accessNotice(access({ isDummy: true }), 'Kasir / POS')).toBeNull();
    expect(accessNotice(access({ isDummy: true, level: 'read' }), 'Persediaan')).toBeNull();
  });

  it('still enforces sign-in and role in Dummy Mode', () => {
    expect(accessNotice(access({ isDummy: true, token: null }), 'Kasir / POS')).toContain('Masuk terlebih dahulu');
    expect(accessNotice(access({ isDummy: true, level: 'none' }), 'Kasir / POS')).toContain('tidak memiliki akses');
  });

  it('returns null for a normal live session', () => {
    expect(accessNotice(access(), 'Kasir / POS')).toBeNull();
  });
});
