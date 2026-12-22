<?php

namespace Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Core\Http\Controllers\Concerns\Exportable;
use Modules\Core\Http\Controllers\Concerns\Filterable;
use Modules\Core\Http\Controllers\Concerns\ImportsSpreadsheets;
use Modules\Core\Http\Controllers\Concerns\Sortable;
use Modules\Core\Printing\DocumentPrinter;
use Modules\Core\Support\DataScope;
use Modules\CRM\Models\Customer;
use Modules\Sales\Http\Resources\InvoiceResource;
use Modules\Sales\Http\Resources\SalesOrderLineResource;
use Modules\Sales\Imports\InvoiceImport;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;
use Modules\Sales\Printing\SalesDocuments;
use Modules\Sales\Services\AdminSalesOverrideService;
use Modules\Sales\Services\VoidInvoiceService;
use Modules\Sales\Support\BatchesUsed;
use Modules\Sales\Support\ReturnableQuantities;

class InvoiceController extends Controller
{
    use Exportable, Filterable, ImportsSpreadsheets, Sortable;

    public const RELATIONS = [
        'salesOrder',
        'paymentMethod',
        'salesOrder.customer',
        'salesOrder.customer.salesRep',
        'salesOrder.customer.salesRep.roles.permissions',
        'salesOrder.customer.salesRep.permissions',
        'salesOrder.warehouse',
        'salesOrder.warehouse.manager',
        'salesOrder.warehouse.manager.roles.permissions',
        'salesOrder.warehouse.manager.permissions',
        'salesOrder.salesRep',
        'salesOrder.salesRep.roles.permissions',
        'salesOrder.salesRep.permissions',
        'customer',
        'customer.salesRep',
        'customer.salesRep.roles.permissions',
        'customer.salesRep.permissions',
    ];

    public function __construct(private readonly DataScope $scope) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Invoice::class);

        $query = Invoice::query()
            ->where('tenant_id', $request->user()->tenant_id);

        $this->scope->constrainThrough($query, $request->user(), 'salesOrder', 'sales_rep_id');

        $query->with(self::RELATIONS)->withCount('collections')->addSelect(['lines_count' => self::linesCount()]);

        $this->applyFilters($request, $query, ['id', 'number', 'so_id', 'customer.name']);

        $this->applySorting($request, $query);

        if ($export = $this->exportIfRequested(
            $request, $query,
            ['ID', 'Sales Order', 'Customer', 'Issued Date', 'Due Date', 'Subtotal', 'Tax', 'Total', 'Paid', 'Balance', 'Status'],
            fn (Invoice $i) => [$i->id, $i->so_id, $i->customer_id, $i->issued_date->toDateString(), $i->due_date?->toDateString(), $i->subtotal, $i->tax_amount, $i->total, $i->paid, $i->balance, $i->status],
            'invoices',
        )) {
            return $export;
        }

        $invoices = $query->paginate($request->integer('per_page', 15))->withQueryString();

        return InvoiceResource::collection($invoices);
    }

    public function show(Request $request, string $id)
    {
        $invoice = Invoice::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->with([...self::RELATIONS, 'collections.paymentMethod'])
            ->withCount('collections')
            ->addSelect(['lines_count' => self::linesCount()])
            ->findOrFail($id);

        $this->authorize('view', $invoice);

        return new InvoiceResource($invoice);
    }

    /**
     * The invoice's lines — mirrored from its sales order, there is no
     * invoice_lines table — as their own paginated list.
     */
    public function lines(Request $request, string $id, ReturnableQuantities $returnableQuantities, BatchesUsed $batchesUsed)
    {
        $invoice = Invoice::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->with('salesOrder')
            ->findOrFail($id);

        $this->authorize('view', $invoice);

        $query = SalesOrderLine::query()
            ->where('so_id', $invoice->so_id)
            ->with(['product.category', 'product.supplier']);

        $this->applyFilters($request, $query, ['batch_no', 'product.name', 'product.sku']);

        $this->applySorting($request, $query);

        $lines = $query->paginate($request->integer('per_page', 10))->withQueryString();

        // How much of each line can still be returned, so a return can be filled in without working it out by hand.
        $returnable = $returnableQuantities->forLines($lines->getCollection());
        $lines->getCollection()->each(fn (SalesOrderLine $line) => $line->setAttribute('returnable_qty', $returnable[$line->id]));

        $used = $batchesUsed->forLines($lines->getCollection());
        $lines->getCollection()->each(fn (SalesOrderLine $line) => $line->setAttribute('batches_used', $used[$line->id]));

        return SalesOrderLineResource::collection($lines);
    }

    /**
     * The invoice ready to print (GET /invoices/{id}/print); `?format=json` returns the same content as data.
     */
    public function print(Request $request, string $id, SalesDocuments $documents, DocumentPrinter $printer)
    {
        $invoice = Invoice::query()->where('tenant_id', $request->user()->tenant_id)->with('salesOrder')->findOrFail($id);

        $this->authorize('view', $invoice);

        return $printer->respond($request, $documents->invoice($invoice));
    }

    /**
     * A sales order's invoices as a paginated list (GET /sales-orders/{id}/invoices).
     */
    public function forSalesOrder(Request $request, string $id)
    {
        $salesOrder = SalesOrder::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);

        $this->authorize('view', $salesOrder);

        return $this->paginatedList($request, Invoice::query()->where('so_id', $salesOrder->id));
    }

    /**
     * A customer's invoices as a paginated list (GET /customers/{id}/invoices).
     */
    public function forCustomer(Request $request, string $id)
    {
        $customer = Customer::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);

        $this->authorize('view', $customer);

        $query = Invoice::query()
            ->where('customer_id', $customer->id);

        $this->scope->constrainThrough($query, $request->user(), 'salesOrder', 'sales_rep_id');

        return $this->paginatedList($request, $query);
    }

    /**
     * The invoices of a customer that still owe something — the second step of the collection form, after the customer
     * is chosen (GET /customers/{id}/open-invoices). Oldest due date first, undated ones last.
     */
    public function openForCustomer(Request $request, string $id)
    {
        $customer = Customer::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);

        $this->authorize('view', $customer);

        $query = Invoice::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', ['outstanding', 'partial', 'overdue'])
            ->where('balance', '>', 0);

        $this->scope->constrainThrough($query, $request->user(), 'salesOrder', 'sales_rep_id');

        $query->orderByRaw('due_date is null')->orderBy('due_date')->orderBy('issued_date');

        return $this->paginatedList($request, $query);
    }

    /**
     * @param  Builder<Invoice>  $query
     */
    private function paginatedList(Request $request, Builder $query): AnonymousResourceCollection
    {
        $query->with(self::RELATIONS)
            ->withCount('collections')
            ->addSelect(['lines_count' => self::linesCount()]);

        $this->applyFilters($request, $query, ['id']);

        $this->applySorting($request, $query);

        $invoices = $query->paginate($request->integer('per_page', 10))->withQueryString();

        return InvoiceResource::collection($invoices);
    }

    /**
     * Invoices have no lines relation of their own — count the sales
     * order's lines they mirror.
     *
     * @return Builder<SalesOrderLine>
     */
    private static function linesCount(): Builder
    {
        return SalesOrderLine::query()
            ->selectRaw('count(*)')
            ->whereColumn('sales_order_lines.so_id', 'invoices.so_id');
    }

    public function import(Request $request)
    {
        $this->authorize('create', Invoice::class);

        return $this->runImport($request, new InvoiceImport($request->user()));
    }

    public function importTemplate(Request $request)
    {
        $this->authorize('create', Invoice::class);

        return $this->templateResponse(new InvoiceImport($request->user()), 'invoices');
    }

    /**
     * Invoices are never deleted; "delete" means void (reversing journal
     * entry, balance given back to the customer).
     */
    public function void(Request $request, string $id, VoidInvoiceService $voidInvoice, AdminSalesOverrideService $adminOverride)
    {
        $invoice = Invoice::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);

        $this->authorize('void', $invoice);

        $actor = [
            'actor_id' => $request->user()->id,
            'actor_name' => $request->user()->name,
            'ip_address' => $request->ip(),
        ];

        if (AdminSalesOverrideService::appliesTo($request->user())) {
            $adminOverride->voidInvoice($invoice, $actor);
        } else {
            $voidInvoice->void($invoice, $actor);
        }

        return $this->show($request, $id);
    }
}
