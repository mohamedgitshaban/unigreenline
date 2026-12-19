<?php

namespace Modules\Expenses\Imports;

use Illuminate\Support\Carbon;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Accounting\Support\PaymentMethods;
use Modules\Core\Exceptions\ImportRowException;
use Modules\Core\Imports\ImportDefinition;
use Modules\Core\Models\User;
use Modules\Expenses\Models\Expense;
use Modules\Expenses\Models\ExpenseCategory;
use Modules\Expenses\Services\CreateExpenseService;
use Modules\Expenses\Services\ExpenseApprovalService;
use Throwable;

/**
 * Brings in expenses that were already paid. Each row becomes an approved expense (so it is on the books on its
 * date: Dr the category's expense account / Cr Cash or Bank), matched on date + amount + description so the same
 * file imported twice, or the same expense listed on two sheets, is taken once.
 *
 * Also reads the company's two expense lists ("Marketing Expansions" and "Company aset": Date, Item, Cost):
 *  - a date written as a month ("Aug.2025") is the first day of that month; a blank date takes the date the
 *    importer was given to use ({@see self::__construct()}), if any;
 *  - a row with no payment method is paid from the bank, not the till;
 *  - the category comes from the Category column when there is one, otherwise from words in the item (rent,
 *    salaries, advertising, fees ...), otherwise from the category the importer was given for its sheet. Categories
 *    chosen that way are created when missing, on the general administrative expense account; a Category cell
 *    that names a category that doesn't exist is an error.
 */
class ExpenseImport extends ImportDefinition
{
    /** @var array<string, list<string>> Category => words (lower case, Latin or Arabic) in an item that point to it. */
    private const KEYWORDS = [
        'Salaries & Wages' => ['salar', 'payroll', 'مرتب', 'رواتب'],
        'Rent' => ['rent', 'ايجار', 'إيجار'],
        'Government Fees & Licenses' => ['حكومي', 'تسجيل', 'غرام', 'ترخيص', 'licen', 'government', 'registration', 'fine'],
        'Fuel & Transport' => ['fuel', 'transport', 'shipping', 'سيار', 'نقل', 'بنزين'],
        'Marketing' => ['دعاي', 'sponsor', 'advert', 'poster', 'video', 'photo', 'catalog', 'catalouge', 'plan design', 'profile'],
    ];

    /**
     * @param  ?string  $sheet  The sheet to read from a workbook (the importer names both of the company's lists in turn).
     * @param  string  $fallbackCategory  Category for an item whose words match none.
     * @param  ?string  $defaultDate  Date (Y-m-d) for a row with no date at all; without one such a row is an error.
     */
    public function __construct(User $user, private readonly ?string $sheet = null, private readonly string $fallbackCategory = 'General Expenses', private readonly ?string $defaultDate = null)
    {
        parent::__construct($user);
    }

    public function sheetNames(): array
    {
        return $this->sheet === null ? ['Marketing Expansions', 'Company aset', 'Expenses'] : [$this->sheet];
    }

    public function aliases(): array
    {
        return ['date' => 'expense_date', 'item' => 'description', 'cost' => 'amount'];
    }

    public function prepare(array $rows, array $headings): array
    {
        $this->workbookFormat = in_array('item', $headings, true) && in_array('cost', $headings, true);

        if (! $this->workbookFormat) {
            return $rows;
        }

        $rows = array_filter($rows, fn (array $row) => isset($row['description'], $row['amount']));

        foreach ($rows as $sheetRow => $row) {
            $row['expense_date'] = $this->monthToDate($row['expense_date'] ?? null) ?? $this->defaultDate;

            if (! isset($row['category'])) {
                $row['category'] = $this->categoryFor($row['description']);
                $row['derived_category'] = true;
            }

            $rows[$sheetRow] = $row;
        }

        return $rows;
    }

    public function dateColumns(): array
    {
        return ['expense_date'];
    }

    public function columns(): array
    {
        return ['Date', 'Description', 'Amount', 'Category', 'Payee', 'Payment Method', 'Reference'];
    }

    public function requiredColumns(): array
    {
        return ['Date', 'Description', 'Amount'];
    }

    public function exampleRow(): array
    {
        return ['2026-01-15', 'Office rent for January', 5000, 'Rent', 'Landlord', 'bank', 'RENT-01'];
    }

    public function rules(): array
    {
        return [
            'expense_date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:1000'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'category' => [$this->workbookFormat ? 'nullable' : 'required', 'string', 'max:255'],
            'derived_category' => ['nullable', 'boolean'],
            'payee' => ['nullable', 'string', 'max:255'],
            // The name of one of the company's payment methods (or the older cash / bank); left out, Bank Transfer.
            'payment_method' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * The payment method a row names: by name, or `cash` / `bank`; none named means Bank Transfer, as before.
     */
    private function paymentMethodFor(?string $name): PaymentMethod
    {
        $tenantId = $this->user->tenant_id;

        return PaymentMethods::named($tenantId, trim((string) $name) === '' ? 'bank' : $name)
            ?? throw new ImportRowException('payment_method', "There is no payment method named \"{$name}\": use one from GET /collections/payment-methods.");
    }

    public function persist(array $row, bool $updateExisting): string
    {
        $tenantId = $this->user->tenant_id;
        $amount = round((float) $row['amount'], 2);

        $alreadyThere = Expense::query()
            ->where('tenant_id', $tenantId)
            ->where('expense_date', $row['expense_date'])
            ->where('amount', $amount)
            ->where('description', $row['description'])
            ->exists();

        if ($alreadyThere) {
            return 'skipped';
        }

        $category = ExpenseCategory::query()->where('tenant_id', $tenantId)->where('name', $row['category'])->first()
            ?? $this->createCategory($row);

        $actor = ['actor_id' => $this->user->id, 'actor_name' => $this->user->name];

        $expense = app(CreateExpenseService::class)->create([
            'tenant_id' => $tenantId,
            'category_id' => $category->id,
            'payee' => $row['payee'] ?? null,
            'created_by' => $this->user->id,
            'payment_method_id' => $this->paymentMethodFor($row['payment_method'] ?? null)->id,
            'expense_date' => $row['expense_date'],
            'amount' => $amount,
            'reference' => $row['reference'] ?? null,
            'description' => $row['description'],
        ], $actor);

        app(ExpenseApprovalService::class)->approve($expense, $actor);

        return 'created';
    }

    public function module(): string
    {
        return 'expenses';
    }

    public function entity(): string
    {
        return 'Expense';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function createCategory(array $row): ExpenseCategory
    {
        if (! ($row['derived_category'] ?? false)) {
            throw new ImportRowException('category', "No expense category named \"{$row['category']}\".");
        }

        $account = Account::query()->where('tenant_id', $this->user->tenant_id)->where('code', '6200')->first()
            ?? throw new ImportRowException('category', 'The chart of accounts has no account 6200 for a new expense category.');

        return ExpenseCategory::create(['tenant_id' => $this->user->tenant_id, 'account_id' => $account->id, 'name' => $row['category'], 'active' => true]);
    }

    private function categoryFor(string $item): string
    {
        $text = mb_strtolower($item);

        foreach (self::KEYWORDS as $category => $words) {
            foreach ($words as $word) {
                if (str_contains($text, $word)) {
                    return $category;
                }
            }
        }

        return $this->fallbackCategory;
    }

    /**
     * "Aug.2025" / "sep.2025" / "April.2026" => the first of that month. Anything else (a real date) is left as it is.
     */
    private function monthToDate(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^([A-Za-z]+)\.?\s*(\d{4})$/', $value, $match)) {
            try {
                return Carbon::parse("1 {$match[1]} {$match[2]}")->toDateString();
            } catch (Throwable) {
                return $value;
            }
        }

        return $value;
    }
}
