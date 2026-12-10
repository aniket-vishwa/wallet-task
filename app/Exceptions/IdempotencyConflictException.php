<?php

namespace App\Exceptions;

class IdempotencyConflictException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'This Idempotency-Key was already used with a different request body',
            409,
            'idempotency_key_conflict'
        );
    }
}
