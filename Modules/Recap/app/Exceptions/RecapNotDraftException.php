<?php

namespace Modules\Recap\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class RecapNotDraftException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('recap.errors.not_draft'));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
