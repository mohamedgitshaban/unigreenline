<?php

namespace Modules\Core\Tests\Feature\Authorization;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Tests\TestCase;

class RetiredPermissionGroupsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The routes of HR and Chat still check their permissions, which no longer exist.
     *
     * @var array<int, string>
     */
    private const READS = [
        '/api/v1/employees', '/api/v1/attendances', '/api/v1/leave-requests', '/api/v1/payroll-runs', '/api/v1/payslips',
        '/api/v1/applicants', '/api/v1/vehicles', '/api/v1/dashboards/hr', '/api/v1/conversations', '/api/v1/chat-users',
    ];

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
    }

    public function test_hr_and_chat_are_closed_to_every_role_but_the_administrator(): void
    {
        foreach (['Owner', 'Auditor', 'Accountant', 'HR Manager', 'Employee', 'Sales Manager', 'Sales Rep'] as $role) {
            Sanctum::actingAs($this->userWith($role));

            foreach (self::READS as $path) {
                $this->assertSame(403, $this->getJson($path)->status(), "{$role} was not refused {$path}");
            }

            $this->postJson('/api/v1/employees', [])->assertForbidden();
            $this->postJson('/api/v1/conversations', [])->assertForbidden();
        }
    }

    public function test_the_administrator_still_reaches_them(): void
    {
        Sanctum::actingAs($this->userWith('Administrator'));

        foreach (['/api/v1/employees', '/api/v1/dashboards/hr', '/api/v1/conversations', '/api/v1/chat-users'] as $path) {
            $this->getJson($path)->assertOk();
        }
    }

    public function test_the_roles_api_neither_lists_nor_accepts_them(): void
    {
        Sanctum::actingAs($this->userWith('Administrator'));

        $response = $this->getJson('/api/v1/permissions')->assertOk();

        $this->assertArrayNotHasKey('hr', $response->json('data'));
        $this->assertArrayNotHasKey('chat', $response->json('data'));
        $this->assertArrayNotHasKey('employees.view', $response->json('endpoints'));
        $this->assertArrayNotHasKey('conversations.view', $response->json('endpoints'));
        $this->postJson('/api/v1/roles', ['name' => 'Recruiter', 'permissions' => ['applicants.view']])->assertUnprocessable()->assertJsonValidationErrors('permissions.0');
    }

    private function userWith(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);

        return $user;
    }
}
