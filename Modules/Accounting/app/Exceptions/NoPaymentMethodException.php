<?php

namespace Modules\Accounting\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A payment was recorded without naming a method and the company has no active cash method to fall back on.
 */
class NoPaymentMethodException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Choose a payment method: this company has no active cash payment method to use by default.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'errors' => ['payment_method_id' => [$this->getMessage()]]], 422);
    }
}
