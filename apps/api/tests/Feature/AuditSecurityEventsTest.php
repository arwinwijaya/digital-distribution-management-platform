<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Audit events for authentication, RBAC matrix and territory changes. */
class AuditSecurityEventsTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role = 'admin'): static
    {
        $user = User::factory()->{$role}()->create();

        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($user)['token']);
    }

    public function test_successful_and_failed_logins_are_audited_without_secrets(): void
    {
        $user = User::factory()->admin()->create(['email' => 'audit.login@ddp.test', 'password' => Hash::make('right-password')]);

        $this->postJson('/api/auth/login', ['email' => 'audit.login@ddp.test', 'password' => 'wrong-password'])->assertUnauthorized();
        $this->postJson('/api/auth/login', ['email' => 'nobody@ddp.test', 'password' => 'whatever'])->assertUnauthorized();
        $ok = $this->postJson('/api/auth/login', ['email' => 'audit.login@ddp.test', 'password' => 'right-password'])->assertOk();

        $success = AuditLog::where('action', 'auth.login')->firstOrFail();
        $this->assertSame($user->id, $success->user_id);
        $this->assertSame('success', $success->result);

        $failures = AuditLog::where('action', 'auth.login_failed')->orderBy('id')->get();
        $this->assertCount(2, $failures);
        $this->assertSame($user->id, $failures[0]->user_id);
        $this->assertNull($failures[1]->user_id, 'an unknown account is not attributed to any user');
        $this->assertSame('failure', $failures[0]->result);

        $everything = json_encode(AuditLog::all()->toArray());
        foreach (['wrong-password', 'right-password', 'whatever', 'audit.login@ddp.test', 'nobody@ddp.test', $ok->json('data.token')] as $secret) {
            $this->assertStringNotContainsString($secret, $everything, 'audit log must not hold credentials, tokens or raw emails');
        }
    }

    public function test_inactive_account_login_is_audited(): void
    {
        User::factory()->admin()->create(['email' => 'off@ddp.test', 'password' => Hash::make('pw-123456'), 'is_active' => false]);
        $this->postJson('/api/auth/login', ['email' => 'off@ddp.test', 'password' => 'pw-123456'])->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_failed', 'result' => 'failure']);
    }

    public function test_rbac_matrix_changes_record_previous_and_new_level_only_for_real_changes(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $auth = ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($owner)['token']];

        $this->withHeaders($auth)->putJson('/api/admin/rbac/matrix', ['cells' => [
            ['role' => 'sales', 'menu_key' => 'products', 'level' => 'read'],   // already read: no event
            ['role' => 'sales', 'menu_key' => 'worktree', 'level' => 'none'],
        ]])->assertOk();
        $before = AuditLog::where('action', 'rbac.cell_changed')->count();

        $this->withHeaders($auth)->putJson('/api/admin/rbac/matrix', ['cells' => [
            ['role' => 'driver', 'menu_key' => 'analytics', 'level' => 'read'],
        ]])->assertOk();

        $event = AuditLog::where('action', 'rbac.cell_changed')->orderByDesc('id')->firstOrFail();
        $this->assertSame('driver:analytics', $event->entity_id);
        $this->assertSame(['role' => 'driver', 'menu_key' => 'analytics', 'previous' => 'none', 'level' => 'read'], $event->summary);
        $this->assertSame($owner->id, $event->user_id);
        $this->assertSame($before + 1, AuditLog::where('action', 'rbac.cell_changed')->count());

        // Replaying the identical change is a no-op and writes no new event.
        $this->withHeaders($auth)->putJson('/api/admin/rbac/matrix', ['cells' => [
            ['role' => 'driver', 'menu_key' => 'analytics', 'level' => 'read'],
        ]])->assertOk();
        $this->assertSame($before + 1, AuditLog::where('action', 'rbac.cell_changed')->count());
    }

    public function test_territory_create_rename_and_outlet_assignment_are_audited(): void
    {
        $created = $this->as()->postJson('/api/admin/territories', ['name' => 'Bandung Barat'])->assertCreated();
        $id = $created->json('data.id');
        $this->assertDatabaseHas('audit_logs', ['action' => 'territory.created', 'entity_id' => (string) $id]);

        $this->as()->patchJson("/api/admin/territories/{$id}", ['name' => 'Bandung Timur'])->assertOk();
        $update = AuditLog::where('action', 'territory.updated')->firstOrFail();
        $this->assertSame(['previous_name' => 'Bandung Barat', 'name' => 'Bandung Timur'], $update->summary);

        $outlet = Outlet::factory()->create();
        $this->as()->postJson("/api/admin/territories/{$id}/assign", ['outlet_id' => $outlet->id])->assertOk();
        $assign = AuditLog::where('action', 'territory.outlet_assigned')->firstOrFail();
        $this->assertSame((string) $outlet->id, $assign->entity_id);
        $this->assertSame($id, $assign->summary['territory_id']);
    }
}
