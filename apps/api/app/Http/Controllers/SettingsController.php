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
        $this->settings->update($changes, $request->user()?->id);
        $this->audit->record('settings.updated', 'settings', null, $changes);

        return response()->json(['status' => 'success', 'data' => $this->settings->all()]);
    }
}
