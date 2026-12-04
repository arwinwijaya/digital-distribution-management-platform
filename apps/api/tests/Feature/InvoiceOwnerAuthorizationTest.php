<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\Product;
use App\Models\RoleMenuAccess;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuthService;
use Database\Seeders\InvoiceTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * BD-04: invoice read access follows the RBAC matrix (`invoices:read`), not a hardcoded role list.
 *
 * `platform_owner` is a superset of admin (FinanceAuthorizationService::isAdminOrOwner) and the matrix grants it `edit`
 * on `invoices`, so it must reach the invoice list, detail, PDF, metrics and reminder surfaces. The role alone never
 * bypasses the matrix: revoking the permission takes effect on the next request, outlets keep their own-record
 * boundary, and invoice access never grants payment verification, reversal or any mutation.
 */
class InvoiceOwnerAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outletA;

    private Outlet $outletB;

    private User $outletUserA;

    private int $invoiceA;

    private int $invoiceB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(InvoiceTemplateSeeder::class);

        $this->outletUserA = User::factory()->outlet()->create();
        $this->outletA = Outlet::factory()->create(['user_id' => $this->outletUserA->id, 'is_active' => true]);
        $outletUserB = User::factory()->outlet()->create();
        $this->outletB = Outlet::factory()->create(['user_id' => $outletUserB->id, 'is_active' => true]);

        $this->invoiceA = $this->createInvoice($this->outletUserA);
        $this->invoiceB = $this->createInvoice($outletUserB);

        // withHeaders() persists on the test instance; start every test unauthenticated.
        $this->flushHeaders();
    }

    public function test_an_authorized_platform_owner_can_list_every_invoice(): void
    {
        $owner = User::factory()->platformOwner()->create();

        $ids = collect($this->asUser($owner, '/api/invoices')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertContains($this->invoiceA, $ids);
        $this->assertContains($this->invoiceB, $ids);
    }

    public function test_an_authorized_platform_owner_can_read_invoice_detail_pdf_metrics_and_reminders(): void
    {
        $owner = User::factory()->platformOwner()->create();

        $this->asUser($owner, "/api/invoices/{$this->invoiceA}")->assertOk();
        $this->asUser($owner, "/api/invoices/{$this->invoiceB}")->assertOk();
        $this->asUser($owner, "/api/invoices/{$this->invoiceA}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->asUser($owner, '/api/finance/metrics')->assertOk();
        $this->asUser($owner, '/api/finance/reminders')->assertOk();
    }

    public function test_a_platform_owner_without_the_invoice_permission_is_denied_on_every_invoice_surface(): void
    {
        $this->setLevel('platform_owner', 'invoices', RoleMenuAccess::LEVEL_NONE);
        $owner = User::factory()->platformOwner()->create();

        foreach (['/api/invoices', "/api/invoices/{$this->invoiceA}", "/api/invoices/{$this->invoiceA}/pdf", '/api/finance/metrics', '/api/finance/reminders'] as $url) {
            $this->asUser($owner, $url)->assertForbidden();
        }
    }

    public function test_revoking_the_permission_takes_effect_on_the_next_request_for_an_existing_token(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $headers = $this->headersFor($owner);

        $this->withHeaders($headers)->getJson('/api/invoices')->assertOk();

        $this->setLevel('platform_owner', 'invoices', RoleMenuAccess::LEVEL_NONE);

        $this->withHeaders($headers)->getJson('/api/invoices')->assertForbidden();
        $this->withHeaders($headers)->getJson("/api/invoices/{$this->invoiceA}")->assertForbidden();
    }

    public function test_the_role_alone_never_bypasses_the_matrix_for_a_role_without_a_defined_data_scope(): void
    {
        // The matrix is operator-customisable. A role that has no defined invoice data scope (neither global nor own-outlet)
        // stays denied even when an operator grants it `invoices:read`: access to unscoped financial data is never implied.
        $this->setLevel('sales', 'invoices', RoleMenuAccess::LEVEL_READ);
        $sales = User::factory()->sales()->create();

        $this->asUser($sales, '/api/invoices')->assertForbidden();
        $this->asUser($sales, "/api/invoices/{$this->invoiceA}")->assertForbidden();
        $this->asUser($sales, '/api/finance/metrics')->assertForbidden();
    }

    public function test_admin_and_finance_keep_global_invoice_access(): void
    {
        foreach ([User::factory()->admin()->create(), User::factory()->finance()->create()] as $user) {
            $ids = collect($this->asUser($user, '/api/invoices')->assertOk()->json('data'))->pluck('id')->all();
            $this->assertContains($this->invoiceA, $ids);
            $this->assertContains($this->invoiceB, $ids);
            $this->asUser($user, "/api/invoices/{$this->invoiceB}")->assertOk();
        }
    }

    public function test_an_outlet_user_sees_only_its_own_invoices_and_cannot_open_another_outlets_invoice(): void
    {
        $ids = collect($this->asUser($this->outletUserA, '/api/invoices')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$this->invoiceA], $ids);

        $this->asUser($this->outletUserA, "/api/invoices/{$this->invoiceA}")->assertOk();
        $this->asUser($this->outletUserA, "/api/invoices/{$this->invoiceB}")->assertForbidden();
        $this->asUser($this->outletUserA, "/api/invoices/{$this->invoiceB}/pdf")->assertForbidden();
    }

    public function test_an_unauthenticated_request_is_rejected(): void
    {
        foreach (['/api/invoices', "/api/invoices/{$this->invoiceA}", "/api/invoices/{$this->invoiceA}/pdf", '/api/finance/metrics', '/api/finance/reminders'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_invoice_access_does_not_grant_payment_verification_reversal_or_any_mutation(): void
    {
        $orderId = Invoice::query()->findOrFail($this->invoiceA)->order_id;
        $payment = Payment::query()->create([
            'order_id' => $orderId,
            'amount' => '1000.00',
            'payment_method' => 'bank_transfer',
            'status' => 'pending_verification',
            'outlet_id' => $this->outletA->id,
            'idempotency_key' => 'bd04-pay-'.uniqid(),
            'recorded_by' => $this->outletUserA->id,
        ]);

        // The owner keeps invoices:edit but loses the dedicated payment permissions; finance never had them.
        $this->setLevel('platform_owner', 'payments_verify', RoleMenuAccess::LEVEL_NONE);
        $this->setLevel('platform_owner', 'payments_reverse', RoleMenuAccess::LEVEL_NONE);
        $owner = User::factory()->platformOwner()->create();
        $finance = User::factory()->finance()->create();

        $before = $this->snapshot();

        foreach ([$owner, $finance] as $actor) {
            $this->withHeaders($this->headersFor($actor))->postJson("/api/payments/{$payment->id}/verify", ['verification_reference' => 'REF-1'])->assertForbidden();
            $this->withHeaders($this->headersFor($actor))->postJson("/api/payments/{$payment->id}/reject", ['reason' => 'x'])->assertForbidden();
            $this->withHeaders($this->headersFor($actor))->postJson("/api/payments/{$payment->id}/reverse", ['reason' => 'x', 'idempotency_key' => 'k-'.$actor->id])->assertForbidden();
            // No invoice mutation surface exists for read access.
            $this->withHeaders($this->headersFor($actor))->postJson('/api/invoices', [])->assertStatus(405);
            $this->withHeaders($this->headersFor($actor))->deleteJson("/api/invoices/{$this->invoiceA}")->assertStatus(405);
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertSame('pending_verification', $payment->fresh()->status);
    }

    public function test_the_owner_sees_exactly_what_an_admin_sees_so_existing_invoice_boundaries_are_unchanged(): void
    {
        // Whatever the list excludes or includes for the admin scope (B2B invoices, POS source handling), the owner's scope
        // is identical: BD-04 widens who may read, it does not redefine which records belong to the global scope.
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->platformOwner()->create();

        $adminIds = collect($this->asUser($admin, '/api/invoices?limit=100')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $ownerIds = collect($this->asUser($owner, '/api/invoices?limit=100')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame($adminIds, $ownerIds);
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function headersFor(User $user): array
    {
        return ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']];
    }

    private function asUser(User $user, string $url)
    {
        return $this->withHeaders($this->headersFor($user))->get($url, ['Accept' => 'application/json']);
    }

    private function setLevel(string $role, string $menuKey, string $level): void
    {
        RoleMenuAccess::query()->updateOrCreate(['role' => $role, 'menu_key' => $menuKey], ['level' => $level]);
    }

    /** @return array<string,int> */
    private function snapshot(): array
    {
        return [
            'payments' => Payment::query()->count(),
            'completed_payments' => Payment::query()->where('status', 'completed')->count(),
            'invoices' => Invoice::query()->count(),
            'invoice_paid' => (int) Invoice::query()->where('status', '!=', 'unpaid')->count(),
            'orders' => Order::query()->count(),
            'stock_movements' => StockMovement::query()->count(),
            'stock' => (int) Product::query()->sum('stock_quantity'),
        ];
    }

    private function createInvoice(User $outletUser): int
    {
        $product = Product::factory()->create(['price' => 100000, 'stock_quantity' => 100, 'is_active' => true]);
        $order = $this->withHeaders($this->headersFor($outletUser))->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'idempotency_key' => 'bd04-'.uniqid(),
        ])->assertCreated()->json('data.id');

        $admin = User::factory()->admin()->create();
        $this->withHeaders($this->headersFor($admin))->putJson("/api/orders/{$order}/approve")->assertOk();

        return (int) Invoice::query()->where('order_id', $order)->value('id');
    }
}
