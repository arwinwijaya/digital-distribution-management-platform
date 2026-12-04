<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateSettingsRequest;
use App\Services\AuditLogService;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;

class SettingsController extends Controller
{
    public function __construct(private readonly SettingsService $settings, private readonly AuditLogService $audit) {}

    public function show(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $this->settings->all()]);
    }

    public function update(UpdateSettingsRequest $request): JsonResponse
    {
        $changes = $request->validated();
        $before = $this->settings->all();
        $this->settings->update($changes, $request->user()?->id);

        // Keep the previous value of every key the request carried, so a change can be traced and reverted.
        $summary = $changes;
        foreach (array_intersect_key($changes, $before) as $key => $value) {
            $summary['previous_'.$key] = $before[$key];
        }
        $this->audit->record('settings.updated', 'settings', null, $summary);

        return response()->json(['status' => 'success', 'data' => $this->settings->all()]);
    }
}
