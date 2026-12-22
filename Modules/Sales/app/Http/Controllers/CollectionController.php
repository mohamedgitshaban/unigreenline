<?php

namespace Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Accounting\Http\Resources\PaymentMethodResource;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Core\Http\Controllers\Concerns\Exportable;
use Modules\Core\Http\Controllers\Concerns\Filterable;
use Modules\Core\Http\Controllers\Concerns\ImportsSpreadsheets;
use Modules\Core\Http\Controllers\Concerns\ServesLookups;
use Modules\Core\Http\Controllers\Concerns\Sortable;
use Modules\Core\Http\Resources\UserResource;
use Modules\Core\Models\User;
use Modules\Core\Printing\DocumentPrinter;
use Modules\Core\Support\DataScope;
use Modules\CRM\Models\Customer;
use Modules\Sales\Exceptions\InvalidCollectionAmountException;
use Modules\Sales\Http\Requests\CollectInvoiceRequest;
use Modules\Sales\Http\Requests\RejectCollectionRequest;
use Modules\Sales\Http\Requests\StoreCollectionRequest;
use Modules\Sales\Http\Requests\StoreCustomerCollectionRequest;
use Modules\Sales\Http\Resources\CollectionResource;
use Modules\Sales\Imports\CollectionImport;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Printing\SalesDocuments;
use Modules\Sales\Services\AdminSalesOverrideService;
use Modules\Sales\Services\ConfirmCollectionService;
use Modules\Sales\Services\CreateCollectionService;
use Modules\Sales\Services\CreateCustomerCollectionService;
use Modules\Sales\Services\RejectCollectionService;

class CollectionController extends Controller
{
    use Exportable, Filterable, ImportsSpreadsheets, ServesLookups, Sortable;

    public const RELATIONS = [
        'account',
        'paymentMethod',
        'invoice',
        'invoice.salesOrder',
        'invoice.salesOrder.customer',
        'invoice.salesOrder.customer.salesRep',
        'invoice.salesOrder.customer.salesRep.roles.permissions',
        'invoice.salesOrder.customer.salesRep.permissions',
        'invoice.salesOrder.warehouse',
        'invoice.salesOrder.warehouse.manager',
        'invoice.salesOrder.warehouse.manager.roles.permissions',
        'invoice.salesOrder.warehouse.manager.permissions',
        'invoice.salesOrder.salesRep',
        'invoice.salesOrder.salesRep.roles.permissions',
        'invoice.salesOrder.salesRep.permissions',
        'invoice.customer',
        'invoice.customer.salesRep',
        'invoice.customer.salesRep.roles.permissions',
        'invoice.customer.salesRep.permissions',
        'customer',
        'customer.salesRep',
        'customer.salesRep.roles.permissions',
        'customer.salesRep.permissions',
        'collectedBy',
        'collectedBy.roles.permissions',
        'collectedBy.permissions',
        'confirmedBy',
        'rejectedBy',
    ];

    public function __construct(private readonly CreateCollectionService $createCollection, private readonly DataScope $scope) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Collection::class);

        $query = Collection::query()
            ->where('tenant_id', $request->user()->tenant_id);

        $this->scope->constrainThrough($query, $request->user(), 'invoice.salesOrder', 'sales_rep_id');

        $query->with(self::RELATIONS);

        $this->applyFilters($request, $query, ['id', 'number', 'reference', 'notes', 'invoice_id', 'invoice.number', 'customer.name']);

        $this->applySorting($request, $query);

        if ($export = $this->exportIfRequested(
            $request, $query,
            ['ID', 'Invoice', 'Amount', 'Method', 'Reference', 'Payment Date', 'Notes'],
            fn (Collection $c) => [$c->id, $c->invoice_id, $c->amount, $c->paymentMethod?->name, $c->reference, $c->payment_date->toDateString(), $c->notes],
            'collections',
        )) {
            return $export;
        }

        $collections = $query->paginate($request->integer('per_page', 15))->withQueryString();

        return CollectionResource::collection($collections);
    }

    public function store(StoreCollectionRequest $request)
    {
        $data = $request->validated();
        $data['collected_by'] = $request->user()->id;
        $data['actor_id'] = $request->user()->id;
        $data['actor_name'] = $request->user()->name;
        $data['ip_address'] = $request->ip();

        $collection = $this->createCollection->create($data);

        return (new CollectionResource($collection))->response()->setStatusCode(201);
    }

    /**
     * The payment methods — the one pick-list every payment form reads (GET /collections/payment-methods): the company's
     * active methods, each with the chart account its payments move through. `default` marks the method a payment takes
     * when none is named. A user without `collections.view` gets just `id` and `name`.
     */
    public function paymentMethods(Request $request)
    {
        $query = PaymentMethod::query()->where('tenant_id', $request->user()->tenant_id)->where('active', true);

        if ($this->isLookupOnly($request)) {
            return $this->lookupResponse($request, $query, 100);
        }

        $defaultId = $query->clone()->where('kind', PaymentMethod::KIND_CASH)->orderBy('created_at')->orderBy('id')->value('id');

        $methods = $query->with('account')->orderBy('name')->paginate($request->integer('per_page', 100))->withQueryString();
        foreach ($methods->getCollection() as $method) {
            $method->default = $method->id === $defaultId;
        }

        return PaymentMethodResource::collection($methods);
    }

    /**
     * Collects an invoice in one call (POST /invoices/{id}/collect): the whole remaining balance, in cash, dated today —
     * unless the body names another amount, payment method, reference, date or note.
     */
    public function collectInvoice(CollectInvoiceRequest $request, string $id)
    {
        $invoice = Invoice::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->with('salesOrder')
            ->findOrFail($id);

        $this->authorize('view', $invoice);

        $data = $request->validated();

        if (! isset($data['amount'])) {
            if ((float) $invoice->balance <= 0) {
                throw new InvalidCollectionAmountException($invoice->status === 'void' ? __('sales.errors.void_invoice_collected') : __('sales.errors.invoice_fully_paid'));
            }

            $data['amount'] = (float) $invoice->balance;
        }

        $collection = $this->createCollection->create($data + [
            'invoice_id' => $invoice->id,
            'collected_by' => $request->user()->id,
            'actor_id' => $request->user()->id,
            'actor_name' => $request->user()->name,
            'ip_address' => $request->ip(),
        ]);

        return (new CollectionResource($collection->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    /**
     * An invoice's collections as a paginated list (GET /invoices/{id}/collections).
     */
    public function forInvoice(Request $request, string $id)
    {
        $invoice = Invoice::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->with('salesOrder')
            ->findOrFail($id);

        $this->authorize('view', $invoice);

        $query = Collection::query()
            ->where('invoice_id', $invoice->id)
            ->with(self::RELATIONS);

        $this->applyFilters($request, $query, ['id', 'reference', 'notes']);

        $this->applySorting($request, $query);

        $collections = $query->paginate($request->integer('per_page', 10))->withQueryString();

        return CollectionResource::collection($collections);
    }

    /**
     * What sales reps have collected and finance has not yet confirmed (GET /collections/held): per rep, how many
     * collections and how much, with the overall total. A rep sees their own (and their team's); finance sees everyone's.
     */
    public function held(Request $request)
    {
        $this->authorize('viewAny', Collection::class);

        $query = Collection::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->where('status', Collection::STATUS_PENDING);

        $this->scope->constrain($query, $request->user(), 'collected_by');

        $rows = $query->selectRaw('collected_by, count(*) as collections_count, sum(amount) as total')
            ->groupBy('collected_by')
            ->orderByDesc('total')
            ->get();

        $reps = User::query()->whereIn('id', $rows->pluck('collected_by'))->get()->keyBy('id');

        return response()->json([
            'data' => $rows->map(fn ($row) => [
                'collected_by' => UserResource::make($reps[$row->collected_by]),
                'collections_count' => (int) $row->collections_count,
                'total' => number_format((float) $row->total, 2, '.', ''),
            ])->values(),
            'total' => number_format((float) $rows->sum('total'), 2, '.', ''),
        ]);
    }

    /**
     * Finance confirming it received what a rep collected (POST /collections/{id}/confirm).
     */
    public function confirm(Request $request, string $id, ConfirmCollectionService $confirm)
    {
        $collection = Collection::query()->where('tenant_id', $request->user()->tenant_id)->findOrFail($id);

        $confirm->confirm($collection, $request->user(), $request->ip());

        return new CollectionResource($collection->refresh()->load(self::RELATIONS));
    }

    /**
     * Finance saying it did not receive it (POST /collections/{id}/reject): the collection is undone and kept, with the reason.
     */
    public function reject(RejectCollectionRequest $request, string $id, RejectCollectionService $reject)
    {
        $collection = Collection::query()->where('tenant_id', $request->user()->tenant_id)->findOrFail($id);

        $reject->reject($collection, $request->user(), $request->validated('reason'), $request->ip());

        return new CollectionResource($collection->refresh()->load(self::RELATIONS));
    }

    public function show(Request $request, string $id)
    {
        $collection = Collection::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->with(self::RELATIONS)
            ->findOrFail($id);

        $this->authorize('view', $collection);

        return new CollectionResource($collection);
    }

    /**
     * Deletes a collection in any state, undoing what it did to the invoice, the customer's balance and the books
     * (DELETE /collections/{id}). Needs `collections.delete`, which only the Administrator role has unless it is granted by name.
     */
    public function destroy(Request $request, string $id, AdminSalesOverrideService $adminOverride)
    {
        $collection = Collection::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);

        $this->authorize('view', $collection);

        $adminOverride->deleteCollection($collection, [
            'actor_id' => $request->user()->id,
            'actor_name' => $request->user()->name,
            'ip_address' => $request->ip(),
        ]);

        return response()->noContent();
    }

    /**
     * The payment receipt ready to print (GET /collections/{id}/print).
     */
    public function print(Request $request, string $id, SalesDocuments $documents, DocumentPrinter $printer)
    {
        $collection = Collection::query()->where('tenant_id', $request->user()->tenant_id)->with('invoice.salesOrder')->findOrFail($id);

        $this->authorize('view', $collection);

        return $printer->respond($request, $documents->collection($collection));
    }

    /**
     * One payment from a customer, spread over his open invoices oldest first (POST /customers/{id}/collections).
     * Returns the collections created, one per invoice paid.
     */
    public function storeForCustomer(StoreCustomerCollectionRequest $request, string $id, CreateCustomerCollectionService $collectForCustomer)
    {
        $customer = Customer::query()->where('tenant_id', $request->user()->tenant_id)->findOrFail($id);

        $this->authorize('view', $customer);

        $collections = $collectForCustomer->create($customer, $request->validated() + [
            'collected_by' => $request->user()->id,
            'actor_id' => $request->user()->id,
            'actor_name' => $request->user()->name,
            'ip_address' => $request->ip(),
        ]);

        return CollectionResource::collection(collect($collections)->map->load(self::RELATIONS))->response()->setStatusCode(201);
    }

    public function import(Request $request)
    {
        $this->authorize('create', Collection::class);

        return $this->runImport($request, new CollectionImport($request->user()));
    }

    public function importTemplate(Request $request)
    {
        $this->authorize('create', Collection::class);

        return $this->templateResponse(new CollectionImport($request->user()), 'collections');
    }
}
