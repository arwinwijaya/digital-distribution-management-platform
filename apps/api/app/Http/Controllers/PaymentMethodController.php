<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePaymentMethodRequest;
use App\Models\PaymentMethod;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;

/** Payment method master. Methods are deactivated, never deleted (payments reference their code). */
class PaymentMethodController extends Controller
{
    public function __construct(private readonly AuditLogService $audit) {}

    public function index(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => PaymentMethod::orderBy('id')->get()]);
    }

    public function store(StorePaymentMethodRequest $request): JsonResponse
    {
        $method = PaymentMethod::create($request->validated());
        $this->audit->record('payment_method.created', 'payment_method', $method->id, $request->validated());

        return response()->json(['status' => 'success', 'data' => $method], 201);
    }

    public function update(StorePaymentMethodRequest $request, int $id): JsonResponse
    {
        $method = PaymentMethod::findOrFail($id);
        $method->update($request->validated());
        $this->audit->record('payment_method.updated', 'payment_method', $method->id, ['code' => $method->code] + $request->validated());

        return response()->json(['status' => 'success', 'data' => $method->fresh()]);
    }
}
