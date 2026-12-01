<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSalesChannelRequest;
use App\Models\Order;
use App\Models\SalesChannel;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sales channel master data (admin CRUD). Channels are deactivated, never
 * deleted once referenced, so order history keeps its attribution.
 */
class SalesChannelController extends Controller
{
    public function __construct(private readonly AuditLogService $audit) {}

    public function index(Request $request): JsonResponse
    {
        $query = SalesChannel::query()->orderBy('name');
        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }

        return response()->json(['status' => 'success', 'data' => $query->get()]);
    }

    public function store(StoreSalesChannelRequest $request): JsonResponse
    {
        $channel = SalesChannel::create($request->validated());
        $this->audit->record('sales_channel.created', 'sales_channel', $channel->id, ['code' => $channel->code, 'name' => $channel->name, 'type' => $channel->type]);

        return response()->json(['status' => 'success', 'data' => $channel], 201);
    }

    public function update(StoreSalesChannelRequest $request, int $id): JsonResponse
    {
        $channel = SalesChannel::findOrFail($id);
        $channel->update($request->validated());
        $this->audit->record('sales_channel.updated', 'sales_channel', $channel->id, $request->validated());

        return response()->json(['status' => 'success', 'data' => $channel->fresh()]);
    }

    public function destroy(int $id): JsonResponse
    {
        $channel = SalesChannel::findOrFail($id);
        if (Order::where('sales_channel_id', $channel->id)->exists() || \App\Models\Outlet::where('default_sales_channel_id', $channel->id)->exists()) {
            $channel->update(['is_active' => false]);
            $this->audit->record('sales_channel.deactivated', 'sales_channel', $channel->id, ['code' => $channel->code, 'reason' => 'referenced_by_orders_or_outlets']);

            return response()->json(['status' => 'success', 'data' => $channel->fresh(), 'message' => 'Channel dipakai transaksi atau outlet, dinonaktifkan.']);
        }

        $channel->delete();
        $this->audit->record('sales_channel.deleted', 'sales_channel', $id, ['code' => $channel->code]);

        return response()->json(['status' => 'success', 'data' => null]);
    }
}
