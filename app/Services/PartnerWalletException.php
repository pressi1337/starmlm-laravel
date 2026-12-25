<?php

namespace App\Services;

/**
 * A refused wallet operation, carrying the machine code and HTTP status the
 * controller should answer with (e.g. 422 insufficient_balance, 409
 * already_decided, 409 duplicate with the original data).
 */
class PartnerWalletException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly ?array $data = null,
    ) {
        parent::__construct($message);
    }

    /** The response body for this refusal, in the house envelope. */
    public function body(): array
    {
        $body = ['success' => false, 'code' => $this->errorCode, 'message' => $this->getMessage()];
        if ($this->data !== null) {
            $body['data'] = $this->data;
        }

        return $body;
    }
}
