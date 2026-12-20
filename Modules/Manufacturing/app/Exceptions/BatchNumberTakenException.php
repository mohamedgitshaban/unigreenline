<?php

namespace Modules\Manufacturing\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class BatchNumberTakenException extends RuntimeException
{
    public function __construct(string $batchNo)
    {
        parent::__construct(__('manufacturing.errors.batch_number_taken', ['batch_no' => $batchNo]));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
