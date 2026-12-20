<?php

namespace Modules\Accounting\Exceptions;

use RuntimeException;

class UnknownAccountCodeException extends RuntimeException
{
    public function __construct(public readonly string $accountCode)
    {
        parent::__construct(__('accounting.errors.unknown_account_code', ['code' => $accountCode]));
    }
}
