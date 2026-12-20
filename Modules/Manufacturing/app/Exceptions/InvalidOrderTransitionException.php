<?php

namespace Modules\Manufacturing\Exceptions;

class InvalidOrderTransitionException extends ManufacturingRuleException
{
    public function __construct(string $from, string $to)
    {
        parent::__construct(__('manufacturing.errors.invalid_transition', ['from' => $from, 'to' => $to]), ['from' => $from, 'to' => $to]);
    }
}
