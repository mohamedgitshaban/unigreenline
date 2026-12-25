<?php

namespace Modules\CRM\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Tests\TestCase;

/**
 * What the customer form can send that used to be refused for no good reason (an empty classification) or accepted
 * when it should not have been (a phone number made of letters).
 */
class CustomerFormValidationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole('Customer Service');
        Sanctum::actingAs($user);
    }

    public function test_a_phone_number_made_of_letters_is_refused_and_written_numbers_are_accepted(): void
    {
        $this->postJson('/api/v1/customers', ['name' => 'Letters', 'type' => 'Clinic', 'phone' => 'abc'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);

        foreach (['01001234567', '0111 222 3333', '+20 122-333-4444', '(02) 2345 6789', '٠١٥٥٦٦٦٧٧٧٨'] as $index => $phone) {
            $this->postJson('/api/v1/customers', ['name' => "Digits {$index}", 'type' => 'Clinic', 'phone' => $phone])->assertCreated();
        }

        $this->postJson('/api/v1/customers', ['name' => 'No phone', 'type' => 'Clinic', 'phone' => null])->assertCreated();
    }

    public function test_the_phone_number_is_checked_when_a_customer_is_changed_too(): void
    {
        $customer = Customer::factory()->recycle($this->tenant)->create(['phone' => '01001234567']);

        $this->putJson("/api/v1/customers/{$customer->id}", ['phone' => '01x'])->assertUnprocessable()->assertJsonValidationErrors(['phone']);
        $this->putJson("/api/v1/customers/{$customer->id}", ['phone' => '0111 222 3333'])->assertOk();
    }

    public function test_an_empty_classification_is_the_default_for_a_new_customer_and_leaves_an_existing_one_alone(): void
    {
        $id = $this->postJson('/api/v1/customers', ['name' => 'No class', 'type' => 'Clinic', 'classification' => null])
            ->assertCreated()
            ->assertJsonPath('data.classification', 'B')
            ->json('data.id');

        $this->putJson("/api/v1/customers/{$id}", ['classification' => 'A'])->assertOk()->assertJsonPath('data.classification', 'A');
        $this->putJson("/api/v1/customers/{$id}", ['classification' => null, 'city' => 'Giza'])->assertOk()->assertJsonPath('data.classification', 'A');

        $this->postJson('/api/v1/customers', ['name' => 'Bad class', 'type' => 'Clinic', 'classification' => 'Z'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['classification']);
    }
}
