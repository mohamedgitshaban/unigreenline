<?php

namespace Modules\Sales\Imports;

use Illuminate\Support\Collection as Rows;
use Illuminate\Validation\Rule;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Accounting\Support\PaymentMethods;
use Modules\Core\Exceptions\ImportRowException;
use Modules\Core\Imports\ImportDefinition;
use Modules\Core\Support\DataScope;
use Modules\CRM\Models\Customer;
use Modules\CRM\Support\PaymentTerms;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\CustomerCredit;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Services\CreateCollectionService;
use Modules\Sales\Services\RecordCustomerCreditService;

/**
 * Brings in payments received. A row is one payment from one customer; it is spread over that customer's open
 * invoices exactly as a live payment is, one collection per invoice touched (receipt, journal entry on the payment
 * date, invoice and customer balance). The invoices named in the `Invoices` cell are paid first, oldest first; what
 * is left goes to the customer's other open invoices, oldest first. What is still left — the customer paid more
 * than they owed, or owed nothing — is booked as customer credit (the customer's `credit_balance`, Dr the payment method's account /
 * Cr Customer Credits) and reported as a warning so it can be looked at. Something given instead of money (free
 * goods, a discount) is not money received, so what it cannot settle is left out, also with a warning.
 *
 * The company's own reference (CL-0113-1) is kept as the collection's reference and is what makes importing the
 * same file again skip what is already there.
 *
 * Also reads the company's "Collection cycle" ledger (Arabic headings: date, customer code, customer name,
 * customer type, receipt number, supplied, collected, remaining, statement, invoices collected, correction note):
 *  - only rows with something collected are payments; the "supplied" figures are billing, already in the invoices;
 *  - the customer is found by name, told apart by customer type (credit "آجل" / cash "نقدي") when two share a name;
 *  - the statement says how it was paid: cash, bank transfer (InstaPay …), mobile wallet (Vodafone Cash),
 *    cheque. Nothing said means cash;
 *  - a statement about a return ("مرتجع") is skipped, because the invoice sheet already carries that credit;
 *  - a statement about something given instead of money (free goods, a bonus, a discount, a commission) settles
 *    the invoice without bringing money in: no payment method, debited to Sales Revenue instead of Cash or Bank.
 */
class CollectionImport extends ImportDefinition
{
    public function sheetNames(): array
    {
        return ['Collection cycle 24,25,26', 'Collection cycle', 'Collections'];
    }

    public function aliases(): array
    {
        return [
            'date' => 'payment_date',
            self::slug('التاريخ') => 'payment_date',
            self::slug('اسم العميل') => 'customer',
            self::slug('نوع العميل') => 'customer_type',
            self::slug('رقم إيصال') => 'reference',
            self::slug('المحصل') => 'amount',
            self::slug('بيان') => 'statement',
            self::slug('الفواتير المحصلة') => 'invoices',
            self::slug('ملاحظات تصحيح') => 'correction',
        ];
    }

    public function prepare(array $rows, array $headings): array
    {
        $this->workbookFormat = in_array(self::slug('الفواتير المحصلة'), $headings, true);

        if (! $this->workbookFormat) {
            return $rows;
        }

        // The ledger also lists what was supplied; only the rows that collected something are payments.
        $rows = array_filter($rows, fn (array $row) => isset($row['customer']) && (float) ($row['amount'] ?? 0) > 0);

        foreach ($rows as $sheetRow => $row) {
            $statement = $row['statement'] ?? null;
            $row['kind'] = $this->kindOf($statement);
            $row['method'] ??= $this->methodOf($statement, $row['kind']);
            $row['notes'] = implode(' / ', array_filter([$statement, $row['correction'] ?? null])) ?: null;
            $rows[$sheetRow] = $row;
        }

        return $rows;
    }

    public function dateColumns(): array
    {
        return ['payment_date'];
    }

    public function columns(): array
    {
        return ['Date', 'Customer Code', 'Customer', 'Amount', 'Method', 'Reference', 'Invoices', 'Notes'];
    }

    public function requiredColumns(): array
    {
        return ['Date', 'Amount'];
    }

    public function exampleRow(): array
    {
        return ['2026-02-01', 'VP-32714', 'Ahmed Vet', 1000, 'Bank Transfer', 'CL-0113-1', 'SI-0111-112627', ''];
    }

    public function rules(): array
    {
        return [
            'payment_date' => ['required', 'date'],
            'customer_code' => ['nullable', 'string', 'max:40'],
            'customer' => ['required_without:customer_code', 'nullable', 'string'],
            'customer_type' => ['nullable', 'string', 'max:50'],
            'amount' => ['required', 'numeric', 'gt:0'],
            // The name of one of the company's payment methods (GET /collections/payment-methods); left out, the cash method.
            'method' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
            'invoices' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'kind' => ['nullable', Rule::in(['payment', 'settlement', 'return'])],
        ];
    }

    public function persist(array $row, bool $updateExisting): string
    {
        $tenantId = $this->user->tenant_id;
        $reference = $row['reference'] ?? null;

        if ($reference !== null && $this->alreadyImported($reference)) {
            return 'skipped';
        }

        $customer = $this->findCustomer($row);

        if (! app(DataScope::class)->canSee($this->user, $customer->sales_rep_id)) {
            throw new ImportRowException('customer', 'You can only import collections for your own customers or those of your team.');
        }

        if (($row['kind'] ?? 'payment') === 'return') {
            $this->warn(($reference ?? "Collection of {$row['amount']}")." ({$customer->name}): {$row['amount']} is a return, already credited by its return document in the invoice sheet; not imported as a payment.");

            return 'skipped';
        }

        $isSettlement = ($row['kind'] ?? 'payment') === 'settlement';
        $method = $isSettlement ? null : $this->paymentMethodNamed($row['method'] ?? null);
        $remaining = round((float) $row['amount'], 2);
        $created = 0;

        foreach ($this->openInvoices($customer, $row['invoices'] ?? null) as $invoice) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, round((float) $invoice->balance, 2));

            app(CreateCollectionService::class)->create([
                'invoice_id' => $invoice->id,
                'amount' => $take,
                'payment_method_id' => $method?->id,
                'reference' => $reference,
                'payment_date' => $row['payment_date'],
                'notes' => $row['notes'] ?? null,
                'collected_by' => $this->user->id,
                'debit_account_code' => $isSettlement ? '4100' : null,
                'actor_id' => $this->user->id,
                'actor_name' => $this->user->name,
            ]);

            $remaining = round($remaining - $take, 2);
            $created++;
        }

        if ($remaining > 0 && ! $isSettlement && ($row['kind'] ?? 'payment') === 'payment') {
            app(RecordCustomerCreditService::class)->record($customer, [
                'amount' => $remaining,
                'payment_method_id' => $method->id,
                'reference' => $reference,
                'payment_date' => $row['payment_date'],
                'notes' => $row['notes'] ?? null,
                'collected_by' => $this->user->id,
                'actor_id' => $this->user->id,
            ]);

            $this->warn(($reference ?? 'Collection')." ({$customer->name}, {$row['payment_date']}): {$remaining} of {$row['amount']} was more than the customer owed; booked as customer credit.");
            $created++;
        } elseif ($remaining > 0) {
            $this->warn(($reference ?? 'Collection')." ({$customer->name}, {$row['payment_date']}): {$remaining} of {$row['amount']} given instead of money is more than the customer owed; that part was not imported.");
        }

        return $created > 0 ? 'created' : 'skipped';
    }

    public function module(): string
    {
        return 'sales';
    }

    public function entity(): string
    {
        return 'Collection';
    }

    /**
     * The company's payment method a row names; none named means its cash method.
     */
    private function paymentMethodNamed(?string $name): PaymentMethod
    {
        $tenantId = $this->user->tenant_id;

        if (trim((string) $name) === '') {
            return PaymentMethods::default($tenantId);
        }

        return PaymentMethods::named($tenantId, $name)
            ?? throw new ImportRowException('method', "There is no payment method named \"{$name}\": use one from GET /collections/payment-methods.");
    }

    private function alreadyImported(string $reference): bool
    {
        $tenantId = $this->user->tenant_id;

        return Collection::query()->where('tenant_id', $tenantId)->where('reference', $reference)->exists()
            || CustomerCredit::query()->where('tenant_id', $tenantId)->where('reference', $reference)->exists();
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function findCustomer(array $row): Customer
    {
        $query = Customer::query()->where('tenant_id', $this->user->tenant_id);

        if (isset($row['customer_code'])) {
            return $query->where('code', $row['customer_code'])->first()
                ?? throw new ImportRowException('customer_code', "No customer with code \"{$row['customer_code']}\".");
        }

        $matches = $query->where('name', $row['customer'])->get();

        if ($matches->count() > 1 && isset($row['customer_type'])) {
            $terms = PaymentTerms::parse($row['customer_type'])['terms'] ?? PaymentTerms::CREDIT;
            $matches = $matches->where('pay_terms', $terms);
        }

        if ($matches->count() > 1) {
            throw new ImportRowException('customer', "More than one customer is named \"{$row['customer']}\"; give the customer code.");
        }

        return $matches->first() ?? throw new ImportRowException('customer', "No customer named \"{$row['customer']}\".");
    }

    /**
     * The customer's invoices that still owe something, the ones the row names first, each group oldest first.
     *
     * @return Rows<int, Invoice>
     */
    private function openInvoices(Customer $customer, ?string $named): Rows
    {
        // The cell lists numbers separated by spaces, commas (also the Arabic one), and may add "(جزء)" for a part payment.
        $tokens = preg_split('/[\s,،;()]+/u', (string) $named, -1, PREG_SPLIT_NO_EMPTY);

        $open = Invoice::query()
            ->where('tenant_id', $this->user->tenant_id)
            ->where('customer_id', $customer->id)
            ->whereIn('status', ['outstanding', 'partial', 'overdue'])
            ->where('balance', '>', 0)
            ->orderBy('issued_date')->orderBy('id')
            ->get();

        return $open->sortBy(fn (Invoice $invoice) => in_array($invoice->number, $tokens, true) ? 0 : 1, SORT_REGULAR)->values();
    }

    /**
     * What a statement says the money was: a payment, something given instead of money, or a return.
     */
    private function kindOf(?string $statement): string
    {
        $text = mb_strtolower((string) $statement);

        return match (true) {
            str_contains($text, 'مرتجع') => 'return',
            (bool) preg_match('/بدون قيم|bonus|bouns|مسابقه|خصم|mahrous|مقابل قوالب/u', $text) => 'settlement',
            default => 'payment',
        };
    }

    private function methodOf(?string $statement, string $kind): string
    {
        $text = mb_strtolower((string) $statement);

        return match (true) {
            $kind === 'settlement' => 'Other',
            (bool) preg_match('/insta|انستا|bank|trans/u', $text) => 'Bank Transfer',
            str_contains($text, 'cheque') => 'Cheque',
            (bool) preg_match('/voda|فودا/u', $text) => 'Other',
            default => 'Cash',
        };
    }
}
