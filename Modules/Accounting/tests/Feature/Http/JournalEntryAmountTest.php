<?php

namespace Modules\Accounting\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Tests\TestCase;

/**
 * An entry's amount in the list is what its own lines debit, not anything taken from the document it points at, so it
 * does not move when that document is edited later.
 */
class JournalEntryAmountTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_amount_of_an_entry_is_the_sum_of_its_debit_lines_in_the_list_and_the_detail(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Accountant');
        Sanctum::actingAs($user);

        foreach (['5100' => 'Expense', '1300' => 'Asset', '1200' => 'Asset', '4100' => 'Revenue'] as $code => $type) {
            Account::factory()->recycle($tenant)->create(['code' => $code, 'type' => $type]);
        }

        $posting = $this->app->make(JournalPostingService::class);
        $cost = $posting->post($tenant->id, 'SO-1', 'cost of goods', [
            ['account_code' => '5100', 'debit' => 1440],
            ['account_code' => '1300', 'credit' => 1440],
        ]);
        $split = $posting->post($tenant->id, 'SO-1', 'sale', [
            ['account_code' => '1200', 'debit' => 3000.5],
            ['account_code' => '1300', 'debit' => 19.5],
            ['account_code' => '4100', 'credit' => 3020],
        ]);

        $list = collect($this->getJson('/api/v1/journal-entries')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame('1440.00', $list[$cost->id]['amount']);
        $this->assertSame('3020.00', $list[$split->id]['amount']);
        $this->getJson("/api/v1/journal-entries/{$cost->id}")->assertOk()->assertJsonPath('data.amount', '1440.00');
    }
}
