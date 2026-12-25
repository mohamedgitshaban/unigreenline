<?php

namespace Modules\Core\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Tests\TestCase;

/**
 * A record that is not there is answered with a plain message, not the framework's, which names the model class or
 * the route.
 */
class NotFoundMessageTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_missing_record_and_a_missing_route_get_a_plain_message(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $user = User::factory()->recycle(Tenant::factory()->create())->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);

        foreach (['/api/v1/customers/does-not-exist', '/api/v1/sales-orders/does-not-exist', '/api/v1/no-such-endpoint'] as $url) {
            $this->getJson($url)->assertNotFound()->assertExactJson(['message' => 'The requested record was not found.']);
        }

        $this->getJson('/api/v1/customers/does-not-exist', ['Accept-Language' => 'ar'])
            ->assertNotFound()
            ->assertExactJson(['message' => 'لم يتم العثور على السجل المطلوب.']);
    }
}
