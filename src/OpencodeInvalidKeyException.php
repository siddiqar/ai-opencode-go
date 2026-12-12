<?php

declare(strict_types=1);

namespace Siddiqar\AiOpencodeGo;

use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\FailoverableException;
use Throwable;

/**
 * An OpenCode Go key was rejected.
 *
 * `laravel/ai`'s InvalidApiKeyException is not failoverable, while OpenCode Go
 * reports a bad key as HTTP 400 "invalid api key" (or optionally 401/403). This
 * exception is failoverable so the provider list can move to the next key.
 */
final class OpencodeInvalidKeyException extends AiException implements FailoverableException
{
    public static function forProvider(string $provider, ?Throwable $previous = null): self
    {
        return new self(
            "Missing or invalid API key for OpenCode Go provider [{$provider}].",
            401,
            $previous,
        );
    }
}
