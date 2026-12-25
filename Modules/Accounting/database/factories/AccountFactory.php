<?php

namespace Modules\Accounting\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Accounting\Models\Account;
use Modules\Core\Models\Tenant;

/**
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    protected $model = Account::class;

    /** The first code a factory account takes: above every account the system creates (1000-6700) and below the ones tests name themselves (9999). */
    private const FIRST_CODE = 7001;

    private const CODES = 2998;

    private static int $issued = 0;

    /**
     * A random code could land on one of the 43 system accounts (1130, 5000...) and fail the unique index now and then,
     * so the codes are handed out in turn from a range the system never uses.
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'code' => (string) (self::FIRST_CODE + self::$issued++ % self::CODES),
            'name' => fake()->unique()->words(2, true),
            'type' => fake()->randomElement(['Asset', 'Liability', 'Equity', 'Revenue', 'Expense']),
            'level' => 1,
            'parent_id' => null,
            'active' => true,
        ];
    }
}
