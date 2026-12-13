<?php

namespace Modules\Accounting\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\AssetCategory;
use Modules\Accounting\Models\FixedAsset;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Purchasing\Models\Supplier;
use Tests\Concerns\BuildsWorkbooks;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * Assets the company already owns come in as drafts, planned from their category exactly as if they had been
 * registered one by one. Putting them on the books stays a separate, deliberate step (activate), so an import never
 * posts to the ledger.
 */
class FixedAssetImportTest extends TestCase
{
    use BuildsWorkbooks, EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private AssetCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->category = AssetCategory::factory()->recycle($this->tenant)->create(['name' => 'Office equipment', 'method' => 'straight_line', 'duration_periods' => 36, 'salvage_pct' => 10]);
        $this->actingAsRole('Accountant');
    }

    public function test_the_template_downloads_and_imports_back_as_it_is(): void
    {
        $template = $this->get('/api/v1/fixed-assets/import-template')->assertOk()->assertDownload('fixed-assets-import-template.xlsx');

        $this->postJson('/api/v1/fixed-assets/import', ['file' => $this->templateAsUpload($template)])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $asset = FixedAsset::query()->withCount('depreciations')->firstOrFail();
        $this->assertSame('draft', $asset->status);
        $this->assertSame('FA00001', $asset->number);
        $this->assertSame($this->category->id, $asset->category_id);
        $this->assertSame('12000.00', $asset->original_value);
        $this->assertSame('SN-1001', $asset->serial_number);
        $this->assertSame(36, $asset->depreciations_count);
        $this->assertSame('0.00', $asset->accumulated_depreciation);
    }

    public function test_what_a_row_leaves_blank_comes_from_its_category_and_what_it_gives_wins(): void
    {
        $csv = "Name,Category,Acquisition Date,Original Value,Salvage Value,Method,Duration Periods\n"
            ."Printer,Office equipment,2025-03-01,1000,,,\n"
            ."Scanner,Office equipment,2025-03-01,2000,50,declining_balance,12\n";

        $this->postJson('/api/v1/fixed-assets/import', ['file' => UploadedFile::fake()->createWithContent('assets.csv', $csv)])->assertOk()->assertJsonPath('created', 2);

        $printer = FixedAsset::query()->where('name', 'Printer')->firstOrFail();
        $this->assertSame('straight_line', $printer->method);
        $this->assertSame(36, $printer->duration_periods);
        $this->assertSame('100.00', $printer->salvage_value);
        $this->assertSame('2025-03-01', $printer->depreciation_start_date->toDateString());

        $scanner = FixedAsset::query()->where('name', 'Scanner')->firstOrFail();
        $this->assertSame('declining_balance', $scanner->method);
        $this->assertSame(12, $scanner->duration_periods);
        $this->assertSame('50.00', $scanner->salvage_value);
    }

    public function test_the_supplier_and_the_person_it_is_assigned_to_are_found_by_name_and_email(): void
    {
        $supplier = Supplier::factory()->recycle($this->tenant)->create(['name' => 'Interpharma']);
        $holder = User::factory()->recycle($this->tenant)->create(['email' => 'mona@example.com']);
        $csv = "Name,Category,Acquisition Date,Original Value,Supplier,Assigned To Email,Location,Reference,Notes\n"
            ."Laptop,Office equipment,2025-03-01,900,Interpharma,mona@example.com,Front desk,PO-7,Bought used\n";

        $this->postJson('/api/v1/fixed-assets/import', ['file' => UploadedFile::fake()->createWithContent('assets.csv', $csv)])->assertOk();

        $this->assertDatabaseHas('fixed_assets', ['name' => 'Laptop', 'supplier_id' => $supplier->id, 'assigned_user_id' => $holder->id, 'location' => 'Front desk', 'reference' => 'PO-7', 'notes' => 'Bought used']);
    }

    public function test_bad_rows_are_reported_by_row_and_nothing_is_imported(): void
    {
        $csv = "Name,Category,Acquisition Date,Original Value,Salvage Value,Method,Supplier,Assigned To Email\n"
            ."Good,Office equipment,2025-03-01,100,,,,\n"
            ."No category,Spaceship,2025-03-01,100,,,,\n"
            ."Too much salvage,Office equipment,2025-03-01,100,500,,,\n"
            ."Odd method,Office equipment,2025-03-01,100,,magic,,\n"
            ."Odd supplier,Office equipment,2025-03-01,100,,,Nobody Ltd,\n"
            ."Odd holder,Office equipment,2025-03-01,100,,,,nobody@example.com\n"
            ."Free,Office equipment,2025-03-01,0,,,,\n";

        $response = $this->postJson('/api/v1/fixed-assets/import', ['file' => UploadedFile::fake()->createWithContent('assets.csv', $csv)])->assertUnprocessable();

        $this->assertSame([3, 4, 5, 6, 7, 8], array_column($response->json('errors'), 'row'));
        $this->assertDatabaseCount('fixed_assets', 0);
    }

    public function test_the_same_file_imported_twice_is_taken_once_but_two_alike_assets_with_their_own_serials_are_both_kept(): void
    {
        $csv = "Name,Category,Acquisition Date,Original Value,Serial Number\n"
            ."Chair,Office equipment,2025-03-01,300,\n"
            ."Desk,Office equipment,2025-03-01,800,D-1\n"
            ."Desk,Office equipment,2025-03-01,800,D-2\n";
        $file = fn () => ['file' => UploadedFile::fake()->createWithContent('assets.csv', $csv)];

        $this->postJson('/api/v1/fixed-assets/import', $file())->assertOk()->assertJsonPath('created', 3);
        $this->postJson('/api/v1/fixed-assets/import', $file())->assertOk()->assertJsonPath('created', 0)->assertJsonPath('skipped', 3);

        $this->assertDatabaseCount('fixed_assets', 3);
    }

    public function test_importing_never_puts_an_asset_on_the_books(): void
    {
        $csv = "Name,Category,Acquisition Date,Original Value\nPrinter,Office equipment,2025-03-01,1000\n";

        $this->postJson('/api/v1/fixed-assets/import', ['file' => UploadedFile::fake()->createWithContent('assets.csv', $csv)])->assertOk();

        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_only_users_who_can_add_assets_can_import_or_get_the_template(): void
    {
        $this->actingAsRole('Auditor');

        $this->getJson('/api/v1/fixed-assets/import-template')->assertForbidden();
        $this->postJson('/api/v1/fixed-assets/import', ['file' => UploadedFile::fake()->createWithContent('assets.csv', "Name,Category,Acquisition Date,Original Value\n")])->assertForbidden();
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
