<?php

namespace Modules\Sales\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * An administrator's edit or delete of a sales document cannot be carried through: something it would have to undo
 * cannot be undone (the stock was used since, the new total is below what was paid, returns are still on the order).
 * Nothing has been changed when this is thrown.
 */
class AdminOverrideException extends RuntimeException
{
    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
