import { act, renderHook, waitFor } from '@testing-library/react';
import { useDummyStore } from '@/dummy/store';
import { createOrderQueue, LocalStorageAdapter } from '@/lib/offline/order-queue';
import { useOrderQueue } from './useOrderQueue';

jest.mock('@/lib/offline/order-queue', () => {
  const real = jest.requireActual<typeof import('@/lib/offline/order-queue')>('@/lib/offline/order-queue');
  return { ...real, createDefaultAdapter: async () => new real.LocalStorageAdapter() };
});

it.each([false, true])('pauses and resumes queued orders without duplicates (early resume: %s)', async (earlyResume) => {
  useDummyStore.getState().reset();
  const queue = createOrderQueue(new LocalStorageAdapter());
  await queue.clear();
  const first = { items: [{ product_id: 1, quantity: 1 }], idempotency_key: 'first' };
  const second = { items: [{ product_id: 2, quantity: 1 }], idempotency_key: 'second' };
  await queue.enqueue(first);
  await queue.enqueue(second);
  const success = { status: 201 } as Response;
  let resolveFirst!: (response: Response) => void;
  const pending = new Promise<Response>((resolve) => { resolveFirst = resolve; });
  const originalFetch = global.fetch;
  const fetchMock = jest.fn().mockReturnValueOnce(pending).mockResolvedValue(success);
  global.fetch = fetchMock;

  try {
    const { result, rerender } = renderHook(
      ({ online }) => useOrderQueue('test-token', online, useDummyStore((state) => state.isDummy)),
      { initialProps: { online: false } },
    );
    await waitFor(() => expect(result.current.queueRef.current).not.toBeNull());
    const flush = jest.spyOn(result.current.queueRef.current!, 'flushQueue');
    rerender({ online: true });
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));

    act(() => useDummyStore.getState().toggle());
    if (earlyResume) {
      act(() => useDummyStore.getState().toggle());
      expect(fetchMock).toHaveBeenCalledTimes(1);
    }
    await act(async () => {
      resolveFirst(success);
      expect(await flush.mock.results[0].value).toMatchObject({ sent: 1, failed: 0 });
    });

    if (!earlyResume) {
      expect(fetchMock).toHaveBeenCalledTimes(1);
      expect((await queue.list()).map((item) => item.payload)).toEqual([second]);
      expect(result.current.pendingCount).toBe(1);
      act(() => useDummyStore.getState().toggle());
    }
    await waitFor(() => expect(result.current.pendingCount).toBe(0));
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(fetchMock.mock.calls.map(([, init]) => JSON.parse(init.body))).toEqual([first, second]);
    expect(fetchMock.mock.calls.map(([, init]) => init.headers['Idempotency-Key'])).toEqual(['first', 'second']);
    expect(await queue.list()).toEqual([]);
  } finally {
    global.fetch = originalFetch;
    await queue.clear();
    useDummyStore.getState().reset();
  }
});
