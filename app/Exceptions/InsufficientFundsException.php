<?php

namespace App\Exceptions;

class InsufficientFundsException extends ApiException
{
    public function __construct(int $balance, int $required)
    {
        parent::__construct(
            'Insufficient balance',
            422,
            'insufficient_funds',
            ['balance' => $balance, 'required' => $required]
        );
    }
}
