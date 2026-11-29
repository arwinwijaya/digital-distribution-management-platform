'use client';

import { useEffect, useRef, useState } from 'react';
import { createOrderQueue, createDefaultAdapter, type OrderQueue } from '@/lib/offline/order-queue';
import { apiUrl, authHeaders } from '@/lib/api';
import { invalidateOutletOrdersCache } from '@/app/dashboard/api';
import { useDummyStore } from '@/dummy/store';

export function useOrderQueue(token: string, isOnline: boolean, isDummy: boolean) {
  const queueRef = useRef<OrderQueue | null>(null);
  const activeFlush = useRef<Promise<void> | null>(null);
  const [pendingCount, setPendingCount] = useState(0);

  useEffect(() => {
    let mounted = true;
    createDefaultAdapter().then((adapter) => {
      if (mounted) queueRef.current = createOrderQueue(adapter);
    });
    return () => { mounted = false; };
  }, []);

  useEffect(() => {
    if (queueRef.current) {
      queueRef.current.list().then((items) => setPendingCount(items.length));
    }
  }, [isOnline]);

  useEffect(() => {
    const queue = queueRef.current;
    if (!isOnline || !queue || isDummy) return;
    let cancelled = false;
    const flush = async () => {
      // A previous flush may still be persisting the result of an in-flight request.
      if (activeFlush.current) await activeFlush.current;
      if (cancelled || useDummyStore.getState().isDummy) return;
      const run = async () => {
        const result = await queue.flushQueue(async (payload, init) => {
          // Check the live store before EACH dispatch; a flush may outlive a toggle.
          if (cancelled || useDummyStore.getState().isDummy) return null;
          return fetch(apiUrl('/orders'), {
            method: 'POST',
            headers: { ...authHeaders(token), ...(init?.headers as Record<string, string>) },
            body: JSON.stringify(payload),
          });
        });
        if (result.sent > 0) invalidateOutletOrdersCache(token);
        setPendingCount((await queue.list()).length);
      };
      const current = run();
      activeFlush.current = current;
      try {
        await current;
      } finally {
        if (activeFlush.current === current) activeFlush.current = null;
      }
    };
    void flush();
    return () => { cancelled = true; };
  }, [isOnline, token, isDummy]);

  return { queueRef, pendingCount, setPendingCount };
}