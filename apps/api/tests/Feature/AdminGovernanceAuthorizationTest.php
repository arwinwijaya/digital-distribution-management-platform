<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\RoleMenuAccess;
use App\Models\SalesChannel;
use App\Models\User;
use App\Services\AuthService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Checkpoint D (D.1 settings, D.2 audit log, BD-07 product / sales-channel writes): backend authorization is decided by
 * the RBAC matrix per request, settings changes carry the previous value in the audit trail, and the audit log is
 * read-only both over HTTP and at model level.
 */
class AdminGovernanceAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function actAs(?User $user, string $method, string $url, array $body = [])
    {
        Cache::flush();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        if ($user) {
            $this->withHeaders(['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']]);
        }

        return $this->{$method}($url, $body);
    }

    private function setLevel(string $role, string $menuKey, string $level): void
    {
        RoleMenuAccess::query()->updateOrCreate(['role' => $role, 'menu_key' => $menuKey], ['level' => $level]);
    }

    /** @return array<string, User> */
    private function nonPrivileged(): array
    {
        return [
            'finance' => User::factory()->finance()->create(),
            'sales' => User::factory()->sales()->create(),
            'outlet' => User::factory()->outlet()->create(),
            'driver' => User::factory()->driver()->create(),
        ];
    }

    // --- Settings (D.1) --------------------------------------------------------------------------------------------

    public function test_settings_are_readable_and_writable_by_owner_and_admin_only_and_unknown_keys_are_ignored(): void
    {
        foreach ([User::factory()->platformOwner()->create(), User::factory()->admin()->create()] as $user) {
            $this->actAs($user, 'getJson', '/api/admin/settings')->assertOk();
            $this->actAs($user, 'patchJson', '/api/admin/settings', ['company_name' => 'PT Uji', 'database_password' => 'x', 'app_key' => 'y'])->assertOk();
        }
        $stored = (new SettingsService)->all();
        $this->assertSame('PT Uji', $stored['company_name']);
        $this->assertArrayNotHasKey('database_password', $stored);
        $this->assertArrayNotHasKey('app_key', $stored);
        $this->assertDatabaseMissing('app_settings', ['key' => 'database_password']);
    }

    public function test_settings_are_denied_to_other_roles_and_to_unauthenticated_callers_and_never_mutate(): void
    {
        $before = (new SettingsService)->all();
        foreach ($this->nonPrivileged() as $role => $user) {
            $this->actAs($user, 'getJson', '/api/admin/settings')->assertForbidden();
            $this->actAs($user, 'patchJson', '/api/admin/settings', ['company_name' => "Hacked-$role"])->assertForbidden();
        }
        $this->actAs(null, 'getJson', '/api/admin/settings')->assertUnauthorized();
        $this->actAs(null, 'patchJson', '/api/admin/settings', ['company_name' => 'x'])->assertUnauthorized();

        $this->assertSame($before, (new SettingsService)->all());
    }

    public function test_revoking_the_settings_permission_from_the_owner_takes_effect_immediately(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $this->actAs($owner, 'patchJson', '/api/admin/settings', ['company_name' => 'A'])->assertOk();

        $this->setLevel('platform_owner', 'kasir_settings', RoleMenuAccess::LEVEL_READ);
        $this->actAs($owner, 'patchJson', '/api/admin/settings', ['company_name' => 'B'])->assertForbidden();
        $this->assertSame('A', (new SettingsService)->all()['company_name']);
    }

    public function test_a_settings_change_is_audited_with_actor_new_and_previous_values_and_invalid_input_is_not(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $this->actAs($owner, 'patchJson', '/api/admin/settings', ['company_name' => 'Nama Lama'])->assertOk();
        $this->actAs($owner, 'patchJson', '/api/admin/settings', ['company_name' => 'Nama Baru'])->assertOk();

        $audit = AuditLog::query()->where('action', 'settings.updated')->latest('id')->firstOrFail();
        $this->assertSame($owner->id, $audit->user_id);
        $this->assertSame('Nama Baru', $audit->summary['company_name']);
        $this->assertSame('Nama Lama', $audit->summary['previous_company_name']);

        $count = AuditLog::query()->where('action', 'settings.updated')->count();
        $this->actAs($owner, 'patchJson', '/api/admin/settings', ['receipt_default_paper' => 'poster'])->assertStatus(422);
        $this->assertSame($count, AuditLog::query()->where('action', 'settings.updated')->count());
        $this->assertSame('Nama Baru', (new SettingsService)->all()['company_name']);
    }

    // --- Audit log (D.2) -------------------------------------------------------------------------------------------

    public function test_the_audit_log_is_readable_by_owner_and_admin_only_and_exposes_no_secrets(): void
    {
        $actor = User::factory()->admin()->create(['email' => 'actor-secret@example.com']);
        AuditLog::create(['user_id' => $actor->id, 'action' => 'x.test', 'entity_type' => 'x', 'entity_id' => '1', 'result' => 'success', 'summary' => ['a' => 1]]);

        foreach ([User::factory()->platformOwner()->create(), User::factory()->admin()->create()] as $user) {
            $body = $this->actAs($user, 'getJson', '/api/admin/audit-logs?limit=5')->assertOk()->getContent();
            $this->assertStringNotContainsString('actor-secret@example.com', $body, 'actor email must not be exposed');
            $this->assertStringNotContainsString('password', strtolower($body));
        }
        foreach ($this->nonPrivileged() as $user) {
            $this->actAs($user, 'getJson', '/api/admin/audit-logs')->assertForbidden();
        }
        $this->actAs(null, 'getJson', '/api/admin/audit-logs')->assertUnauthorized();
    }

    public function test_the_audit_log_has_no_write_surface_over_http(): void
    {
        $log = AuditLog::create(['action' => 'x.test', 'entity_type' => 'x', 'entity_id' => '1', 'result' => 'success']);
        $owner = User::factory()->platformOwner()->create();

        foreach ([['postJson', '/api/admin/audit-logs'], ['putJson', "/api/admin/audit-logs/{$log->id}"], ['patchJson', "/api/admin/audit-logs/{$log->id}"], ['deleteJson', "/api/admin/audit-logs/{$log->id}"], ['deleteJson', '/api/admin/audit-logs']] as [$method, $url]) {
            $this->assertContains($this->actAs($owner, $method, $url)->getStatusCode(), [404, 405], "$method $url must not exist");
        }
        $this->assertDatabaseHas('audit_logs', ['id' => $log->id]);
    }

    public function test_audit_records_cannot_be_updated_or_deleted_through_the_application_model(): void
    {
        $log = AuditLog::create(['action' => 'x.test', 'entity_type' => 'x', 'entity_id' => '1', 'result' => 'success', 'summary' => ['a' => 1]]);

        $this->expectException(\LogicException::class);
        try {
            $log->update(['result' => 'tampered']);
        } finally {
            $this->assertSame('success', $log->fresh()->result);
        }
    }

    public function test_audit_records_cannot_be_deleted_through_the_application_model(): void
    {
        $log = AuditLog::create(['action' => 'x.test', 'entity_type' => 'x', 'entity_id' => '1', 'result' => 'success']);

        try {
            $log->delete();
            $this->fail('deleting an audit record must be refused');
        } catch (\LogicException) {
            $this->assertDatabaseHas('audit_logs', ['id' => $log->id]);
        }
        try {
            AuditLog::query()->whereKey($log->id)->get()->each->delete();
            $this->fail('deleting an audit record must be refused');
        } catch (\LogicException) {
            $this->assertDatabaseHas('audit_logs', ['id' => $log->id]);
        }
    }

    public function test_the_database_itself_refuses_set_based_update_and_delete_of_audit_rows_but_allows_user_removal(): void
    {
        $user = User::factory()->admin()->create();
        $log = AuditLog::create(['user_id' => $user->id, 'action' => 'x.test', 'entity_type' => 'x', 'entity_id' => '1', 'result' => 'success', 'summary' => ['a' => 1]]);

        foreach ([
            fn () => \DB::table('audit_logs')->where('id', $log->id)->update(['result' => 'tampered']),
            fn () => \DB::table('audit_logs')->where('id', $log->id)->update(['summary' => '{"a":2}']),
            fn () => \DB::table('audit_logs')->where('id', $log->id)->update(['user_id' => null, 'action' => 'other']),
            fn () => \DB::table('audit_logs')->where('id', $log->id)->delete(),
            fn () => \DB::table('audit_logs')->delete(),
        ] as $attempt) {
            try {
                // A savepoint, so a refused statement does not abort the surrounding PostgreSQL test transaction.
                \DB::transaction($attempt);
                $this->fail('the database must refuse to change or remove an audit row');
            } catch (\Illuminate\Database\QueryException) {
                $this->assertSame('success', \DB::table('audit_logs')->where('id', $log->id)->value('result'));
            }
        }

        // The FK's ON DELETE SET NULL (account removal) is the one allowed change and leaves every other column intact.
        \DB::table('users')->where('id', $user->id)->delete();
        $row = \DB::table('audit_logs')->where('id', $log->id)->first();
        $this->assertNull($row->user_id);
        $this->assertSame('x.test', $row->action);
    }

    // --- Product and sales-channel writes (matrix only) ------------------------------------------------------------

    public function test_product_and_sales_channel_writes_follow_the_matrix_for_owner_and_deny_other_roles(): void
    {
        $owner = User::factory()->platformOwner()->create();

        $product = $this->actAs($owner, 'postJson', '/api/admin/products', ['name' => 'Produk Owner', 'sku' => 'SKU-OWN-1', 'price' => 1000, 'stock_quantity' => 0])->assertCreated()->json('data.id');
        $channel = $this->actAs($owner, 'postJson', '/api/admin/sales-channels', ['code' => 'OWN-1', 'name' => 'Kanal Owner', 'type' => SalesChannel::TYPES[0]])->assertCreated()->json('data.id');

        foreach ($this->nonPrivileged() as $user) {
            $this->actAs($user, 'postJson', '/api/admin/products', ['name' => 'X', 'sku' => 'SKU-NO-'.$user->id, 'price' => 1])->assertForbidden();
            $this->actAs($user, 'patchJson', "/api/admin/products/{$product}/details", ['name' => 'Rusak'])->assertForbidden();
            $this->actAs($user, 'deleteJson', "/api/admin/products/{$product}")->assertForbidden();
            $this->actAs($user, 'postJson', '/api/admin/sales-channels', ['code' => 'NO-'.$user->id, 'name' => 'X', 'type' => SalesChannel::TYPES[0]])->assertForbidden();
            $this->actAs($user, 'deleteJson', "/api/admin/sales-channels/{$channel}")->assertForbidden();
        }
        $this->assertSame('Produk Owner', Product::findOrFail($product)->name);
        $this->assertTrue((bool) SalesChannel::findOrFail($channel)->is_active);

        $this->setLevel('platform_owner', 'admin_products', RoleMenuAccess::LEVEL_READ);
        $this->actAs($owner, 'deleteJson', "/api/admin/products/{$product}")->assertForbidden();
        $this->assertNotNull(Product::find($product));
    }
}
