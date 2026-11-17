<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use App\Models\Setting;
use App\Models\AuditLog;

class Phase1FrontendAuditTest extends TestCase
{
    use RefreshDatabase;

    protected $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->roles()->attach(Role::where('slug', 'super_admin')->first());
        
        // ensure settings exist
        Setting::create(['group' => 'general', 'key' => 'site_name', 'value' => 'Emining']);
    }

    public function test_can_view_users()
    {
        $response = $this->actingAs($this->superAdmin)->getJson('/api/users');
        $response->assertStatus(200);
    }

    public function test_can_view_roles()
    {
        $response = $this->actingAs($this->superAdmin)->getJson('/api/roles');
        $response->assertStatus(200);
    }

    public function test_can_view_and_update_settings()
    {
        $setting = Setting::first();
        
        $response = $this->actingAs($this->superAdmin)->getJson('/api/settings');
        $response->assertStatus(200);

        $update = $this->actingAs($this->superAdmin)->postJson('/api/settings/bulk-update', [
            'settings' => [
                ['id' => $setting->id, 'value' => 'New Name']
            ]
        ]);
        $update->assertStatus(200);
        $this->assertEquals('New Name', $setting->fresh()->value);
    }

    public function test_unauthorized_user_cannot_view_or_update_settings()
    {
        $unauthorizedUser = User::factory()->create();

        $viewResponse = $this->actingAs($unauthorizedUser)->getJson('/api/settings');
        $viewResponse->assertStatus(403);

        $updateResponse = $this->actingAs($unauthorizedUser)->postJson('/api/settings/bulk-update', [
            'settings' => [
                ['id' => 1, 'value' => 'Hacked']
            ]
        ]);
        $updateResponse->assertStatus(403);
    }

    public function test_settings_update_validation_failures()
    {
        $intSetting = Setting::create([
            'group' => 'academic',
            'key' => 'min_attendance_percentage',
            'value' => '75',
            'type' => 'integer'
        ]);

        $invalidResponse = $this->actingAs($this->superAdmin)->postJson('/api/settings/bulk-update', [
            'settings' => [
                ['id' => $intSetting->id, 'value' => '150'] // > 100
            ]
        ]);
        $invalidResponse->assertStatus(422);
        $invalidResponse->assertJsonStructure(['errors']);

        $emailSetting = Setting::create([
            'group' => 'general',
            'key' => 'institution_email',
            'value' => 'info@emining.ac.ke',
            'type' => 'string'
        ]);

        $invalidEmailResponse = $this->actingAs($this->superAdmin)->postJson('/api/settings/bulk-update', [
            'settings' => [
                ['id' => $emailSetting->id, 'value' => 'not-an-email']
            ]
        ]);
        $invalidEmailResponse->assertStatus(422);
    }

    public function test_can_view_audit_logs()
    {
        AuditLog::create([
            'user_id' => $this->superAdmin->id,
            'action' => 'login',
            'auditable_type' => 'App\Models\User',
            'auditable_id' => $this->superAdmin->id,
            'ip_address' => '127.0.0.1'
        ]);

        $response = $this->actingAs($this->superAdmin)->getJson('/api/audit-logs');
        $response->assertStatus(200);
        $response->assertJsonCount(2, 'data');
    }

    public function test_unauthorized_user_cannot_view_audit_logs()
    {
        $unauthorized = User::factory()->create();
        $response = $this->actingAs($unauthorized)->getJson('/api/audit-logs');
        $response->assertStatus(403);
    }

    public function test_audit_logs_filters_and_combinations()
    {
        $otherUser = User::factory()->create(['name' => 'Specific Auditor Target', 'username' => 'audittarget']);

        AuditLog::create([
            'user_id' => $this->superAdmin->id,
            'action' => 'login',
            'description' => 'Super admin logged in',
            'auditable_type' => 'App\Models\User',
            'auditable_id' => $this->superAdmin->id,
            'ip_address' => '192.168.1.10',
            'created_at' => now()->subDays(5)
        ]);

        AuditLog::create([
            'user_id' => $otherUser->id,
            'action' => 'deleted',
            'description' => 'User deleted a record',
            'auditable_type' => 'App\Models\Course',
            'auditable_id' => 99,
            'ip_address' => '10.0.0.1',
            'created_at' => now()->subDay()
        ]);

        // Filter by action
        $resAction = $this->actingAs($this->superAdmin)->getJson('/api/audit-logs?action=deleted');
        $resAction->assertStatus(200);
        $this->assertEquals('deleted', $resAction->json('data.0.action'));

        // Filter by user_id
        $resUser = $this->actingAs($this->superAdmin)->getJson("/api/audit-logs?user_id={$otherUser->id}");
        $resUser->assertStatus(200);
        foreach ($resUser->json('data') as $item) {
            $this->assertEquals($otherUser->id, $item['user_id']);
        }

        // Filter by date range
        $from = now()->subDays(6)->toDateString();
        $to = now()->subDays(4)->toDateString();
        $resDate = $this->actingAs($this->superAdmin)->getJson("/api/audit-logs?date_from={$from}&date_to={$to}");
        $resDate->assertStatus(200);
        $this->assertCount(1, $resDate->json('data'));

        // Combined filter (action + search)
        $resCombined = $this->actingAs($this->superAdmin)->getJson('/api/audit-logs?action=deleted&search=Course');
        $resCombined->assertStatus(200);
        $this->assertCount(1, $resCombined->json('data'));
        $this->assertEquals('deleted', $resCombined->json('data.0.action'));
    }

    public function test_audit_logs_pagination_and_ordering()
    {
        $res = $this->actingAs($this->superAdmin)->getJson('/api/audit-logs?per_page=1');
        $res->assertStatus(200);
        $this->assertCount(1, $res->json('data'));
        $this->assertEquals(1, $res->json('per_page'));
    }

    public function test_audit_logs_invalid_filters_validation()
    {
        // Invalid date range (date_to earlier than date_from)
        $resDate = $this->actingAs($this->superAdmin)->getJson('/api/audit-logs?date_from=2026-10-10&date_to=2026-10-01');
        $resDate->assertStatus(422);
        $resDate->assertJsonStructure(['errors' => ['date_to']]);

        // Invalid user_id
        $resUser = $this->actingAs($this->superAdmin)->getJson('/api/audit-logs?user_id=999999');
        $resUser->assertStatus(422);
        $resUser->assertJsonStructure(['errors' => ['user_id']]);
    }

    public function test_audit_logs_redacts_sensitive_values()
    {
        $log = AuditLog::create([
            'user_id' => $this->superAdmin->id,
            'action' => 'updated',
            'description' => 'User profile updated',
            'auditable_type' => 'App\Models\User',
            'auditable_id' => $this->superAdmin->id,
            'old_values' => [
                'name' => 'Old Name',
                'password' => '$2y$12$oldhashsecretvalue'
            ],
            'new_values' => [
                'name' => 'New Name',
                'password' => '$2y$12$newhashsecretvalue',
                'remember_token' => 'random_token_123'
            ],
            'ip_address' => '127.0.0.1'
        ]);

        $res = $this->actingAs($this->superAdmin)->getJson("/api/audit-logs?search=profile+updated");
        $res->assertStatus(200);
        $retrieved = collect($res->json('data'))->firstWhere('id', $log->id);

        $this->assertNotNull($retrieved);
        $this->assertEquals('Old Name', $retrieved['old_values']['name']);
        $this->assertEquals('********', $retrieved['old_values']['password']);
        $this->assertEquals('New Name', $retrieved['new_values']['name']);
        $this->assertEquals('********', $retrieved['new_values']['password']);
        $this->assertEquals('********', $retrieved['new_values']['remember_token']);
    }

    public function test_can_create_and_update_user_with_roles()
    {
        $teacherRole = Role::where('slug', 'teacher')->first();
        
        $createResponse = $this->actingAs($this->superAdmin)->postJson('/api/users', [
            'name' => 'New Teacher User',
            'username' => 'newteacher',
            'email' => 'newteacher@emining.ac.ke',
            'password' => 'secret1234',
            'roles' => [$teacherRole->id]
        ]);
        $createResponse->assertStatus(200);
        $userId = $createResponse->json('data.id');
        $this->assertDatabaseHas('users', ['username' => 'newteacher']);
        $this->assertDatabaseHas('role_user', ['user_id' => $userId, 'role_id' => $teacherRole->id]);

        // Update
        $updateResponse = $this->actingAs($this->superAdmin)->putJson("/api/users/{$userId}", [
            'name' => 'Updated Teacher Name',
            'username' => 'newteacher',
            'email' => 'newteacher@emining.ac.ke',
            'is_active' => false,
            'roles' => [$teacherRole->id]
        ]);
        $updateResponse->assertStatus(200);
        $this->assertDatabaseHas('users', ['id' => $userId, 'is_active' => false, 'name' => 'Updated Teacher Name']);
    }

    public function test_non_super_admin_cannot_assign_super_admin_role()
    {
        $admin = User::factory()->create();
        $adminRole = Role::where('slug', 'admin')->first();
        $superAdminRole = Role::where('slug', 'super_admin')->first();
        $admin->roles()->attach($adminRole);

        $response = $this->actingAs($admin)->postJson('/api/users', [
            'name' => 'Privilege Escalation Attempt',
            'username' => 'escalate',
            'email' => 'escalate@emining.ac.ke',
            'password' => 'secret1234',
            'roles' => [$superAdminRole->id]
        ]);
        $response->assertStatus(403);
    }

    public function test_user_cannot_delete_themselves()
    {
        $response = $this->actingAs($this->superAdmin)->deleteJson("/api/users/{$this->superAdmin->id}");
        $response->assertStatus(400);
    }

    public function test_can_view_permissions_list()
    {
        $response = $this->actingAs($this->superAdmin)->getJson('/api/permissions');
        $response->assertStatus(200);
        $this->assertNotEmpty($response->json('data'));
    }

    public function test_can_create_and_update_custom_role()
    {
        $viewUsersPerm = \App\Models\Permission::where('slug', 'users.view')->first();

        $createResponse = $this->actingAs($this->superAdmin)->postJson('/api/roles', [
            'name' => 'Custom Auditor',
            'description' => 'Role for auditing users',
            'permissions' => [$viewUsersPerm->id]
        ]);
        $createResponse->assertStatus(201);
        $roleId = $createResponse->json('data.id');

        $this->assertDatabaseHas('roles', ['name' => 'Custom Auditor', 'is_system' => false]);
        $this->assertDatabaseHas('permission_role', ['role_id' => $roleId, 'permission_id' => $viewUsersPerm->id]);

        $updateResponse = $this->actingAs($this->superAdmin)->putJson("/api/roles/{$roleId}", [
            'name' => 'Custom Auditor Updated',
            'description' => 'Updated description'
        ]);
        $updateResponse->assertStatus(200);
        $this->assertDatabaseHas('roles', ['id' => $roleId, 'name' => 'Custom Auditor Updated']);
    }

    public function test_cannot_delete_system_role()
    {
        $adminRole = Role::where('slug', 'admin')->first();
        $response = $this->actingAs($this->superAdmin)->deleteJson("/api/roles/{$adminRole->id}");
        $response->assertStatus(403);
    }

    public function test_cannot_delete_role_assigned_to_users()
    {
        $customRole = Role::create([
            'name' => 'Active Assigned Role',
            'slug' => 'active_assigned_role',
            'is_system' => false
        ]);

        $user = User::factory()->create();
        $user->roles()->attach($customRole);

        $response = $this->actingAs($this->superAdmin)->deleteJson("/api/roles/{$customRole->id}");
        $response->assertStatus(400);
    }
}


