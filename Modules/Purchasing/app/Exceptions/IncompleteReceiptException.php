<?php

namespace Modules\Purchasing\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class IncompleteReceiptException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('purchasing.errors.incomplete_receipt'));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
