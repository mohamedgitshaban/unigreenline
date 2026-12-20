<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Tests\TestCase;

/**
 * The words of a dashboard (its names, labels, titles and column headings) follow `Accept-Language`;
 * the figures, the keys that identify each widget and the names read from the database do not change.
 */
class LocalizedDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $user = User::factory()->recycle(Tenant::factory()->create())->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
    }

    public function test_the_dashboard_list_names_each_department_in_the_language_asked_for(): void
    {
        $this->getJson('/api/v1/dashboards')
            ->assertOk()
            ->assertJsonPath('data.*.title', fn (array $titles) => in_array('Sales', $titles, true))
            ->assertJsonFragment(['description' => 'Orders, invoices, collections and deliveries.']);

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson('/api/v1/dashboards')
            ->assertOk()
            ->assertJsonFragment(['module' => 'sales', 'title' => 'المبيعات', 'description' => 'الأوامر والفواتير والتحصيلات والتسليمات.']);
    }

    public function test_a_dashboard_keeps_its_widget_keys_and_numbers_and_translates_the_words(): void
    {
        $english = $this->getJson('/api/v1/dashboards/sales')->assertOk()->json('data');
        $arabic = $this->withHeaders(['Accept-Language' => 'ar'])->getJson('/api/v1/dashboards/sales')->assertOk()->json('data');

        $this->assertSame('Sales', $english['title']);
        $this->assertSame('المبيعات', $arabic['title']);
        $this->assertSame(collect($english['kpis'])->pluck('key')->all(), collect($arabic['kpis'])->pluck('key')->all());
        $this->assertSame(collect($english['kpis'])->pluck('value')->all(), collect($arabic['kpis'])->pluck('value')->all());
        $this->assertSame(collect($english['tables'])->pluck('key')->all(), collect($arabic['tables'])->pluck('key')->all());

        $this->assertContains('Sales value', collect($english['kpis'])->pluck('label')->all());
        $this->assertContains('قيمة المبيعات', collect($arabic['kpis'])->pluck('label')->all());
        $this->assertContains('Oldest overdue invoices', collect($english['tables'])->pluck('title')->all());
        $this->assertContains('أقدم الفواتير المتأخرة', collect($arabic['tables'])->pluck('title')->all());
        $aging = fn (array $dashboard) => collect(collect($dashboard['charts'])->firstWhere('key', 'receivables_aging')['series'])->pluck('label')->all();
        $this->assertSame(['Not due', '1-30 days late', '31-60 days late', 'Over 60 days late'], $aging($english));
        $this->assertSame(['غير مستحقة', 'متأخرة 1-30 يوماً', 'متأخرة 31-60 يوماً', 'متأخرة أكثر من 60 يوماً'], $aging($arabic));
    }
}
