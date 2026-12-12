<?php

declare(strict_types=1);

namespace Siddiqar\AiOpencodeGo;

use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Gateway\OpenAiCompatible\OpenAiCompatibleGateway;
use Laravel\Ai\Providers\Provider;

/**
 * OpenAI-compatible gateway with the OpenCode Go client contract.
 *
 * Besides the required User-Agent and x-opencode-session headers, this gateway
 * corrects three laravel/ai behaviours that would otherwise stop failover:
 * HTTP 500 is treated as overloaded, and a rejected key (HTTP 400 with
 * "invalid api key", 401, or 403) becomes a failoverable exception.
 */
final class OpencodeGoGateway extends OpenAiCompatibleGateway
{
    /**
     * {@inheritdoc}
     */
    protected function client(Provider $provider, ?int $timeout = null): PendingRequest
    {
        $config = $provider->additionalConfiguration();
        $session = resolve(OpencodeSessionContext::class)->header($this->sessionPrefix($config['session_prefix'] ?? null));

        return parent::client($provider, $timeout)->withHeaders([
            'User-Agent' => $this->userAgent($config['user_agent'] ?? null),
            'x-opencode-session' => $session,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    protected function overloadedStatusCodes(): array
    {
        return [500, ...parent::overloadedStatusCodes()];
    }

    /**
     * {@inheritdoc}
     */
    protected function isInvalidApiKey(RequestException $exception): bool
    {
        $response = $exception->response;

        $status = $response->status();

        if ($status === 401 || $status === 403) {
            return true;
        }

        if ($status !== 400) {
            return false;
        }

        $message = strtolower((string) $response->json('error.message', '').' '.$response->body());

        return str_contains($message, 'invalid api key') || str_contains($message, 'invalid_api_key');
    }

    /**
     * {@inheritdoc}
     */
    protected function withErrorHandling(string $providerName, Closure $callback): mixed
    {
        try {
            return parent::withErrorHandling($providerName, $callback);
        } catch (InvalidApiKeyException $exception) {
            throw OpencodeInvalidKeyException::forProvider($providerName, $exception);
        }
    }

    private function userAgent(mixed $configured): string
    {
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $default = config('opencode-go.user_agent', OpencodeGoModels::DEFAULT_USER_AGENT);

        return is_string($default) && trim($default) !== ''
            ? trim($default)
            : OpencodeGoModels::DEFAULT_USER_AGENT;
    }

    private function sessionPrefix(mixed $configured): string
    {
        if (is_string($configured)) {
            return trim($configured);
        }

        $default = config('opencode-go.session_prefix', OpencodeGoModels::DEFAULT_SESSION_PREFIX);

        return is_string($default) ? trim($default) : OpencodeGoModels::DEFAULT_SESSION_PREFIX;
    }
}
