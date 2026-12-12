<?php

declare(strict_types=1);

namespace Siddiqar\AiOpencodeGo;

use Illuminate\Support\Str;

/**
 * Request-scoped holder for the OpenCode Go session identifier.
 *
 * OpenCode Go asks every client to send a stable x-opencode-session header per
 * conversation so it can optimize routing and prompt caching. Long-running
 * workers must set the current Converse thread before a turn and flush it in a
 * finally block so the next turn cannot inherit it.
 */
final class OpencodeSessionContext
{
    private ?string $sessionId = null;

    private ?string $fallbackId = null;

    public function set(?string $sessionId): self
    {
        $sessionId = $sessionId === null ? null : trim($sessionId);

        $this->sessionId = $sessionId === '' ? null : Str::limit($sessionId, 120, '');

        return $this;
    }

    public function get(): ?string
    {
        return $this->sessionId;
    }

    public function flush(): void
    {
        $this->sessionId = null;
        $this->fallbackId = null;
    }

    /**
     * Build the header value, deriving a stable fallback for calls made outside
     * a Converse thread (for example an embedded AI task).
     */
    public function header(string $prefix = OpencodeGoModels::DEFAULT_SESSION_PREFIX): string
    {
        $prefix = trim($prefix);
        $session = $this->sessionId ?? $this->fallbackId();

        return $prefix === '' ? $session : $prefix.'-'.$session;
    }

    private function fallbackId(): string
    {
        return $this->fallbackId ??= (string) Str::uuid();
    }
}
