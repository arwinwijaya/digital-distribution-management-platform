<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Read-only audit log listing (newest first). */
class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AuditLog::query()->with('user:id,name,role')->orderByDesc('id');
        foreach (['action', 'entity_type', 'entity_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, (string) $request->query($filter));
            }
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->query('user_id'));
        }
        $limit = min(max((int) $request->query('limit', 25), 1), 100);
        $page = $query->paginate($limit);

        return response()->json([
            'status' => 'success',
            'data' => $page->items(),
            'meta' => ['page' => $page->currentPage(), 'limit' => $limit, 'total' => $page->total(), 'has_more' => $page->hasMorePages()],
        ]);
    }
}
