<?php

namespace Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\CRM\Models\Customer;
use Modules\Sales\Services\CustomerStatementService;

class CustomerStatementController extends Controller
{
    public function __construct(private readonly CustomerStatementService $statements) {}

    /**
     * Everything that happened on a customer's account between two dates, with the totals
     * (GET /customers/{id}/statement?from=&to=).
     */
    public function show(Request $request, string $id)
    {
        $customer = Customer::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);

        $this->authorize('view', $customer);

        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return response()->json([
            'data' => $this->statements->generate($customer, $data['from'], $data['to'], $request->user()),
        ]);
    }
}
