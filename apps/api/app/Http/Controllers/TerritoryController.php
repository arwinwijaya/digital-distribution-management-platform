<?php

namespace App\Http\Controllers;

use App\Models\Outlet;
use App\Models\Territory;
use App\Services\GeographicAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TerritoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if (!$request->user()->isAdminOrOwner()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized. Only admins can view territories.',
            ], 403);
        }

        $territories = Territory::all();

        return response()->json([
            'status' => 'success',
            'data' => $territories,
        ]);
    }

    public function store(\App\Http\Requests\StoreTerritoryRequest $request): JsonResponse
    {
        if (! app(\App\Services\FinanceAuthorizationService::class)->canManage($request->user(), 'analytics')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized. Only admins can manage territories.',
            ], 403);
        }

        $territory = Territory::create([
            'name' => $request->validated('name'),
            'code' => \Illuminate\Support\Str::slug($request->validated('name')),
        ]);
        app(\App\Services\AuditLogService::class)->record('territory.created', 'territory', $territory->id, ['name' => $territory->name, 'code' => $territory->code]);

        return response()->json([
            'status' => 'success',
            'data' => $territory,
        ], 201);
    }

    public function update(\App\Http\Requests\UpdateTerritoryRequest $request, int $territoryId): JsonResponse
    {
        if (! app(\App\Services\FinanceAuthorizationService::class)->canManage($request->user(), 'analytics')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized. Only admins can manage territories.',
            ], 403);
        }

        $territory = Territory::findOrFail($territoryId);
        $previousName = $territory->name;
        $territory->update([
            'name' => $request->validated('name'),
            'code' => \Illuminate\Support\Str::slug($request->validated('name')),
        ]);

        app(\App\Services\AuditLogService::class)->record('territory.updated', 'territory', $territory->id, ['previous_name' => $previousName, 'name' => $territory->name]);

        return response()->json([
            'status' => 'success',
            'data' => $territory->fresh(),
        ]);
    }

    public function assign(\App\Http\Requests\AssignTerritoryRequest $request, int $territoryId): JsonResponse
    {
        if (! app(\App\Services\FinanceAuthorizationService::class)->canManage($request->user(), 'analytics')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized. Only admins can manage territories.',
            ], 403);
        }

        $territory = Territory::findOrFail($territoryId);
        $outlet = Outlet::nonTechnical()->findOrFail($request->validated('outlet_id'));
        $previousTerritory = $outlet->territory_id;
        $outlet->update(['territory_id' => $territory->id]);
        app(\App\Services\AuditLogService::class)->record('territory.outlet_assigned', 'outlet', $outlet->id, ['previous_territory_id' => $previousTerritory, 'territory_id' => $territory->id]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'territory' => $territory->fresh(),
                'outlet' => $outlet->fresh(),
            ],
        ]);
    }
}
