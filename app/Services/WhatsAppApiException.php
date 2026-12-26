<?php

namespace App\Services;

use RuntimeException;

class WhatsAppApiException extends RuntimeException
{
    public function __construct(string $message, int $apiCode = 0, public readonly int $httpStatus = 0, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message, $apiCode);
    }

    /**
     * Auth/permission errors mean the stored credentials are bad, not the message.
     */
    public function isCredentialError(): bool
    {
        return in_array($this->httpStatus, [401, 403], true) || in_array($this->getCode(), [190, 10, 200], true);
    }

    /**
     * Rate limit or server errors are transient and should trigger queue retries.
     */
    public function isTransient(): bool
    {
        return in_array($this->httpStatus, [429, 500, 502, 503, 504], true)
            || in_array($this->getCode(), [130429, 131056, 131051, 131052, 131053, 1, 2], true);
    }
}
