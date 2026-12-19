<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Accounting\Http\Requests\StorePaymentMethodRequest;
use Modules\Accounting\Http\Requests\UpdatePaymentMethodRequest;
use Modules\Accounting\Http\Resources\PaymentMethodResource;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Core\Http\Controllers\Concerns\Filterable;
use Modules\Core\Http\Controllers\Concerns\ManagesRecords;
use Modules\Core\Http\Controllers\Concerns\Sortable;

/**
 * The payment methods a company manages, each tied to a chart account. The pick-list the forms read is
 * GET /collections/payment-methods; a method still used by a payment can't be deleted (409) — retire it with
 * `active: false`.
 */
class PaymentMethodController extends Controller
{
    use Filterable, ManagesRecords, Sortable;

    public function index(Request $request)
    {
        $this->authorize('viewAny', PaymentMethod::class);

        $query = PaymentMethod::query()->with('account')->where('tenant_id', $request->user()->tenant_id);

        $this->applyFilters($request, $query, ['name', 'account.name', 'account.code']);
        $this->applySorting($request, $query);

        return PaymentMethodResource::collection($query->paginate($request->integer('per_page', 50))->withQueryString());
    }

    public function show(Request $request, PaymentMethod $paymentMethod)
    {
        $this->assertSameTenant($request, $paymentMethod);

        $this->authorize('view', $paymentMethod);

        return new PaymentMethodResource($paymentMethod->load('account'));
    }

    public function store(StorePaymentMethodRequest $request)
    {
        $method = PaymentMethod::create($request->validated() + ['tenant_id' => $request->user()->tenant_id]);

        $this->recordAudit($request, 'accounting', 'PaymentMethod', $method, 'INSERT', null, $method->only(['name', 'kind', 'account_id', 'active']));

        return (new PaymentMethodResource($method->load('account')))->response()->setStatusCode(201);
    }

    public function update(UpdatePaymentMethodRequest $request, PaymentMethod $paymentMethod)
    {
        $this->updateRecord($request, $paymentMethod, $request->validated(), 'accounting', 'PaymentMethod');

        return new PaymentMethodResource($paymentMethod->load('account'));
    }

    public function destroy(Request $request, PaymentMethod $paymentMethod)
    {
        return $this->destroyRecord($request, $paymentMethod, 'accounting', 'PaymentMethod');
    }
}
