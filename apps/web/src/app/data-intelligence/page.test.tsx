/**
 * Test: admin page consumes shared API contract and retains table fallback.
 * Expected RED: page/API client/components do not exist yet.
 */
import React from 'react';
import '@testing-library/jest-dom';
import { render, screen, waitFor, act, within } from '@testing-library/react';

import { useDummyStore } from '@/dummy/store';
import { installDummy } from '@/dummy/install';

jest.mock('@/components/data-intelligence/GeoMap', () => {
  const React = require('react');
  return {
    __esModule: true,
    default: ({ points, onSelectOutlet }: { points: Array<{ outlet_id: number; outlet_name: string; filteredOrders?: number }>; onSelectOutlet?: (point: unknown) => void }) => (
      <div aria-label="Daftar outlet peta">
        {points.map((point) => (
          <div key={point.outlet_id}>
            <button type="button" onClick={() => onSelectOutlet?.(point)}>
              {point.outlet_name}
            </button>
            <span data-testid={`marker-count-${point.outlet_id}`}>{point.filteredOrders ?? 'legacy'}</span>
          </div>
        ))}
      </div>
    ),
  };
});

const mockGetStoredToken = jest.fn(() => 'test-token');
const mockClearStoredToken = jest.fn();
jest.mock('@/lib/api', () => ({
  apiUrl: (p: string) => `http://localhost:8000/api${p}`,
  authHeaders: (token: string) => ({ Authorization: `Bearer ${token}` }),
  getStoredToken: (...args: unknown[]) => (mockGetStoredToken as (...a: unknown[]) => string | null)(...args),
  clearStoredToken: (...args: unknown[]) => mockClearStoredToken(...args),
}));

const geographicResponse = {
  status: 'success',
  data: {
    table: [
      { territory: 'Jakarta Selatan', sales: '150000.00', orders: 12, outlets: 3 },
      { territory: 'Unassigned', sales: '25000.00', orders: 2, outlets: 1 },
    ],
    map_points: [
      { outlet_id: 1, outlet_name: 'Outlet A', territory: 'Jakarta Selatan', latitude: -6.2, longitude: 106.8, orders: 5, sales: '50000.00' },
    ],
    snapshot_version: 7,
    window: { start: '2026-08-16', end: '2026-09-14', timezone: 'Asia/Jakarta' },
  },
};

const supplierResponse = {
  status: 'success',
  data: {
    suppliers: [
      {
        supplier_id: 1,
        supplier_name: 'Supplier A',
        status: 'ok',
        fulfillment: { numerator: 10, denominator: 12, ratio: 0.8333 },
        on_time: { numerator: 9, denominator: 10, ratio: 0.9, eligible: 10, excluded: 2 },
        catalog: { numerator: 15, denominator: 18, ratio: 0.8333 },
        weighted_score: 0.85,
      },
    ],
    snapshot_version: 7,
    window: { start: '2026-08-16', end: '2026-09-14', timezone: 'Asia/Jakarta' },
  },
};

const stockResponse = {
  status: 'success',
  data: {
    items: [
      {
        product_id: 1,
        product_name: 'Product Alpha',
        sku: 'SKU-001',
        supplier_id: 1,
        lead_time_days: 7,
        available_stock: 20,
        total_demand: 60,
        average_daily_demand: 2,
        lead_time_demand: 14,
        reorder_quantity: 0,
        has_warning: false,
        status: 'ok',
      },
      {
        product_id: 2,
        product_name: 'Product Beta',
        sku: 'SKU-002',
        supplier_id: 1,
        lead_time_days: 5,
        available_stock: 3,
        total_demand: 50,
        average_daily_demand: 1.6667,
        lead_time_demand: 8.3333,
        reorder_quantity: 6,
        has_warning: true,
        status: 'reorder',
      },
    ],
    snapshot_version: 7,
    window: { start: '2026-08-16', end: '2026-09-14', timezone: 'Asia/Jakarta' },
  },
};

const recommendationMeasurementResponse = {
  status: 'success',
  data: {
    funnel: [
      { step: 'displayed', count: 120 },
      { step: 'clicked', count: 30 },
      { step: 'cart', count: 12 },
      { step: 'purchased', count: 6 },
    ],
    rates: {
      clicked_rate: 0.25,
      cart_rate: 0.4,
      purchased_rate: 0.5,
      overall_conversion_rate: 0.05,
    },
    attribution: { method: 'order_match' },
    snapshot_version: 7,
    window: { start: '2026-08-16', end: '2026-09-14', timezone: 'Asia/Jakarta' },
  },
};

const forecastMeasurementResponse = {
  status: 'success',
  data: {
    status: 'target_achieved',
    wape: '0.2000',
    accuracy: 0.8,
    accuracy_percent: 80.0,
    actual_days: 30,
    minimum_required_days: 30,
    target_achieved: true,
    target: 'accuracy_strictly_above_70_percent',
    snapshot_version: 7,
    window: { start: '2026-08-16', end: '2026-09-14', timezone: 'Asia/Jakarta' },
    note: 'OK',
  },
};

// Mutable geographic payload so each test can drive one empty-state scenario.
let geographicPayload: unknown = geographicResponse.data;

function makeV2Point(overrides: Record<string, unknown> = {}) {
  return {
    outlet_id: 11,
    outlet_name: 'Outlet A',
    territory: 'Jakarta Selatan',
    latitude: -6.2,
    longitude: 106.8,
    plottable: true,
    orders: 4,
    sales: '40000.00',
    orders_by_status: { New: 4, Confirmed: 0, Delivered: 0, 'Partially Paid': 0 },
    sales_by_status: { New: '40000.00', Confirmed: '0.00', Delivered: '0.00', 'Partially Paid': '0.00' },
    daily_by_status: [
      {
        date: '2026-09-14',
        counts: { New: 4, Confirmed: 0, Delivered: 0, 'Partially Paid': 0 },
        sales: { New: '40000.00', Confirmed: '0.00', Delivered: '0.00', 'Partially Paid': '0.00' },
      },
    ],
    ...overrides,
  };
}

function geographicPayloadWith(map_points: unknown[], extra: Record<string, unknown> = {}) {
  return {
    table: [{ territory: 'Jakarta Selatan', sales: '40000.00', orders: 4, outlets: 1 }],
    map_points,
    snapshot_version: 7,
    window: { start: '2026-08-16', end: '2026-09-14', timezone: 'Asia/Jakarta' },
    ...extra,
  };
}

function mockFetchForSuccess() {
  const fetchSpy = jest.fn(async (url: RequestInfo) => {
    const urlString = String(url);
    let body: unknown;
    if (urlString.includes('/admin/analytics/geographic')) body = geographicResponse;
    else if (urlString.includes('/admin/analytics/measurement/forecasts')) body = forecastMeasurementResponse;
    else if (urlString.includes('/admin/analytics/measurement/recommendations')) body = recommendationMeasurementResponse;
    else if (urlString.includes('/admin/analytics/stock-planning')) body = stockResponse;
    else if (urlString.includes('/admin/analytics/suppliers')) body = supplierResponse;
    else body = { status: 'success', data: {} };

    return { ok: true, status: 200, json: async () => body } as Response;
  });
  return fetchSpy;
}

describe('admin page consumes shared API contract', () => {
  let originalFetch: typeof fetch | undefined;

  beforeEach(() => {
    mockGetStoredToken.mockReturnValue('test-token');
    geographicPayload = geographicResponse.data;
    useDummyStore.getState().reset();
    installDummy();
    originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
    (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async (...args: unknown[]) => {
      const url = String(args[0]);
      let body: unknown;
      if (url.includes('/auth/me')) body = { status: 'success', data: { role: 'admin', rbac: {} } };
      else if (url.includes('/admin/analytics/geographic')) body = { status: 'success', data: geographicPayload };
      else if (url.includes('/admin/analytics/measurement/forecasts')) body = forecastMeasurementResponse;
      else if (url.includes('/admin/analytics/measurement/recommendations')) body = recommendationMeasurementResponse;
      else if (url.includes('/admin/analytics/stock-planning')) body = stockResponse;
      else if (url.includes('/admin/analytics/suppliers')) body = supplierResponse;
      else body = { status: 'success', data: {} };
      return { ok: true, status: 200, json: async () => body } as Response;
    });
  });

  afterEach(() => {
    if (originalFetch) {
      (globalThis as unknown as { fetch: unknown }).fetch = originalFetch;
    } else {
      delete (globalThis as unknown as { fetch?: unknown }).fetch;
    }
  });

  it('renders the truncation warning when meta.truncated=true', async () => {
    geographicPayload = geographicPayloadWith([makeV2Point()], {
      meta: { truncated: true, omitted_zero_days: 0, product_summary_capped: true },
    });
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);

    await waitFor(() => {
      expect(screen.getByText('Data peta dipangkas untuk performa. Beberapa detail mungkin tidak lengkap.')).toBeInTheDocument();
    });
  });

  it('shows no truncation warning when meta.truncated=false even with omitted_zero_days > 0', async () => {
    geographicPayload = geographicPayloadWith([makeV2Point()], {
      meta: { truncated: false, omitted_zero_days: 18, product_summary_capped: false },
    });
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);

    await waitFor(() => expect(screen.getByTestId('territory-table')).toBeInTheDocument());
    expect(screen.queryByText('Data peta dipangkas untuk performa. Beberapa detail mungkin tidak lengkap.')).not.toBeInTheDocument();
  });

  it('renders territory table data, supplier coverage/status, stock actions, WAPE/pending status', async () => {
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);

    await waitFor(() => {
      expect(screen.getByText(/Jakarta Selatan/)).toBeInTheDocument();
    });

    // Territory table data from shared contract
    expect(screen.getByText(/Jakarta Selatan/)).toBeInTheDocument();
    expect(screen.getByText(/Unassigned/)).toBeInTheDocument();

    // Money is rendered as id-ID Rupiah, not the raw fixed-2-decimal string
    expect(screen.getByText('Rp 150.000')).toBeInTheDocument();
    expect(screen.queryByText('150000.00')).not.toBeInTheDocument();

    // The shared Table renders real <th> headers and right-aligns numbers
    const territoryTable = screen.getByTestId('territory-table');
    expect(within(territoryTable).getByRole('columnheader', { name: 'Wilayah' })).toBeInTheDocument();
    expect(within(territoryTable).getByRole('columnheader', { name: 'Penjualan' })).toHaveClass('text-right');
    expect(within(territoryTable).getByRole('columnheader', { name: 'Outlet' })).toHaveClass('text-right');

    // Supplier coverage/status from shared contract
    expect(screen.getByText(/Supplier A/)).toBeInTheDocument();
    expect(screen.getByText(/0\.85/)).toBeInTheDocument();

    // Stock actions from shared contract
    expect(screen.getByText(/Product Alpha/)).toBeInTheDocument();
    expect(screen.getByText(/SKU-001/)).toBeInTheDocument();
    expect(screen.getAllByText(/^ok$/).length).toBeGreaterThan(0);

    // WAPE/status from shared contract
    expect(screen.getByText(/0\.2000/)).toBeInTheDocument();

    // Snapshot metadata shown
    expect(screen.getByText(/snapshot/i)).toBeInTheDocument();
  });

  it('handles an API error without hiding the table fallback', async () => {
    ((globalThis as unknown as { fetch: jest.Mock }).fetch as jest.Mock).mockImplementation(async () => ({
      ok: false,
      status: 500,
      json: async () => ({ status: 'error', message: 'Internal error' }),
    } as Response));

    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);

    await waitFor(() => {
      expect(screen.getByRole('alert')).toBeInTheDocument();
    });

    // Table fallback headings are still rendered
    expect(screen.getAllByText(/Wilayah/i).length).toBeGreaterThan(0);
    expect(screen.getAllByText(/Supplier/i).length).toBeGreaterThan(0);
    expect(screen.getAllByText(/Stok/i).length).toBeGreaterThan(0);
  });

  it('frontend funnel event carries a UUID and replay-safe request', async () => {
    const fetchMock = (globalThis as unknown as { fetch: jest.Mock }).fetch as jest.Mock;
    const sentBodies: Array<{ event_uuid: string; event_type: string; outlet_id?: number | null; product_id?: number | null }> = [];
    fetchMock.mockImplementation(async (_url: unknown, options?: { body?: string }) => {
      const body = options?.body ? JSON.parse(options.body) : {};
      sentBodies.push(body);
      return {
        ok: true,
        status: 201,
        json: async () => ({ status: 'success', data: { event_uuid: body.event_uuid } }),
      } as Response;
    });

    const { buildFunnelEventPayload, sendFunnelEvent } = await import('@/lib/data-intelligence-api');

    const stableKey = buildFunnelEventPayload('clicked', { outlet_id: 1, product_id: 2 }).event_uuid;
    expect(stableKey).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i);

    const first = await sendFunnelEvent('clicked', { outlet_id: 1, product_id: 2 }, stableKey);
    expect(first.event_uuid).toBe(stableKey);
    expect(first.event_type).toBe('clicked');

    // Retry with the same idempotency key must not generate a new key.
    const retry = await sendFunnelEvent('clicked', { outlet_id: 1, product_id: 2 }, stableKey);
    expect(retry.event_uuid).toBe(stableKey);
    expect(sentBodies).toHaveLength(2);
    expect(sentBodies[0].event_uuid).toBe(stableKey);
    expect(sentBodies[1].event_uuid).toBe(stableKey);
    expect(sentBodies[0].event_type).toBe('clicked');
  });

  it('renders default status and period chips and keeps an intentionally empty selection', async () => {
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);

    await waitFor(() => expect(screen.getByRole('button', { name: 'New' })).toBeInTheDocument());
    expect(screen.getByRole('button', { name: 'New' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('button', { name: 'Confirmed' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('button', { name: 'Delivered' })).toHaveAttribute('aria-pressed', 'false');
    expect(screen.getByRole('button', { name: '30 hari' })).toHaveAttribute('aria-pressed', 'true');

    // Deliberately remove both defaults: an empty selection is a real state,
    // not an instruction to silently restore New + Confirmed.
    await act(async () => {
      screen.getByRole('button', { name: 'New' }).click();
      screen.getByRole('button', { name: 'Confirmed' }).click();
    });
    expect(screen.getByRole('button', { name: 'New' })).toHaveAttribute('aria-pressed', 'false');
    expect(screen.getByRole('button', { name: 'Confirmed' })).toHaveAttribute('aria-pressed', 'false');
    expect(screen.getByText('Tidak ada request pada periode ini')).toBeInTheDocument();
  });

  it('shows Data peta belum tersedia when no active snapshot', async () => {
    geographicPayload = {
      snapshot_available: false,
      geographic_section_available: false,
      map_points: [],
      table: [],
      snapshot_version: null,
      window: null,
    };
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByText('Data peta belum tersedia')).toBeInTheDocument());
    expect(screen.queryByText('Tidak ada request pada periode ini')).not.toBeInTheDocument();
    expect(screen.queryByText(/koordinat belum tersedia/)).not.toBeInTheDocument();
  });

  it('shows Data peta belum tersedia when geographic section unavailable', async () => {
    geographicPayload = geographicPayloadWith([], { geographic_section_available: false });
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByText('Data peta belum tersedia')).toBeInTheDocument());
  });

  it('shows coordinate warning when filtered orders exist but all coordinates invalid', async () => {
    geographicPayload = geographicPayloadWith([
      makeV2Point({ latitude: null, plottable: false }),
      makeV2Point({ outlet_id: 12, outlet_name: 'Outlet B', latitude: 0, longitude: 0, plottable: false }),
    ]);
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByText(/Outlet memiliki request tetapi koordinat belum tersedia/)).toBeInTheDocument());
    expect(screen.queryByText('Tidak ada request pada periode ini')).not.toBeInTheDocument();
  });

  it('shows no-request message when filtered orders equal zero', async () => {
    geographicPayload = geographicPayloadWith([makeV2Point({ orders_by_status: { New: 0 } })]);
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByText('Tidak ada request pada periode ini')).toBeInTheDocument());
    expect(screen.queryByText(/koordinat belum tersedia/)).not.toBeInTheDocument();
  });

it('shows a marker for the V1 legacy row under 30d and excludes it under 7d', async () => {
    geographicPayload = geographicPayloadWith([
      makeV2Point({
        outlet_id: 105,
        outlet_name: 'Outlet V1',
        latitude: -6.4,
        longitude: 107.0,
        orders: 10,
        sales: '100000.00',
        legacy_only: true,
        orders_by_status: undefined,
        sales_by_status: undefined,
        daily_by_status: undefined,
      }),
    ]);
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);

    await waitFor(() => expect(screen.getByRole('button', { name: 'Outlet V1' })).toBeInTheDocument());
    await act(async () => {
      screen.getByRole('button', { name: '7 hari' }).click();
    });
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Outlet V1' })).not.toBeInTheDocument());
    expect(screen.getByTestId('outlets-without-daily-detail')).toHaveTextContent('1');
  });

it('passes the filtered marker count to GeoMap for 30d and 7d filters', async () => {
    geographicPayload = geographicPayloadWith([
      makeV2Point({
        outlet_id: 101,
        outlet_name: 'Outlet H',
        orders: 10,
        orders_by_status: { New: 4, Confirmed: 3, Delivered: 2, 'Partially Paid': 1 },
        sales_by_status: { New: '40000.00', Confirmed: '30000.00', Delivered: '20000.00', 'Partially Paid': '10000.00' },
        daily_by_status: [
          { date: '2026-09-10', counts: { New: 1, Confirmed: 0, Delivered: 1, 'Partially Paid': 0 }, sales: {} },
          { date: '2026-09-11', counts: { New: 0, Confirmed: 1, Delivered: 0, 'Partially Paid': 1 }, sales: {} },
          { date: '2026-09-13', counts: { New: 2, Confirmed: 1, Delivered: 1, 'Partially Paid': 0 }, sales: {} },
        ],
      }),
    ]);
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);

    // Default {New,Confirmed}+30d: New4+Conf3=7, not the legacy total of 10.
    await waitFor(() => expect(screen.getByRole('button', { name: 'Outlet H' })).toBeInTheDocument());
    expect(screen.getByTestId('marker-count-101')).toHaveTextContent('7');

    // Semua+7d: literal daily sum 1+1+2+1+1+1+1=8, not 10.
    await act(async () => {
      screen.getByRole('button', { name: 'Semua' }).click();
      screen.getByRole('button', { name: '7 hari' }).click();
    });
    await waitFor(() => expect(screen.getByTestId('marker-count-101')).toHaveTextContent('8'));
  });

  it('discloses outlets without daily detail only for narrow periods', async () => {
    geographicPayload = geographicPayloadWith([makeV2Point({ daily_by_status: undefined })]);
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByTestId('outlets-without-daily-detail')).toHaveTextContent('0'));
    screen.getByRole('button', { name: '7 hari' }).click();
    await waitFor(() => expect(screen.getByTestId('outlets-without-daily-detail')).toHaveTextContent('1'));
  });

  it('classifies a temporary server error and offers retry without stale map data', async () => {
    const fetchMock = (globalThis as unknown as { fetch: jest.Mock }).fetch as jest.Mock;
    fetchMock.mockImplementation(async (url: unknown) => String(url).includes('/auth/me')
      ? ({ ok: true, status: 200, json: async () => ({ status: 'success', data: { role: 'admin', rbac: {} } }) } as Response)
      : ({ ok: false, status: 500, json: async () => ({ status: 'error', message: 'Internal error' }) } as Response));
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Tidak dapat memuat data peta'));
    expect(screen.getByRole('button', { name: 'Coba lagi' })).toBeInTheDocument();
    expect(screen.queryByText('Outlet A')).not.toBeInTheDocument();
  });

  it('classifies forbidden as access denied without retry', async () => {
    const fetchMock = (globalThis as unknown as { fetch: jest.Mock }).fetch as jest.Mock;
    fetchMock.mockImplementation(async (url: unknown) => String(url).includes('/auth/me')
      ? ({ ok: true, status: 200, json: async () => ({ status: 'success', data: { role: 'admin', rbac: {} } }) } as Response)
      : ({ ok: false, status: 403, json: async () => ({ status: 'error', message: 'Forbidden' }) } as Response));
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Akses ditolak'));
    expect(screen.queryByRole('button', { name: 'Coba lagi' })).not.toBeInTheDocument();
  });

  it('clears the token and shows the session-expired state on 401', async () => {
    const fetchMock = (globalThis as unknown as { fetch: jest.Mock }).fetch as jest.Mock;
    fetchMock.mockImplementation(async (url: unknown) => String(url).includes('/auth/me')
      ? ({ ok: true, status: 200, json: async () => ({ status: 'success', data: { role: 'admin', rbac: {} } }) } as Response)
      : ({ ok: false, status: 401, json: async () => ({ status: 'error', message: 'Unauthenticated' }) } as Response));
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByText('Sesi berakhir. Silakan masuk kembali')).toBeInTheDocument());
    expect(mockClearStoredToken).toHaveBeenCalled();
  });

  it('checks role before reading dummy data and denies non-admin users', async () => {
    useDummyStore.getState().toggle();
    const fetchMock = (globalThis as unknown as { fetch: jest.Mock }).fetch as jest.Mock;
    const calls: string[] = [];
    fetchMock.mockImplementation(async (url: unknown) => {
      calls.push(String(url));
      if (String(url).includes('/auth/me')) {
        return { ok: true, status: 200, json: async () => ({ status: 'success', data: { role: 'sales', rbac: {} } }) } as Response;
      }
      throw new Error('dummy data must not be read before role check');
    });
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByText('Akses ditolak')).toBeInTheDocument());
    expect(calls.some((url) => url.includes('/auth/me'))).toBe(true);
    expect(calls.some((url) => url.includes('/admin/analytics/geographic'))).toBe(false);
  });

  it('lets a platform owner in: the backend grants the owner this surface through the RBAC matrix (D.4 parity)', async () => {
    mockGetStoredToken.mockReturnValue('test-token');
    const fetchMock = (globalThis as unknown as { fetch: jest.Mock }).fetch as jest.Mock;
    const calls: string[] = [];
    fetchMock.mockImplementation(async (url: unknown) => {
      calls.push(String(url));
      if (String(url).includes('/auth/me')) {
        return { ok: true, status: 200, json: async () => ({ status: 'success', data: { role: 'platform_owner', rbac: {} } }) } as Response;
      }
      return { ok: true, status: 200, json: async () => ({ status: 'success', data: {} }) } as Response;
    });
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(calls.some((url) => url.includes('/admin/analytics/geographic'))).toBe(true));
    expect(screen.queryByText('Akses ditolak')).not.toBeInTheDocument();
  });

  it('applies a valid deep-link and falls back safely for unknown deep-link filters', async () => {
    window.history.pushState({}, '', '/data-intelligence?status=Delivered&period=7d');
    {
      const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
      const view = render(<DataIntelligencePage />);
      await waitFor(() => expect(screen.getByRole('button', { name: 'Delivered' })).toHaveAttribute('aria-pressed', 'true'));
      expect(screen.getByRole('button', { name: 'New' })).toHaveAttribute('aria-pressed', 'false');
      expect(screen.getByRole('button', { name: '7 hari' })).toHaveAttribute('aria-pressed', 'true');
      expect(screen.getByRole('button', { name: '30 hari' })).toHaveAttribute('aria-pressed', 'false');
      view.unmount();
    }
    window.history.pushState({}, '', '/data-intelligence?status=unknown&period=tomorrow');
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByText(/Data per 14 Sep 2026 \(Asia\/Jakarta\)/)).toBeInTheDocument());
    expect(screen.getByRole('button', { name: 'New' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('button', { name: 'Confirmed' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('button', { name: '30 hari' })).toHaveAttribute('aria-pressed', 'true');
  });

  it('opens a frozen outlet drawer from a marker and shows the freeze banner after filter changes', async () => {
    geographicPayload = geographicPayloadWith([makeV2Point({ latest_request: { order_id: '301', status: 'New', created_at: '2026-09-14T10:00:00+07:00' } })]);
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByRole('button', { name: 'Outlet A' })).toBeInTheDocument());
    await act(async () => {
      screen.getByRole('button', { name: 'Outlet A' }).click();
    });
    await waitFor(() => expect(screen.getByRole('dialog', { name: 'Outlet A' })).toBeInTheDocument());
    expect(screen.getByText(/Filtered orders/)).toBeInTheDocument();
    await act(async () => {
      screen.getByRole('button', { name: 'Delivered' }).click();
    });
    await waitFor(() => expect(screen.getByTestId('outlet-drawer-freeze-banner')).toBeInTheDocument());
    expect(screen.getByText(/Filtered orders/)).toBeInTheDocument();
  });

  it('re-fetches and shows dummy data when Mode Dummy is toggled on', async () => {
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);

    // Dummy is OFF: real (mocked) territories render first.
    await waitFor(() => {
      expect(screen.getByText(/Jakarta Selatan/)).toBeInTheDocument();
    });
    const fetchMock = (globalThis as unknown as { fetch: jest.Mock }).fetch as jest.Mock;
    const geographicCalls = () =>
      fetchMock.mock.calls.filter((call) => String(call[0]).includes('/admin/analytics/geographic')).length;
    const callsBefore = geographicCalls();

    // Flip Mode Dummy ON — the page must reload from the dummy store.
    act(() => {
      useDummyStore.getState().toggle();
    });

    // Dummy-only territory (from JABODETABEK_TERRITORIES) renders, and no
    // extra network round-trip happens (dummy short-circuit in the API layer).
    await waitFor(() => {
      const table = screen.getByTestId('territory-table');
      expect(within(table).getByText('Bogor')).toBeInTheDocument();
    });
    expect(geographicCalls()).toBe(callsBefore);
  });

  it('syncs a filter change across markers and the frozen drawer on the same map surface', async () => {
    window.history.pushState({}, '', '/data-intelligence');
    geographicPayload = geographicPayloadWith([
      makeV2Point({
        outlet_id: 12,
        outlet_name: 'Outlet B',
        orders: 8,
        sales: '80000.00',
        orders_by_status: { New: 2, Confirmed: 1, Delivered: 5, 'Partially Paid': 0 },
        sales_by_status: { New: '20000.00', Confirmed: '10000.00', Delivered: '50000.00', 'Partially Paid': '0.00' },
        daily_by_status: [
          {
            date: '2026-08-20',
            counts: { New: 1, Confirmed: 2, Delivered: 3, 'Partially Paid': 0 },
            sales: { New: '10000.00', Confirmed: '20000.00', Delivered: '30000.00', 'Partially Paid': '0.00' },
          },
          {
            date: '2026-09-10',
            counts: { New: 1, Confirmed: 1, Delivered: 0, 'Partially Paid': 0 },
            sales: { New: '10000.00', Confirmed: '10000.00', Delivered: '0.00', 'Partially Paid': '0.00' },
          },
          {
            date: '2026-09-13',
            counts: { New: 1, Confirmed: 0, Delivered: 2, 'Partially Paid': 0 },
            sales: { New: '10000.00', Confirmed: '0.00', Delivered: '20000.00', 'Partially Paid': '0.00' },
          },
        ],
      }),
      makeV2Point({
        outlet_id: 13,
        outlet_name: 'Outlet C',
        orders: 2,
        sales: '20000.00',
        orders_by_status: { New: 0, Confirmed: 0, Delivered: 2, 'Partially Paid': 0 },
        sales_by_status: { New: '0.00', Confirmed: '0.00', Delivered: '20000.00', 'Partially Paid': '0.00' },
        daily_by_status: [
          {
            date: '2026-09-12',
            counts: { New: 0, Confirmed: 0, Delivered: 2, 'Partially Paid': 0 },
            sales: { New: '0.00', Confirmed: '0.00', Delivered: '20000.00', 'Partially Paid': '0.00' },
          },
        ],
      }),
    ]);
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByRole('button', { name: '7 hari' })).toBeInTheDocument());

    // Open the drawer under the opening filter {New,Confirmed}+7d.
    await act(async () => {
      screen.getByRole('button', { name: '7 hari' }).click();
    });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Outlet B' })).toBeInTheDocument());
    // Outlet C has no New/Confirmed orders in 7d, so it has no marker yet.
    expect(screen.queryByRole('button', { name: 'Outlet C' })).not.toBeInTheDocument();
    await act(async () => {
      screen.getByRole('button', { name: 'Outlet B' }).click();
    });
    await waitFor(() => expect(screen.getByRole('dialog', { name: 'Outlet B' })).toBeInTheDocument());
    const dialog = screen.getByRole('dialog', { name: 'Outlet B' });
    expect(within(dialog).getByText('New: 2')).toBeInTheDocument();
    expect(within(dialog).getByText('Confirmed: 1')).toBeInTheDocument();
    const openingHref = (within(dialog).getByRole('link', { name: 'Lihat semua order' }) as HTMLAnchorElement).href;

    // Toggle Delivered: markers diff on the same surface while the drawer freezes.
    await act(async () => {
      screen.getByRole('button', { name: 'Delivered' }).click();
    });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Outlet C' })).toBeInTheDocument());
    await waitFor(() => expect(screen.getByTestId('outlet-drawer-freeze-banner')).toBeInTheDocument());
    // The drawer keeps its opening snapshot: no Delivered row, link unchanged.
    expect(within(dialog).queryByText(/Delivered/)).not.toBeInTheDocument();
    expect(within(dialog).getByText('New: 2')).toBeInTheDocument();
    expect((within(dialog).getByRole('link', { name: 'Lihat semua order' }) as HTMLAnchorElement).href).toBe(openingHref);
  });

  it('builds the drawer order link from the opening filter with encoded outlet, status, and dates', async () => {
    window.history.pushState({}, '', '/data-intelligence');
    geographicPayload = geographicPayloadWith([
      makeV2Point({
        outlet_id: 12,
        outlet_name: 'Outlet B',
        orders_by_status: { New: 2, Confirmed: 1, Delivered: 5, 'Partially Paid': 0 },
        sales_by_status: { New: '20000.00', Confirmed: '10000.00', Delivered: '50000.00', 'Partially Paid': '0.00' },
        daily_by_status: [
          {
            date: '2026-09-10',
            counts: { New: 1, Confirmed: 1, Delivered: 0, 'Partially Paid': 0 },
            sales: { New: '10000.00', Confirmed: '10000.00', Delivered: '0.00', 'Partially Paid': '0.00' },
          },
          {
            date: '2026-09-13',
            counts: { New: 1, Confirmed: 0, Delivered: 2, 'Partially Paid': 0 },
            sales: { New: '10000.00', Confirmed: '0.00', Delivered: '20000.00', 'Partially Paid': '0.00' },
          },
        ],
      }),
    ]);
    const { default: DataIntelligencePage } = await import('@/app/data-intelligence/page');
    render(<DataIntelligencePage />);
    await waitFor(() => expect(screen.getByRole('button', { name: '7 hari' })).toBeInTheDocument());

    await act(async () => {
      screen.getByRole('button', { name: '7 hari' }).click();
    });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Outlet B' })).toBeInTheDocument());
    await act(async () => {
      screen.getByRole('button', { name: 'Outlet B' }).click();
    });
    await waitFor(() => expect(screen.getByRole('dialog', { name: 'Outlet B' })).toBeInTheDocument());

    const dialog = screen.getByRole('dialog', { name: 'Outlet B' });
    const href = (within(dialog).getByRole('link', { name: 'Lihat semua order' }) as HTMLAnchorElement).getAttribute('href') ?? '';
    expect(href).toContain('outlet_id=12');
    // Comma-joined statuses are URL-encoded by URLSearchParams.
    expect(href).toContain('status=New%2CConfirmed');
    expect(href).toContain('start=2026-09-08');
    expect(href).toContain('end=2026-09-14');
    const query = new URL(href, 'http://localhost').searchParams;
    expect(query.get('outlet_id')).toBe('12');
    expect(query.get('status')).toBe('New,Confirmed');
    expect(query.get('start')).toBe('2026-09-08');
    expect(query.get('end')).toBe('2026-09-14');

    // Changing the page filter must not rewrite the drawer's opening-filter link.
    await act(async () => {
      screen.getByRole('button', { name: 'Delivered' }).click();
    });
    await waitFor(() => expect(screen.getByTestId('outlet-drawer-freeze-banner')).toBeInTheDocument());
    expect((within(dialog).getByRole('link', { name: 'Lihat semua order' }) as HTMLAnchorElement).getAttribute('href')).toBe(href);
  });
});
