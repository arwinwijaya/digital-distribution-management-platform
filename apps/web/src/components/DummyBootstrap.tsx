'use client';

/**
 * Registers the dummy-mode generator once at client mount.
 * Safe to import in any component tree — idempotent by contract.
 */
import { installDummy } from '@/dummy/install';
import { installDummyNetworkGuard } from '@/dummy/network-guard';

// Register immediately at module evaluation (runs once during hydration).
installDummy();
installDummyNetworkGuard();

/** No-op render — purely side-effectful. */
export default function DummyBootstrap() {
  return null;
}
