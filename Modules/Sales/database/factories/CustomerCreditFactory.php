<?php

namespace Modules\Sales\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Core\Models\Tenant;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\CustomerCredit;

/**
 * @extends Factory<CustomerCredit>
 */
class CustomerCreditFactory extends Factory
{
    protected $model = CustomerCredit::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'customer_id' => Customer::factory(),
            'collected_by' => null,
            'amount' => 100,
            'payment_method_id' => PaymentMethod::factory()->cash(),
            'reference' => null,
            'payment_date' => now()->toDateString(),
            'notes' => null,
        ];
    }
}
