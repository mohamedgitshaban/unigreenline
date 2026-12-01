<?php

namespace Modules\Core\Console\Commands;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Database\Seeders\AccountSeeder;
use Modules\Core\Exceptions\ImportFailedException;
use Modules\Core\Imports\ImportDefinition;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Core\Services\SpreadsheetImportService;
use Modules\CRM\Imports\CustomerImport;
use Modules\Expenses\Imports\ExpenseImport;
use Modules\Inventory\Imports\ProductImport;
use Modules\Inventory\Imports\WarehouseImport;
use Modules\Purchasing\Imports\PurchaseOrderImport;
use Modules\Purchasing\Imports\SupplierImport;
use Modules\Sales\Imports\CollectionImport;
use Modules\Sales\Imports\InvoiceImport;
use Modules\Sales\Models\Invoice;
use Throwable;

/**
 * Loads the company's whole workbook through the same importers the upload buttons use, in the order the
 * sheets depend on each other: warehouses, suppliers (named on the production sheet), products (their factory
 * taken from the production sheet), customers (their kind from the code map), the production orders (which put
 * stock on the shelves), the invoice sheet (sales become delivered orders that take that stock; returns put it
 * back), the collections ledger (settling those invoices) and the two expense lists. All or nothing: if any
 * sheet has an invalid row, nothing is saved and the rows to fix are listed. What could not be used in full
 * (stock that ran out, a payment with no invoice left to settle) is listed as a warning, and does not stop the import.
 */
class ProductionImport extends Command
{
    /** What `--only` accepts, in import order. */
    private const ENTITIES = ['warehouses', 'suppliers', 'products', 'customers', 'purchases', 'invoices', 'collections', 'expenses'];

    /** How many failing rows are listed before the rest are only counted. */
    private const ERROR_LINES = 50;

    /** How many warnings are listed before the rest are only counted. */
    private const WARNING_LINES = 60;

    protected $signature = 'production:import
        {file : Path of the workbook (.xlsx)}
        {--user= : Email of the account the data is imported under (default: the only account)}
        {--only=* : Import only these (warehouses, suppliers, products, customers, purchases, invoices, collections, expenses); repeat for several}
        {--update : Update records that already exist instead of skipping them}
        {--dry-run : Read and check everything, then undo it}';

    protected $description = 'Load the company workbook (masters, production orders, invoices, collections, expenses) into the database';

    public function handle(SpreadsheetImportService $importer): int
    {
        $file = $this->argument('file');

        if (! is_file($file) || ! is_readable($file)) {
            $this->error("Cannot read the file {$file}.");

            return self::FAILURE;
        }

        $only = $this->option('only') ?: self::ENTITIES;
        $unknown = array_diff($only, self::ENTITIES);

        if ($unknown !== []) {
            $this->error('Unknown --only value(s): '.implode(', ', $unknown).'. Choose from '.implode(', ', self::ENTITIES).'.');

            return self::FAILURE;
        }

        $user = $this->actingUser();

        if ($user === null) {
            return self::FAILURE;
        }

        $results = [];
        $warnings = [];
        $entity = '';

        DB::beginTransaction();

        try {
            // Invoices, stock and payments are posted to the chart of accounts. Add the standard accounts the company
            // lacks (never touching ones it has), so a database that was not reset first still imports.
            (new AccountSeeder)->seedTenant(Tenant::query()->findOrFail($user->tenant_id));

            foreach ($this->steps($user) as $step => $imports) {
                if (! in_array($step, $only, true)) {
                    continue;
                }

                foreach ($imports as [$label, $make]) {
                    $entity = $label;
                    $definition = $make();
                    $counts = $importer->run($file, $definition, $user, (bool) $this->option('update'));
                    $results[] = [$label, $counts['created'], $counts['updated'], $counts['skipped']];
                    $warnings = array_merge($warnings, $definition->warnings());
                }
            }
        } catch (ImportFailedException $e) {
            DB::rollBack();
            $this->reportFailure($entity, $e);

            return self::FAILURE;
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error("Nothing was imported. While importing {$entity}: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->table(['Imported', 'Created', 'Updated', 'Skipped'], $results);

        $this->reportWarnings($warnings);

        if ($this->option('dry-run')) {
            DB::rollBack();
            $this->warn('Dry run: everything above was checked and then undone. Nothing was saved.');

            return self::SUCCESS;
        }

        DB::commit();
        $this->info('Imported and saved.');

        return self::SUCCESS;
    }

    /**
     * The imports in order. A step's key is what `--only` names; one step can cover several sheets.
     *
     * @return array<string, list<array{0: string, 1: Closure(): ImportDefinition}>>
     */
    private function steps(User $user): array
    {
        return [
            'warehouses' => [['warehouses', fn () => new WarehouseImport($user)]],
            'suppliers' => [['suppliers', fn () => new SupplierImport($user)]],
            'products' => [['products', fn () => new ProductImport($user)]],
            'customers' => [['customers', fn () => new CustomerImport($user)]],
            'purchases' => [['production orders', fn () => new PurchaseOrderImport($user)]],
            'invoices' => [['invoices and returns', fn () => new InvoiceImport($user)]],
            'collections' => [['collections', fn () => new CollectionImport($user)]],
            'expenses' => [
                ['expenses (marketing)', fn () => new ExpenseImport($user, 'Marketing Expansions', 'Marketing')],
                // The company-asset list has no dates: its costs are dated at the start of trading, the month of the first invoice.
                ['expenses (company assets)', fn () => new ExpenseImport($user, 'Company aset', 'General Expenses', $this->tradingStart($user))],
            ],
        ];
    }

    private function tradingStart(User $user): string
    {
        $first = Invoice::query()->where('tenant_id', $user->tenant_id)->min('issued_date');

        return Carbon::parse($first ?? today())->startOfMonth()->toDateString();
    }

    /**
     * @param  list<string>  $warnings
     */
    private function reportWarnings(array $warnings): void
    {
        if ($warnings === []) {
            return;
        }

        $this->newLine();
        $this->warn(count($warnings).' thing(s) could not be used in full (the import went ahead):');

        foreach (array_slice($warnings, 0, self::WARNING_LINES) as $warning) {
            $this->line("  - {$warning}");
        }

        if (count($warnings) > self::WARNING_LINES) {
            $this->line('  ...and '.(count($warnings) - self::WARNING_LINES).' more.');
        }

        $this->newLine();
    }

    /**
     * Says which sheet failed and lists every row to fix, one per line, so the whole file can be corrected in one go.
     */
    private function reportFailure(string $entity, ImportFailedException $e): void
    {
        if ($e->rowErrors === []) {
            $this->error("Nothing was imported. The {$entity} sheet could not be used: {$e->getMessage()}");

            return;
        }

        $this->error('Nothing was imported. The '.$entity.' sheet has '.count($e->rowErrors).' row(s) to fix:');

        foreach (array_slice($e->rowErrors, 0, self::ERROR_LINES) as $error) {
            foreach ($error['errors'] as $column => $messages) {
                foreach ($messages as $message) {
                    $this->line("  Row {$error['row']} ({$column}): {$message}");
                }
            }
        }

        if (count($e->rowErrors) > self::ERROR_LINES) {
            $this->line('  ...and '.(count($e->rowErrors) - self::ERROR_LINES).' more row(s).');
        }
    }

    private function actingUser(): ?User
    {
        $email = $this->option('user');
        $users = User::query()->when($email, fn ($query) => $query->where('email', $email))->limit(2)->get();

        if ($users->count() === 1) {
            return $users->first();
        }

        $this->error($users->isEmpty()
            ? ($email ? "No account with the email {$email}." : 'There is no account yet. Run production:reset first.')
            : 'There is more than one account; say which one to import under with --user=email.');

        return null;
    }
}
