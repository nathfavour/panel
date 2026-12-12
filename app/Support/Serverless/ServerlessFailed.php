<?php

namespace App\Support\Serverless;

use RuntimeException;

/**
 * A provider call for a serverless app that didn't work. The message is
 * shown as it is, so it never carries a secret; `providerCode` is what the
 * provider called the error (NoSuchBucket, ResourceConflictException, 10007),
 * for the code that decides what to do next.
 */
final class ServerlessFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $providerCode = null, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }

    public function is(string ...$codes): bool
    {
        return $this->providerCode !== null && in_array($this->providerCode, $codes, true);
    }
}
