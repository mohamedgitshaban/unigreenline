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
        parent::__construct(__('accounting.errors.no_payment_method'));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'errors' => ['payment_method_id' => [$this->getMessage()]]], 422);
    }
}
