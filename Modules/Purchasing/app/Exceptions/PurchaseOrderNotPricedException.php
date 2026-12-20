<?php

namespace Modules\Purchasing\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class PurchaseOrderNotPricedException extends RuntimeException
{
    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? __('purchasing.errors.pending_pricing'));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
