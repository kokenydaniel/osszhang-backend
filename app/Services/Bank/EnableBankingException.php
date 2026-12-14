<?php

namespace App\Services\Bank;

use RuntimeException;

/**
 * Structured bank-sync failure. The message is user-facing Hungarian and
 * the code is stable for the frontend; neither ever carries amounts,
 * account identifiers or upstream response bodies.
 */
class EnableBankingException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 502,
    ) {
        parent::__construct($message);
    }

    public static function notConfigured(): self
    {
        return new self(
            'bank_not_configured',
            'A banki kapcsolat még nincs beállítva a szerveren.',
            503,
        );
    }
}
