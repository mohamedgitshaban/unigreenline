<?php

namespace Modules\Sales\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * An order cannot be invoiced or delivered before the warehouse has said every item is ready.
 */
class OrderNotReadyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('sales.errors.order_not_ready'));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
