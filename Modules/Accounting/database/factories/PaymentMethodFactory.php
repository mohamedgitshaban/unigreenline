<?php

namespace Modules\Accounting\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Core\Models\Tenant;

/**
 * @extends Factory<PaymentMethod>
 */
class PaymentMethodFactory extends Factory
{
    protected $model = PaymentMethod::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'account_id' => Account::factory()->state(['type' => 'Asset']),
            'name' => fake()->unique()->words(2, true),
            'kind' => 'bank_transfer',
            'active' => true,
        ];
    }

    public function cash(): static
    {
        return $this->state(['kind' => 'cash']);
    }

    public function inactive(): static
    {
        return $this->state(['active' => false]);
    }
}
