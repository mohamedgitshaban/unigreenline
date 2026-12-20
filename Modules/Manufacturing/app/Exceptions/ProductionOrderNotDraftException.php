<?php

namespace Modules\Manufacturing\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ProductionOrderNotDraftException extends RuntimeException
{
    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? __('manufacturing.errors.order_not_draft'));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
