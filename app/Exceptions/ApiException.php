<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class ApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public int $status = 422,
        public string $errorCode = 'error',
        public array $extra = [],
    ) {
        parent::__construct($message);
    }

    // Laravel calls this automatically when the exception reaches the handler.
    public function render(): JsonResponse
    {
        return response()->json(
            ['error' => $this->errorCode, 'message' => $this->getMessage()] + $this->extra,
            $this->status
        );
    }
}
