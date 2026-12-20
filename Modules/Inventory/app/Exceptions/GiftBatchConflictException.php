<?php

namespace Modules\Inventory\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class GiftBatchConflictException extends RuntimeException
{
    public function __construct(string $batchNo)
    {
        parent::__construct(__('inventory.errors.gift_batch_conflict', ['batch_no' => $batchNo]));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
