import { accessNotice } from './AccessNotice';
import type { AdminAccess } from '@/lib/use-admin-access';

const access = (overrides: Partial<AdminAccess> = {}): AdminAccess => ({ ready: true, token: 't', isDummy: false, level: 'edit', rbacStatus: 'ready', ...overrides });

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

  describe('a missing permission map is only "no access" once the server has answered', () => {
    it('shows a loading message, not a denial, while /auth/me is pending or not yet asked', () => {
      expect(accessNotice(access({ level: 'none', rbacStatus: 'loading' }), 'Persediaan')).toBe('Memuat hak akses...');
      expect(accessNotice(access({ level: 'none', rbacStatus: 'idle' }), 'Persediaan')).toBe('Memuat hak akses...');
    });

    it('shows a recoverable error, not a denial, when /auth/me failed (429, 5xx, network)', () => {
      const message = accessNotice(access({ level: 'none', rbacStatus: 'error' }), 'Persediaan');
      expect(message).toContain('belum dapat dimuat');
      expect(message).not.toContain('tidak memiliki akses');
    });

    it('asks to sign in again when the session was rejected', () => {
      expect(accessNotice(access({ level: 'none', rbacStatus: 'unauthenticated' }), 'Persediaan')).toContain('Masuk kembali');
    });

    it('does not hide a page whose permission is already known just because a later refresh failed', () => {
      expect(accessNotice(access({ level: 'read', rbacStatus: 'error' }), 'Persediaan')).toBeNull();
    });
  });
});
