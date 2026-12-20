<?php

namespace Modules\Accounting\Imports;

use Illuminate\Validation\Rule;
use Modules\Accounting\Exceptions\AccountingRuleException;
use Modules\Accounting\Models\AssetCategory;
use Modules\Accounting\Models\FixedAsset;
use Modules\Accounting\Services\FixedAssetService;
use Modules\Accounting\Support\DepreciationScheduleCalculator;
use Modules\Core\Exceptions\ImportRowException;
use Modules\Core\Imports\ImportDefinition;
use Modules\Core\Models\User;
use Modules\Purchasing\Models\Supplier;

/**
 * Brings in assets the company already owns. Each row is registered exactly as if it had been typed in: a draft, its
 * depreciation board planned, with whatever the row leaves blank (method, duration, salvage value ...) taken from its
 * category. Nothing is posted to the ledger — putting an asset on the books (activate) stays its own step.
 *
 * The category must already exist, and a supplier or the person an asset is assigned to must be found by name / email,
 * otherwise the row is an error. A row is taken once: an asset with the same name, acquisition date, value and serial
 * number is skipped, so importing the same file again adds nothing, while two alike assets with their own serial
 * numbers are both kept.
 */
class FixedAssetImport extends ImportDefinition
{
    public function __construct(User $user, private readonly ?FixedAssetService $assets = null)
    {
        parent::__construct($user);
    }

    public function dateColumns(): array
    {
        return ['acquisition_date', 'depreciation_start_date'];
    }

    public function columns(): array
    {
        return [
            'Name', 'Category', 'Acquisition Date', 'Original Value', 'Salvage Value', 'Depreciation Start Date', 'Method', 'Duration Periods',
            'Period Months', 'Serial Number', 'Location', 'Reference', 'Supplier', 'Assigned To Email', 'Notes',
        ];
    }

    public function requiredColumns(): array
    {
        return ['Name', 'Category', 'Acquisition Date', 'Original Value'];
    }

    public function exampleRow(): array
    {
        return ['Laser printer', 'Office equipment', '2026-01-15', 12000, '', '', '', '', '', 'SN-1001', 'Head office', 'PO-2026-001', '', '', ''];
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:255'],
            'acquisition_date' => ['required', 'date'],
            'original_value' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
            'salvage_value' => ['nullable', 'numeric', 'min:0'],
            'depreciation_start_date' => ['nullable', 'date', 'after_or_equal:acquisition_date'],
            'method' => ['nullable', Rule::in(DepreciationScheduleCalculator::METHODS)],
            'duration_periods' => ['nullable', 'integer', 'min:1', 'max:600'],
            'period_months' => ['nullable', Rule::in([1, 2, 3, 4, 6, 12])],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
            'supplier' => ['nullable', 'string', 'max:255'],
            'assigned_to_email' => ['nullable', 'email', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function persist(array $row, bool $updateExisting): string
    {
        $tenantId = $this->user->tenant_id;
        $serial = $row['serial_number'] ?? null;

        $alreadyThere = FixedAsset::query()
            ->where('tenant_id', $tenantId)
            ->where('name', $row['name'])
            ->whereDate('acquisition_date', $row['acquisition_date'])
            ->where('original_value', round((float) $row['original_value'], 2))
            ->when($serial === null, fn ($query) => $query->whereNull('serial_number'), fn ($query) => $query->where('serial_number', $serial))
            ->exists();

        if ($alreadyThere) {
            return 'skipped';
        }

        $category = AssetCategory::query()->where('tenant_id', $tenantId)->where('name', $row['category'])->first()
            ?? throw new ImportRowException('category', __('accounting.import.no_asset_category', ['name' => $row['category']]));

        $supplierId = isset($row['supplier'])
            ? (Supplier::query()->where('tenant_id', $tenantId)->where('name', $row['supplier'])->value('id')
                ?? throw new ImportRowException('supplier', __('accounting.import.no_supplier', ['name' => $row['supplier']])))
            : null;

        $assignedUserId = isset($row['assigned_to_email'])
            ? (User::query()->where('tenant_id', $tenantId)->where('email', $row['assigned_to_email'])->value('id')
                ?? throw new ImportRowException('assigned_to_email', __('accounting.import.no_user_with_email', ['email' => $row['assigned_to_email']])))
            : null;

        $data = array_filter([
            'name' => $row['name'],
            'category_id' => $category->id,
            'acquisition_date' => $row['acquisition_date'],
            'original_value' => $row['original_value'],
            'salvage_value' => $row['salvage_value'] ?? null,
            'depreciation_start_date' => $row['depreciation_start_date'] ?? null,
            'method' => $row['method'] ?? null,
            'duration_periods' => $row['duration_periods'] ?? null,
            'period_months' => $row['period_months'] ?? null,
            'serial_number' => $serial,
            'location' => $row['location'] ?? null,
            'reference' => $row['reference'] ?? null,
            'supplier_id' => $supplierId,
            'assigned_user_id' => $assignedUserId,
            'notes' => $row['notes'] ?? null,
        ], fn (mixed $value) => $value !== null);

        try {
            ($this->assets ?? app(FixedAssetService::class))->create($data, $this->user);
        } catch (AccountingRuleException $e) {
            throw new ImportRowException('salvage_value', $e->getMessage());
        }

        return 'created';
    }

    public function module(): string
    {
        return 'accounting';
    }

    public function entity(): string
    {
        return 'FixedAsset';
    }
}
