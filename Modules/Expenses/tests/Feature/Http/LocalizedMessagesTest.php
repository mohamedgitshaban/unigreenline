<?php

namespace Modules\Expenses\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Expenses\Models\Expense;
use Tests\TestCase;

/**
 * What the expenses endpoints say when they refuse follows `Accept-Language`.
 */
class LocalizedMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_says_an_expense_has_no_receipt_in_the_language_asked_for(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
        $expense = Expense::factory()->recycle($tenant)->create(['receipt_path' => null]);

        $this->getJson("/api/v1/expenses/{$expense->id}/receipt")
            ->assertNotFound()
            ->assertJsonPath('message', 'This expense has no receipt.');

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson("/api/v1/expenses/{$expense->id}/receipt")
            ->assertNotFound()
            ->assertJsonPath('message', 'لا يوجد إيصال لهذا المصروف.');
    }

    public function test_names_the_missing_fields_in_arabic_when_an_expense_is_incomplete(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);

        $response = $this->withHeaders(['Accept-Language' => 'ar'])->postJson('/api/v1/expenses', [])->assertUnprocessable();

        foreach ($response->json('errors') as $field => $messages) {
            $this->assertStringNotContainsString($field, $messages[0], "The message for {$field} still shows the field's code name.");
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $messages[0]);
        }
    }
}
