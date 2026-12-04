<?php

use App\Http\Controllers\Admin\InvoiceTemplateController;
use App\Http\Controllers\AdminOutletController;
use App\Http\Controllers\AdminProductController;
use App\Http\Controllers\AdminProductListController;
use App\Http\Controllers\AIController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CreditLimitController;
use App\Http\Controllers\DataPipelineController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\DriverRosterController;
use App\Http\Controllers\FinanceRoleController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\FinanceMetricsController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\OutletController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\PaymentMethodController;
use App\Http\Controllers\PosCheckoutController;
use App\Http\Controllers\PosLookupController;
use App\Http\Controllers\SalesChannelController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\RecommendationActionController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\PromotionBroadcastController;
use App\Http\Controllers\ReplenishmentPlanController;
use App\Http\Controllers\RbacMatrixController;
use App\Http\Controllers\TerritoryController;
use App\Http\Controllers\UserRoleController;
use App\Http\Controllers\GeographicAnalyticsController;
use App\Http\Controllers\MeasurementController;
use App\Http\Controllers\StockPlanningController;
use App\Http\Controllers\SupplierPerformanceController;
use App\Http\Controllers\SalesOrderController;
use App\Http\Controllers\SalesOutletController;
use App\Http\Controllers\SalesTargetController;
use App\Http\Controllers\SalesPerformanceController;
use App\Http\Controllers\InvoiceReminderController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Controllers\OperationalReadinessController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Public routes
Route::post('/auth/register', [AuthController::class, 'registerOutlet']);
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('login.limit');
// Provider delivery is public by transport, but the controller verifies its HMAC signature.
Route::post('/whatsapp/webhook', [WhatsAppController::class, 'webhook']);

// Protected routes
Route::middleware('auth:api')->group(function () {
    // Stale JWT rejection must run after auth is resolved but before
    // any request body is processed.
    Route::middleware('reject.stale_jwt')->group(function () {
    // POS product lookup is a cashier operation, but does not write.
    Route::get('/pos/lookup', [PosLookupController::class, 'lookup'])->middleware(['rbac:kasir:edit', 'throttle:api-lookup']);
    Route::get('/pos/options', [PosCheckoutController::class, 'options'])->middleware('rbac:kasir:edit');
    Route::get('/pos/transactions', [PosCheckoutController::class, 'history'])->middleware('rbac:kasir:read');
    Route::get('/pos/transactions/{id}/receipt', [PosCheckoutController::class, 'receipt'])->middleware('rbac:kasir:read');
    // D7/D8: full refund after payment. Dedicated permission, behind the same write gate as checkout.
    Route::post('/pos/transactions/{id}/refund', [PosCheckoutController::class, 'refund'])->middleware(['rbac:kasir_refund:edit', 'pos.writes', 'throttle:api-payment_reverse']);
    // Checkout is the only POS write; it stays dark unless POS_WRITES_ENABLED is on.
    Route::post('/pos/checkout', [PosCheckoutController::class, 'store'])->middleware(['rbac:kasir:edit', 'pos.writes', 'throttle:api-pos_checkout']);

    // Master data: sales channels (admin-scoped via the product-admin menu key).
    Route::get('/admin/sales-channels', [SalesChannelController::class, 'index'])->middleware('rbac:admin_products:read');
    Route::post('/admin/sales-channels', [SalesChannelController::class, 'store'])->middleware('rbac:admin_products:edit');
    Route::patch('/admin/sales-channels/{id}', [SalesChannelController::class, 'update'])->middleware('rbac:admin_products:edit');
    Route::delete('/admin/sales-channels/{id}', [SalesChannelController::class, 'destroy'])->middleware('rbac:admin_products:edit');

    // Persediaan: balances + stock ledger.
    Route::get('/admin/inventory', [InventoryController::class, 'balances'])->middleware('rbac:admin_products:read');
    Route::get('/admin/stock-movements', [InventoryController::class, 'movements'])->middleware('rbac:admin_products:read');
    Route::post('/admin/stock-movements', [InventoryController::class, 'store'])->middleware('rbac:admin_products:edit');

    // Pengaturan: app settings + payment method master (admin/platform_owner via `kasir_settings`).
    Route::get('/admin/settings', [SettingsController::class, 'show'])->middleware('rbac:kasir_settings:read');
    Route::patch('/admin/settings', [SettingsController::class, 'update'])->middleware('rbac:kasir_settings:edit');
    Route::get('/admin/payment-methods', [PaymentMethodController::class, 'index'])->middleware('rbac:kasir_settings:read');
    Route::post('/admin/payment-methods', [PaymentMethodController::class, 'store'])->middleware('rbac:kasir_settings:edit');
    Route::patch('/admin/payment-methods/{id}', [PaymentMethodController::class, 'update'])->middleware('rbac:kasir_settings:edit');

    // Audit log (admin/platform_owner via the RBAC-matrix menu key).
    Route::get('/admin/audit-logs', [AuditLogController::class, 'index'])->middleware('rbac:rbac_matrix:read');

    // Admin product price management (F3)
    Route::get('/admin/products', [AdminProductListController::class, 'index'])->middleware('rbac:admin_products:read');
    Route::get('/admin/products/{id}', [AdminProductController::class, 'show'])->middleware('rbac:admin_products:read');
    Route::post('/admin/products', [AdminProductController::class, 'store'])->middleware('rbac:admin_products:edit');
    Route::patch('/admin/products/{id}', [AdminProductController::class, 'update'])->middleware('rbac:admin_products:edit');
    Route::patch('/admin/products/{id}/details', [AdminProductController::class, 'updateDetails'])->middleware('rbac:admin_products:edit');
    Route::delete('/admin/products/{id}', [AdminProductController::class, 'destroy'])->middleware('rbac:admin_products:edit');
    Route::get('/admin/products/{id}/prices', [AdminProductController::class, 'prices'])->middleware('rbac:admin_products:read');

    // Admin outlet management (CRUD, purchase history, scoring)
    Route::get('/admin/outlets', [AdminOutletController::class, 'index'])->middleware('rbac:outlets:read');
    Route::post('/admin/outlets', [AdminOutletController::class, 'store'])->middleware('rbac:outlets:edit');
    Route::patch('/admin/outlets/{id}', [AdminOutletController::class, 'update'])->middleware('rbac:outlets:edit');
    Route::get('/admin/outlets/{outletId}/orders', [AdminOutletController::class, 'orders'])->middleware('rbac:outlets:read');
    Route::get('/admin/outlets/{outletId}/summary', [AdminOutletController::class, 'summary'])->middleware('rbac:outlets:read');

    // Sales order collection (F5): thin wrapper over OrderCreationService with territory binding
    Route::get('/sales/outlets', [SalesOutletController::class, 'index'])->middleware('rbac:sales:read');
    Route::post('/sales/orders', [SalesOrderController::class, 'store'])->middleware('rbac:sales:edit');
    Route::get('/sales/my-performance', [SalesPerformanceController::class, 'myPerformance'])->middleware('rbac:sales:read');

    // Sales targets (F5): admin-only CRUD
    Route::post('/admin/sales-targets', [SalesTargetController::class, 'store'])->middleware('rbac:admin_sales_performance:edit');
    Route::get('/admin/sales-targets', [SalesTargetController::class, 'index'])->middleware('rbac:admin_sales_performance:read');
    Route::get('/admin/sales-targets/{id}', [SalesTargetController::class, 'show'])->middleware('rbac:admin_sales_performance:read');
    Route::patch('/admin/sales-targets/{id}', [SalesTargetController::class, 'update'])->middleware('rbac:admin_sales_performance:edit');
    Route::delete('/admin/sales-targets/{id}', [SalesTargetController::class, 'destroy'])->middleware('rbac:admin_sales_performance:edit');

    // Sales performance (F5): admin-only all-sales view
    Route::get('/admin/sales/performance', [SalesPerformanceController::class, 'adminPerformance'])->middleware('rbac:admin_sales_performance:read');

    // Promotion management (F4): full CRUD admin-only
    Route::get('/admin/promotions', [PromotionController::class, 'index'])->middleware('rbac:admin_promotions:read');
    Route::post('/admin/promotions', [PromotionController::class, 'store'])->middleware('rbac:admin_promotions:edit');
    Route::get('/admin/promotions/{id}', [PromotionController::class, 'show'])->middleware('rbac:admin_promotions:read');
    Route::patch('/admin/promotions/{id}', [PromotionController::class, 'update'])->middleware('rbac:admin_promotions:edit');
    Route::delete('/admin/promotions/{id}', [PromotionController::class, 'destroy'])->middleware('rbac:admin_promotions:edit');
    Route::post('/admin/promotions/{id}/broadcast', [PromotionBroadcastController::class, 'broadcast'])->middleware('rbac:admin_promotions:edit');

    // Admin-controlled finance role assignment and removal (K-B: menu gate only;
    // the controller's assertAdmin remains the real mutation authorization).
    Route::post('/admin/users/{userId}/finance-role', [FinanceRoleController::class, 'assign'])->middleware('rbac:admin_users:read');
    Route::delete('/admin/users/{userId}/finance-role', [FinanceRoleController::class, 'remove'])->middleware('rbac:admin_users:read');

    // General user listing + role assignment (F1 — platform_owner is superset of admin).
    // K-B: mutations stay gated by the controller (isPlatformOwner).
    Route::get('/admin/users', [UserRoleController::class, 'index'])->middleware('rbac:admin_users:read');
    Route::patch('/admin/users/{userId}/role', [UserRoleController::class, 'assignRole'])->middleware('rbac:admin_users:read');

    // RBAC menu matrix (owner+admin). Authorized at controller level (K-A) —
    // deliberately NOT guarded by `rbac:` middleware.
    Route::get('/admin/rbac/matrix', [RbacMatrixController::class, 'index']);
    Route::put('/admin/rbac/matrix', [RbacMatrixController::class, 'update']);
    // Payment terms are administrator-controlled and outlet-scoped.
    Route::get('/admin/outlets/{outletId}/payment-terms', [OutletController::class, 'showPaymentTerms'])->middleware('rbac:outlets:read');
    Route::put('/admin/outlets/{outletId}/payment-terms', [OutletController::class, 'updatePaymentTerms'])->middleware('rbac:outlets:edit');
    Route::post('/admin/outlets/{outletId}/payment-terms', [OutletController::class, 'updatePaymentTerms'])->middleware('rbac:outlets:edit');

    // Legacy outlet/catalog endpoints remain available only to authenticated clients.
    // K-C: self-service outlet registration is authorized at controller level
    // (finance is rejected there). A `rbac:outlets:edit` gate would wrongly
    // require the outlet role to hold `edit` on the `outlets` menu.
    Route::post('/outlets', [OutletController::class, 'store']);
    Route::get('/products', [ProductController::class, 'index'])->middleware('rbac:products:read');
    Route::prefix('marketplace')->group(function () {
        Route::get('/suppliers', [MarketplaceController::class, 'suppliers'])->middleware('rbac:marketplace:read');
        Route::get('/products', [MarketplaceController::class, 'products'])->middleware('rbac:marketplace:read');
    });
    Route::prefix('auth')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::patch('/me', [AuthController::class, 'update']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/refresh', [AuthController::class, 'refresh']);
    });

    // Order routes
    Route::post('/orders', [OrderController::class, 'store'])->middleware('rbac:orders:edit');
    // The controller authorizes this list for admins and does not require an outlet relation.
    Route::get('/orders', [OrderController::class, 'index'])->middleware('rbac:orders:read');
    Route::get('/orders/{id}', [OrderController::class, 'show'])->middleware('rbac:orders:read');
    // Explicit admin alias for clients that keep admin APIs under /admin.
    Route::get('/admin/orders', [OrderController::class, 'index'])->middleware('rbac:admin_orders:read');
    Route::get('/admin/orders/{id}', [OrderController::class, 'show'])->middleware('rbac:admin_orders:read');
    Route::put('/orders/{id}/approve', [OrderController::class, 'approve'])->middleware('rbac:admin_orders:edit');
    Route::patch('/admin/orders/{id}/sales-channel', [OrderController::class, 'overrideChannel'])->middleware('rbac:admin_orders:edit');
    Route::put('/orders/{id}/cancel', [OrderController::class, 'cancel'])->middleware('rbac:orders:edit');

    // A single corporate invoice template; finance may read but only admin may edit.
    Route::get('/admin/invoice-template', [InvoiceTemplateController::class, 'show'])->middleware('rbac:invoice_template:read');
    Route::post('/admin/invoice-template', [InvoiceTemplateController::class, 'update'])->middleware('rbac:invoice_template:edit');

    // Invoice history is available to current admin, finance, and outlet roles;
    // the controller applies the corresponding outlet scope.
    Route::get('/invoices', [InvoiceController::class, 'index'])->middleware('rbac:invoices:read');
    Route::get('/invoices/{id}/pdf', [InvoiceController::class, 'pdf'])->middleware('rbac:invoices:read');
    Route::get('/invoices/{id}', [InvoiceController::class, 'show'])->middleware('rbac:invoices:read');

    // Sales visit planning routes (controller scopes sales users to their own visits).
    Route::get('/sales/visits', [SalesController::class, 'index'])->middleware('rbac:sales:read');
    Route::post('/sales/visits', [SalesController::class, 'store'])->middleware('rbac:sales:edit');
    Route::get('/sales/visits/{id}', [SalesController::class, 'show'])->middleware('rbac:sales:read');
    Route::patch('/sales/visits/{id}', [SalesController::class, 'update'])->middleware('rbac:sales:edit');
    Route::post('/sales/visits/{id}/check-in', [SalesController::class, 'checkIn'])->middleware('rbac:sales:edit');
    Route::post('/sales/visits/{id}/check-out', [SalesController::class, 'checkOut'])->middleware('rbac:sales:edit');

    // Driver roster (Phase 8, T5): admin-only CRUD over driver_profiles.
    Route::get('/admin/drivers', [DriverRosterController::class, 'index'])->middleware('rbac:driver_roster:read');
    Route::post('/admin/drivers', [DriverRosterController::class, 'store'])->middleware('rbac:driver_roster:edit');
    Route::patch('/admin/drivers/{id}', [DriverRosterController::class, 'update'])->middleware('rbac:driver_roster:edit');
    Route::delete('/admin/drivers/{id}', [DriverRosterController::class, 'destroy'])->middleware('rbac:driver_roster:edit');

    // Delivery assignment and auditable lifecycle routes.
    Route::get('/deliveries', [DeliveryController::class, 'index'])->middleware('rbac:delivery:read');
    Route::post('/deliveries', [DeliveryController::class, 'store'])->middleware('rbac:delivery:edit');
    Route::get('/deliveries/pos-pending', [DeliveryController::class, 'posPending'])->middleware('rbac:delivery:read');
    Route::get('/deliveries/{id}', [DeliveryController::class, 'show'])->middleware('rbac:delivery:read');
    Route::post('/deliveries/{id}/return', [DeliveryController::class, 'recordReturn'])->middleware('rbac:delivery:edit');
    Route::patch('/deliveries/{id}/driver', [DeliveryController::class, 'reassign'])->middleware('rbac:delivery:edit');
    Route::patch('/deliveries/{id}/status', [DeliveryController::class, 'updateStatus'])->middleware('rbac:delivery:edit');
    Route::post('/deliveries/{id}/status', [DeliveryController::class, 'updateStatus'])->middleware('rbac:delivery:edit');
    Route::put('/deliveries/{id}', [DeliveryController::class, 'updateStatus'])->middleware('rbac:delivery:edit');
    Route::post('/deliveries/{id}/location', [DeliveryController::class, 'storeLocation'])->middleware('rbac:delivery:edit');
    // NOTE: driver-facing uploads gate on `delivery:edit` (driver has edit there);
    // `field_ops` grants drivers read-only in the default matrix, so it cannot guard
    // a write a driver must perform (deviation from the T8 packet, see log).
    Route::post('/deliveries/{id}/proof', [DeliveryController::class, 'uploadProof'])->middleware('rbac:delivery:edit');

    // Admin live tracking (Phase 8, T7).
    Route::get('/admin/deliveries/{id}/track', [DeliveryController::class, 'track'])->middleware('rbac:field_ops:read');
    Route::get('/admin/deliveries/{id}/route', [DeliveryController::class, 'route'])->middleware('rbac:field_ops:read');

    // Payment routes
    Route::post('/payments', [PaymentController::class, 'store'])->middleware('rbac:payments:edit');
    Route::get('/payments', [PaymentController::class, 'index'])->middleware('rbac:payments:read');
    // B2B payment lifecycle: dedicated permissions + maker-checker in the service.
    Route::post('/payments/{id}/verify', [PaymentController::class, 'verify'])->middleware(['rbac:payments_verify:edit', 'throttle:api-payment_verify']);
    Route::post('/payments/{id}/reject', [PaymentController::class, 'reject'])->middleware(['rbac:payments_verify:edit', 'throttle:api-payment_verify']);
    Route::post('/payments/{id}/reverse', [PaymentController::class, 'reverse'])->middleware(['rbac:payments_reverse:edit', 'throttle:api-payment_reverse']);

    // Owner analytics routes
    Route::get('/analytics/dashboard', [AnalyticsController::class, 'dashboard'])->middleware(['rbac:analytics:read', 'throttle:api-report']);
    Route::get('/analytics/insight', [AnalyticsController::class, 'insight'])->middleware(['rbac:analytics:read', 'throttle:api-report']);

    // Deterministic, bounded AI-assisted analytics for outlet and admin contexts.
    // K-C: dual-audience (outlet OR admin) — authorization lives in AIController
    // (isAdmin() || isOutlet()), so no single `rbac:` menu gate applies.
    Route::prefix('ai')->group(function () {
        Route::get('/recommendations', [AIController::class, 'recommendations']);
        Route::get('/discovery', [AIController::class, 'discovery']);
        Route::post('/discovery/events', [AIController::class, 'storeDiscoveryEvent']);
        Route::get('/forecast', [AIController::class, 'forecast']);
        Route::get('/segmentation', [AIController::class, 'segmentation']);
    });

    // Phase 9 T5: draft recommendation actions (create-only; execution is a later,
    // approval-gated task). Admin-only via the `ai_actions` menu.
    Route::get('/admin/recommendation-actions', [RecommendationActionController::class, 'index'])->middleware('rbac:ai_actions:read');
    Route::post('/admin/recommendation-actions', [RecommendationActionController::class, 'store'])->middleware('rbac:ai_actions:edit');
    // Phase 9 T6: approval workflow — legal transitions + append-only audit.
    Route::post('/admin/recommendation-actions/{id}/approve', [RecommendationActionController::class, 'approve'])->middleware('rbac:ai_actions:edit');
    Route::post('/admin/recommendation-actions/{id}/reject', [RecommendationActionController::class, 'reject'])->middleware('rbac:ai_actions:edit');
    // Phase 9 T7: approval-gated execution (draft_order via OrderCreationService).
    Route::post('/admin/recommendation-actions/{id}/execute', [RecommendationActionController::class, 'execute'])->middleware('rbac:ai_actions:edit');

    // Phase 9 T10: replenishment approve/execute (draft PO metadata only).
    Route::post('/admin/replenishment-plans/{id}/approve', [ReplenishmentPlanController::class, 'approve'])
        ->middleware(['reject.stale_jwt', 'rbac:supply_chain:edit']);
    Route::post('/admin/replenishment-plans/{id}/execute', [ReplenishmentPlanController::class, 'execute'])
        ->middleware(['reject.stale_jwt', 'rbac:supply_chain:edit']);

    // WhatsApp outbound operations use the authenticated outlet/admin identity.
    Route::post('/whatsapp/catalog', [WhatsAppController::class, 'catalog'])->middleware('rbac:orders:edit');
    Route::post('/whatsapp/orders/{orderId}/notification', [WhatsAppController::class, 'notify'])->middleware('rbac:orders:edit');
    Route::post('/whatsapp/messages/{messageId}/retry', [WhatsAppController::class, 'retry'])->middleware('rbac:orders:edit');

    Route::get('/finance/metrics', [FinanceMetricsController::class, 'index'])->middleware(['rbac:invoices:read', 'throttle:api-report']);
    Route::get('/finance/reminders', [InvoiceReminderController::class, 'index'])->middleware('rbac:invoices:read');
    Route::get('/reminders', [InvoiceReminderController::class, 'index'])->middleware('rbac:invoices:read');

    // Admin-only data pipeline status and manual trigger.
    // K-C: the menu gate is `read` (admin holds read on data_intelligence); the
    // real mutation authorization is the controller's isAdmin() guard.
    Route::prefix('admin/pipeline')->group(function () {
        Route::get('/status', [DataPipelineController::class, 'status'])->middleware('rbac:data_intelligence:read');
        Route::post('/manual-trigger', [DataPipelineController::class, 'manualTrigger'])->middleware('rbac:data_intelligence:read');
    });

    // Geographic BI and territory management routes (admin-only).
    // K-C: mutations are gated at `read` level (admin holds analytics:read);
    // TerritoryController enforces the admin boundary for writes.
    Route::get('/admin/analytics/geographic', [GeographicAnalyticsController::class, 'index'])->middleware('rbac:data_intelligence:read');
    Route::get('/admin/territories', [TerritoryController::class, 'index'])->middleware('rbac:analytics:read');
    Route::post('/admin/territories', [TerritoryController::class, 'store'])->middleware('rbac:analytics:read');
    Route::patch('/admin/territories/{territoryId}', [TerritoryController::class, 'update'])->middleware('rbac:analytics:read');
    Route::post('/admin/territories/{territoryId}/assign', [TerritoryController::class, 'assign'])->middleware('rbac:analytics:read');

    // Supplier performance BI (admin-only via controller boundary, reads active snapshot)
    Route::get('/admin/analytics/suppliers', [SupplierPerformanceController::class, 'index'])->middleware('rbac:data_intelligence:read');

    // Stock planning BI (admin-only via controller boundary, reads active snapshot)
    Route::get('/admin/analytics/stock-planning', [StockPlanningController::class, 'index'])->middleware('rbac:data_intelligence:read');

    // Measurement ingestion and admin-only BI (controller enforces admin boundary).
    // K-C: menu gate is `read`; MeasurementController::storeEvent() enforces admin.
    Route::post('/admin/measurement/events', [MeasurementController::class, 'storeEvent'])->middleware('rbac:data_intelligence:read');
    Route::get('/admin/analytics/measurement/recommendations', [MeasurementController::class, 'recommendations'])->middleware('rbac:data_intelligence:read');
    Route::get('/admin/analytics/measurement/forecasts', [MeasurementController::class, 'forecasts'])->middleware('rbac:data_intelligence:read');

    // Pre-pilot operational diagnostics (admin-only, gated)
    Route::prefix('admin/operations')->middleware('pre_pilot')->group(function () {
        Route::get('/readiness', [OperationalReadinessController::class, 'readiness'])->middleware('rbac:operations:read');
        Route::get('/issues', [OperationalReadinessController::class, 'issues'])->middleware('rbac:operations:read');
        Route::get('/issues/{id}', [OperationalReadinessController::class, 'issueDetail'])->middleware('rbac:operations:read');
    });

    // Credit limit and outstanding balance routes
    Route::get('/credit-limit', [CreditLimitController::class, 'show'])->middleware('rbac:outlets:read');
    Route::get('/admin/outlets/{outletId}/credit-limit', [CreditLimitController::class, 'show'])->middleware('rbac:outlets:read');
    Route::put('/admin/outlets/{outletId}/credit-limit', [CreditLimitController::class, 'update'])->middleware('rbac:outlets:edit');
    Route::post('/admin/outlets/{outletId}/credit-limit', [CreditLimitController::class, 'update'])->middleware('rbac:outlets:edit');
    }); // reject.stale_jwt
}); // auth:api

// Finance-only diagnostics: authorization is enforced by the controller (assertFinance).
Route::middleware(['auth:api', 'reject.stale_jwt'])->get('/finance/access', [FinanceRoleController::class, 'access']);

// Health check (invokable controller so `route:cache` works in production).
Route::get('/health', HealthController::class);
Route::get('/health/ready', [HealthController::class, 'ready']);
