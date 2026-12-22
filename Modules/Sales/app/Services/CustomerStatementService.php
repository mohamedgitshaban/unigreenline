<?php

namespace Modules\Sales\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection as SupportCollection;
use Modules\Accounting\Http\Resources\PaymentMethodResource;
use Modules\Core\Models\User;
use Modules\Core\Support\DataScope;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\CustomerCredit;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;

/**
 * A customer's statement for a date range: every movement on his account dated inside it, and what he owes.
 *
 * `transactions` lists what happened on each day of the range — invoices issued, payments received, goods
 * returned, money received that settles no invoice — whichever invoice a payment or a return belongs to.
 *
 * In `summary`, `paid_total` adds up the payments dated in the range (the `collection` rows, whichever invoice they
 * paid). The other figures total the invoices *issued* in the range and read their own stored amounts (returned,
 * balance). `outstanding_total` is the customer's whole debt right now, on invoices of any date.
 *
 * Void invoices are not transactions (they were reversed). A user who only sees their team's records gets the
 * invoices, collections and returns they could open anywhere else.
 */
class CustomerStatementService
{
    private const OPEN_STATUSES = ['outstanding', 'partial', 'overdue'];

    /** Order of the day's entries: the sale, then what took money off it. */
    private const TYPE_ORDER = ['invoice' => 0, 'return' => 1, 'collection' => 2, 'credit' => 3];

    public function __construct(private readonly DataScope $scope) {}

    /**
     * @return array{customer: array<string, mixed>, from: string, to: string, summary: array<string, mixed>, transactions: array<int, array<string, mixed>>}
     */
    public function generate(Customer $customer, string $from, string $to, User $viewer): array
    {
        $invoices = $this->invoices($customer, $viewer)
            ->where('status', '!=', 'void')
            ->whereBetween('issued_date', [$from, $to])
            ->get();

        $collections = $this->collections($customer, $viewer)
            ->whereBetween('payment_date', [$from, $to])
            ->with(['invoice:id,number', 'paymentMethod'])
            ->get();

        $returns = $this->returns($customer, $viewer)
            ->whereBetween('return_date', [$from, $to])
            ->with('invoice:id,number')
            ->get();

        $credits = CustomerCredit::query()
            ->where('tenant_id', $customer->tenant_id)
            ->where('customer_id', $customer->id)
            ->whereBetween('payment_date', [$from, $to])
            ->with('paymentMethod')
            ->get();

        $open = fn () => $this->invoices($customer, $viewer)->whereIn('status', self::OPEN_STATUSES);
        $outstanding = $open()->whereNull('payment_method_id')->sum('balance');
        $awaitingCollection = $open()->whereNotNull('payment_method_id')->sum('balance');

        return [
            'customer' => [
                'id' => $customer->id,
                'code' => $customer->code,
                'name' => $customer->name,
                'credit_balance' => $customer->credit_balance,
            ],
            'from' => $from,
            'to' => $to,
            'summary' => [
                'invoices_count' => $invoices->count(),
                'invoiced_total' => $this->money($invoices->sum('total')),
                'paid_total' => $this->money($collections->sum('amount')),
                'returned_total' => $this->money($invoices->sum('returned_total')),
                'remaining_total' => $this->money($invoices->sum('balance')),
                'outstanding_total' => $this->money($outstanding),
                'awaiting_collection_total' => $this->money($awaitingCollection),
            ],
            'transactions' => $this->transactions($invoices, $collections, $returns, $credits),
        ];
    }

    /**
     * @param  SupportCollection<int, Invoice>  $invoices
     * @param  SupportCollection<int, Collection>  $collections
     * @param  SupportCollection<int, ReturnRecord>  $returns
     * @param  SupportCollection<int, CustomerCredit>  $credits
     * @return array<int, array<string, mixed>>
     */
    private function transactions(SupportCollection $invoices, SupportCollection $collections, SupportCollection $returns, SupportCollection $credits): array
    {
        return collect()
            ->concat($invoices->map(fn (Invoice $invoice) => $this->row('invoice', $invoice->id, $invoice->number, $invoice->issued_date->toDateString(), $invoice->total, 0, [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->number,
                'status' => $invoice->status,
            ])))
            ->concat($collections->map(fn (Collection $collection) => $this->row('collection', $collection->id, $collection->number, $collection->payment_date->toDateString(), 0, $collection->amount, [
                'invoice_id' => $collection->invoice_id,
                'invoice_number' => $collection->invoice?->number,
                'payment_method' => PaymentMethodResource::summary($collection->paymentMethod),
                'reference' => $collection->reference,
            ])))
            ->concat($returns->map(fn (ReturnRecord $return) => $this->row('return', $return->id, $return->number, $return->return_date->toDateString(), 0, (float) $return->amount + (float) $return->tax_amount, [
                'invoice_id' => $return->invoice_id,
                'invoice_number' => $return->invoice?->number,
                'return_type' => $return->type,
            ])))
            ->concat($credits->map(fn (CustomerCredit $credit) => $this->row('credit', $credit->id, null, $credit->payment_date->toDateString(), 0, $credit->amount, [
                'payment_method' => PaymentMethodResource::summary($credit->paymentMethod),
                'reference' => $credit->reference,
            ])))
            ->sortBy([
                ['date', 'asc'],
                fn (array $a, array $b) => self::TYPE_ORDER[$a['type']] <=> self::TYPE_ORDER[$b['type']],
                ['id', 'asc'],
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function row(string $type, string $id, ?string $number, string $date, float|string $debit, float|string $credit, array $extra): array
    {
        return [
            'type' => $type,
            'id' => $id,
            'number' => $number,
            'date' => $date,
            'debit' => $this->money($debit),
            'credit' => $this->money($credit),
            'invoice_id' => null,
            'invoice_number' => null,
            'status' => null,
            'payment_method' => null,
            'reference' => null,
            'return_type' => null,
            ...$extra,
        ];
    }

    /**
     * @return Builder<Invoice>
     */
    private function invoices(Customer $customer, User $viewer): Builder
    {
        $query = Invoice::query()
            ->where('tenant_id', $customer->tenant_id)
            ->where('customer_id', $customer->id);

        return $this->scope->constrainThrough($query, $viewer, 'salesOrder', 'sales_rep_id');
    }

    /**
     * @return Builder<Collection>
     */
    private function collections(Customer $customer, User $viewer): Builder
    {
        $query = Collection::query()
            ->counted()
            ->where('tenant_id', $customer->tenant_id)
            ->where('customer_id', $customer->id);

        return $this->scope->constrainThrough($query, $viewer, 'invoice.salesOrder', 'sales_rep_id');
    }

    /**
     * A return made from an invoice is as visible as that invoice; one made without an invoice belongs to the customer alone.
     *
     * @return Builder<ReturnRecord>
     */
    private function returns(Customer $customer, User $viewer): Builder
    {
        $query = ReturnRecord::query()
            ->where('tenant_id', $customer->tenant_id)
            ->where('customer_id', $customer->id)
            ->where('status', 'completed');

        $visible = $this->scope->visibleUserIds($viewer);

        if ($visible === null) {
            return $query;
        }

        return $query->where(fn (Builder $query) => $query
            ->whereNull('invoice_id')
            ->orWhereHas('invoice.salesOrder', fn (Builder $order) => $order->whereIn('sales_rep_id', $visible)));
    }

    private function money(float|int|string $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
