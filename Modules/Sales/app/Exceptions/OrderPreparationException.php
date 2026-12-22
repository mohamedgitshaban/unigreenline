<?php

namespace Modules\Sales\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * What the warehouse or an administrator asked for cannot be done to this order or item (it is already invoiced,
 * the item is not on it, the other warehouse does not have enough...).
 */
class OrderPreparationException extends RuntimeException
{
    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
