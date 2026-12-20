<?php

namespace App\Services\Credits;

use RuntimeException;

/** A usage/balance request the API rejects with 422 {message, code}. */
class CreditException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public function render()
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode], 422);
    }
}
