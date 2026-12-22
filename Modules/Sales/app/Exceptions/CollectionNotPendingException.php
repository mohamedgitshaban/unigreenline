<?php

namespace Modules\Sales\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class CollectionNotPendingException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('sales.errors.collection_not_pending'));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
