<?php

namespace Modules\CRM\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Notification;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Tests\TestCase;

/**
 * Whoever makes a change and whoever is told about it need not speak the same language: the notification is worded
 * when it is read.
 */
class LocalizedChangeNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $rep;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $this->manager = User::factory()->recycle($tenant)->create();
        $this->manager->assignRole('Sales Manager');
        $this->rep = User::factory()->recycle($tenant)->create(['manager_id' => $this->manager->id]);
        $this->rep->assignRole('Sales Rep');
        $this->customer = Customer::factory()->recycle($tenant)->create(['sales_rep_id' => $this->rep->id, 'name' => 'Nile Farm']);
    }

    public function test_a_change_made_in_english_is_read_in_arabic_by_the_owner_and_in_english_by_a_colleague(): void
    {
        Sanctum::actingAs($this->manager);
        $this->withHeaders(['Accept-Language' => 'en'])
            ->putJson("/api/v1/customers/{$this->customer->id}", ['name' => 'Nile Farms Ltd', 'city' => 'Aswan'])
            ->assertOk();

        $this->assertSame('Customer updated', Notification::query()->where('user_id', $this->rep->id)->sole()->title);

        Sanctum::actingAs($this->rep);
        $this->withHeaders(['Accept-Language' => 'ar'])
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'تحديث العميل')
            ->assertJsonPath('data.0.body', "{$this->manager->name} حدّث العميل \"Nile Farms Ltd\". تم تغيير: الاسم، المدينة.");

        $this->withHeaders(['Accept-Language' => 'en'])
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Customer updated')
            ->assertJsonPath('data.0.body', "{$this->manager->name} updated customer \"Nile Farms Ltd\". Changed: name, city.");
    }
}
