<?php

declare(strict_types=1);

namespace Siddiqar\AiOpencodeGo;

use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * OpenCode Go connection defaults and the live model catalog.
 *
 * The model list, labels, capabilities, limits, and pricing are fetched from
 * GET {base_url}/models and cached. The hardcoded values are only a minimal
 * fallback for cost estimates when the API cannot be reached; they are not a
 * claim that the model is still offered.
 *
 * @phpstan-type ModelPricing array{input: float, output: float, cache_read: float, cache_write: float}
 * @phpstan-type ModelSpeed array{ttft: int|null, tps: int|null}
 * @phpstan-type ModelMetadata array{
 *     label: string,
 *     pricing: ModelPricing,
 *     type: string,
 *     status: string,
 *     health: string,
 *     reason: string|null,
 *     speed: ModelSpeed,
 *     available: bool,
 *     context_limit: int|null,
 *     output_limit: int|null,
 *     recommended_api: string|null,
 *     last_updated: string|null,
 *     modalities: array<string, mixed>,
 *     capabilities: array<string, mixed>
 * }
 * @phpstan-type ModelStatus array{
 *     service_status: string,
 *     checked_at: int|null,
 *     models: array<string, array{status: string, reason: string|null, speed: ModelSpeed}>,
 *     source: 'api'|'cache'|'fallback'
 * }
 * @phpstan-type ModelCatalog array{
 *     models: array<string, ModelMetadata>,
 *     source: 'api'|'cache'|'fallback',
 *     fetched_at: int|null,
 *     service_status: string,
 *     status_source: 'api'|'cache'|'fallback',
 *     status_checked_at: int|null
 * }
 */
final class OpencodeGoModels
{
    public const string DEFAULT_BASE_URL = 'https://opencode.ai/inference/go/openai/v1';

    public const string DEFAULT_MODEL = 'deepseek-v4.1-flash';

    public const string DEFAULT_SESSION_PREFIX = 'reken';

    public const string DEFAULT_USER_AGENT = 'reken2-assistant/1.0';

    public const string STATUS_URL = 'https://opencode.ai/status/api/status';

    private const string STATUS_CACHE_KEY = 'ai-opencode-go:status';

    /**
     * @return array<string, ModelMetadata>
     */
    public static function all(): array
    {
        return self::catalog()['models'];
    }

    /**
     * The current catalog and where it came from.
     *
     * @return ModelCatalog
     */
    public static function catalog(): array
    {
        $raw = self::rawCatalog();

        if ($raw['source'] === 'fallback') {
            return self::fallbackCatalog();
        }

        return self::decorate($raw['models'], $raw['source'], $raw['fetched_at']);
    }

    /**
     * Cached /models catalog without blocking on status-page polling.
     *
     * @return array{source: 'api'|'cache'|'fallback', fetched_at: int|null, models: array<string, ModelMetadata>}
     */
    private static function rawCatalog(): array
    {
        $allCredentials = OpencodeGoProviderList::allCredentials();

        if ($allCredentials === []) {
            return ['source' => 'fallback', 'fetched_at' => null, 'models' => self::fallbackCatalog()['models']];
        }

        $resolved = self::remember(
            key: self::cacheKey($allCredentials[0]),
            ttl: max(60, (int) config('opencode-go.models_cache_ttl', 3600)),
            lastKnownTtl: max(60, (int) config('opencode-go.models_last_known_ttl', 604800)),
            fetch: static fn (): ?array => self::fetch($allCredentials),
            isValid: static fn (mixed $value): bool => is_array($value)
                && is_array($value['models'] ?? null)
                && $value['models'] !== [],
        );

        if ($resolved === null) {
            return ['source' => 'fallback', 'fetched_at' => null, 'models' => self::fallbackCatalog()['models']];
        }

        /** @var array<string, ModelMetadata> $models */
        $models = $resolved['data']['models'];

        return [
            'source' => $resolved['source'],
            'fetched_at' => is_int($resolved['data']['fetched_at'] ?? null) ? $resolved['data']['fetched_at'] : null,
            'models' => $models,
        ];
    }

    /**
     * Forget the cached catalog and fetch it again.
     *
     * @return ModelCatalog
     */
    public static function refresh(): array
    {
        $credentials = OpencodeGoProviderList::firstCredentials();

        if ($credentials !== null) {
            rescue(static fn (): bool => self::cache()->forget(self::cacheKey($credentials)), false, false);
        }

        rescue(static fn (): bool => self::cache()->forget(self::STATUS_CACHE_KEY), false, false);

        return self::catalog();
    }

    /**
     * @return ModelPricing
     */
    public static function pricingFor(string $model): array
    {
        $models = self::rawCatalog()['models'];
        $pricing = $models[$model]['pricing'] ?? $models[self::DEFAULT_MODEL]['pricing'] ?? self::fallbackPricing();

        return [
            'input' => (float) $pricing['input'],
            'output' => (float) $pricing['output'],
            'cache_read' => (float) $pricing['cache_read'],
            'cache_write' => (float) $pricing['cache_write'],
        ];
    }

    /**
     * @return ModelPricing
     */
    public static function defaultPricing(): array
    {
        return self::pricingFor(self::DEFAULT_MODEL);
    }

    public static function label(string $model): string
    {
        return self::all()[$model]['label'] ?? $model;
    }

    /**
     * The model's API status (`available`, `beta`, ...), or `unavailable` when
     * the live catalog does not list it. `unknown` means the API was unreachable.
     */
    public static function statusFor(string $model): string
    {
        $catalog = self::catalog();

        if (isset($catalog['models'][$model])) {
            return $catalog['models'][$model]['status'];
        }

        return $catalog['source'] === 'fallback' ? 'unknown' : 'unavailable';
    }

    public static function isAvailable(string $model): bool
    {
        return (self::all()[$model]['available'] ?? false) === true;
    }

    /**
     * @return array<string, ModelMetadata>
     */
    public static function available(): array
    {
        return array_filter(
            self::all(),
            static fn (array $model): bool => $model['available'] === true,
        );
    }

    /**
     * Live health from https://opencode.ai/status/api/status (service `go`).
     *
     * @return ModelStatus
     */
    public static function status(): array
    {
        $resolved = self::remember(
            key: self::STATUS_CACHE_KEY,
            ttl: max(5, (int) config('opencode-go.status_cache_ttl', 60)),
            lastKnownTtl: max(60, (int) config('opencode-go.status_last_known_ttl', 3600)),
            fetch: static fn (): ?array => self::fetchStatus(),
            isValid: static fn (mixed $value): bool => is_array($value)
                && is_string($value['service_status'] ?? null)
                && is_array($value['models'] ?? null),
        );

        if ($resolved === null) {
            return ['service_status' => 'unknown', 'checked_at' => null, 'models' => [], 'source' => 'fallback'];
        }

        /** @var array<string, array{status: string, reason: string|null, speed: ModelSpeed}> $models */
        $models = $resolved['data']['models'];

        return [
            'service_status' => (string) $resolved['data']['service_status'],
            'checked_at' => is_int($resolved['data']['checked_at'] ?? null) ? $resolved['data']['checked_at'] : null,
            'models' => $models,
            'source' => $resolved['source'],
        ];
    }

    public static function healthFor(string $model): string
    {
        $catalog = self::catalog();

        if (isset($catalog['models'][$model])) {
            return $catalog['models'][$model]['health'];
        }

        return $catalog['source'] === 'fallback' ? 'unknown' : 'unavailable';
    }

    /**
     * @return ModelSpeed
     */
    public static function speedFor(string $model): array
    {
        $model = self::catalog()['models'][$model] ?? null;

        return is_array($model) ? $model['speed'] : ['ttft' => null, 'tps' => null];
    }

    public static function serviceStatus(): string
    {
        return self::catalog()['service_status'];
    }

    /**
     * @param  array<string, ModelMetadata>  $models
     * @param  'api'|'cache'  $source
     * @return ModelCatalog
     */
    private static function decorate(array $models, string $source, ?int $fetchedAt): array
    {
        $status = self::status();

        foreach ($models as $id => $model) {
            $live = $status['models'][$id] ?? null;
            $health = $live['status'] ?? ($status['source'] === 'fallback' ? 'unknown' : 'unmonitored');

            $models[$id]['health'] = $health;
            $models[$id]['reason'] = $live['reason'] ?? null;
            $models[$id]['speed'] = $live['speed'] ?? ['ttft' => null, 'tps' => null];

            if (in_array($health, ['outage', 'unavailable'], true)) {
                $models[$id]['available'] = false;
            }
        }

        return [
            'models' => $models,
            'source' => $source,
            'fetched_at' => $fetchedAt,
            'service_status' => $status['service_status'],
            'status_source' => $status['source'],
            'status_checked_at' => $status['checked_at'],
        ];
    }

    /**
     * @return array{service_status: string, checked_at: int|null, models: array<string, array{status: string, reason: string|null, speed: ModelSpeed}>}|null
     */
    private static function fetchStatus(): ?array
    {
        $url = config('opencode-go.status_url', self::STATUS_URL);

        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $userAgent = config('opencode-go.user_agent', self::DEFAULT_USER_AGENT);

        try {
            $response = Http::withHeaders([
                'User-Agent' => is_string($userAgent) && trim($userAgent) !== '' ? trim($userAgent) : self::DEFAULT_USER_AGENT,
                'Accept' => 'application/json',
            ])
                ->timeout(max(1, (int) config('opencode-go.models_timeout', 15)))
                ->get(trim($url));
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        return self::normalizeStatus($response->json());
    }

    /**
     * @return array{service_status: string, checked_at: int|null, models: array<string, array{status: string, reason: string|null, speed: ModelSpeed}>}|null
     */
    private static function normalizeStatus(mixed $data): ?array
    {
        if (! is_array($data)) {
            return null;
        }

        $components = is_array($data['components'] ?? null) ? $data['components'] : [];
        $go = Arr::first(
            $components,
            static fn (mixed $component): bool => is_array($component) && ($component['service'] ?? null) === 'go',
        );

        if (! is_array($go)) {
            return null;
        }

        $models = [];
        $breakdown = is_array($go['breakdown'] ?? null) ? $go['breakdown'] : [];

        foreach ($breakdown as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $id = self::stringOrNull($entry['id'] ?? null);

            if ($id === null) {
                continue;
            }

            $speed = is_array($entry['speed'] ?? null) ? $entry['speed'] : [];

            $models[$id] = [
                'status' => self::stringOrNull($entry['status'] ?? null) ?? 'unknown',
                'reason' => self::stringOrNull($entry['reason'] ?? null),
                'speed' => [
                    'ttft' => self::intOrNull($speed['ttft'] ?? null),
                    'tps' => self::intOrNull($speed['tps'] ?? null),
                ],
            ];
        }

        $updatedAt = $data['updatedAt'] ?? null;

        return [
            'service_status' => self::stringOrNull($go['status'] ?? null) ?? 'unknown',
            'checked_at' => is_numeric($updatedAt) ? (int) floor(((float) $updatedAt) / 1000) : time(),
            'models' => $models,
        ];
    }

    /**
     * @param  list<array{name: string, key: string, url: string, user_agent: string}>  $allCredentials
     * @return array{models: array<string, ModelMetadata>, fetched_at: int}|null
     */
    private static function fetch(array $allCredentials): ?array
    {
        $timeout = max(1, (int) config('opencode-go.models_timeout', 15));

        foreach ($allCredentials as $credentials) {
            try {
                $response = Http::withToken($credentials['key'])
                    ->withHeaders([
                        'User-Agent' => $credentials['user_agent'],
                        'Accept' => 'application/json',
                    ])
                    ->timeout($timeout)
                    ->get($credentials['url'].'/models');
            } catch (Throwable) {
                continue;
            }

            if (! $response->successful()) {
                continue;
            }

            $data = $response->json('data');

            if (! is_array($data) || $data === []) {
                continue;
            }

            $models = self::normalize($data);

            if ($models !== []) {
                return ['models' => $models, 'fetched_at' => time()];
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, ModelMetadata>
     */
    private static function normalize(array $data): array
    {
        $models = [];

        foreach ($data as $model) {
            if (! is_array($model)) {
                continue;
            }

            $id = $model['id'] ?? null;

            if (! is_string($id) || trim($id) === '') {
                continue;
            }

            $id = trim($id);
            $cost = is_array($model['cost'] ?? null) ? $model['cost'] : [];
            $textCost = is_array($cost['text'] ?? null) ? $cost['text'] : [];
            $input = is_array($textCost['input'] ?? null) ? $textCost['input'] : [];
            $output = is_array($textCost['output'] ?? null) ? $textCost['output'] : [];
            $cache = is_array($input['cache'] ?? null) ? $input['cache'] : [];
            $limit = is_array($model['limit'] ?? null) ? $model['limit'] : [];
            $status = strtolower(self::stringOrNull($model['status'] ?? null) ?? 'available');

            $models[$id] = [
                'label' => self::stringOrNull($model['name'] ?? null) ?? $id,
                'pricing' => [
                    'input' => self::numberOrZero($input['price'] ?? null),
                    'output' => self::numberOrZero($output['price'] ?? null),
                    'cache_read' => self::numberOrZero($cache['read'] ?? null),
                    'cache_write' => self::cacheWritePrice($cache['write'] ?? null),
                ],
                'type' => self::stringOrNull($model['type'] ?? null) ?? 'chat',
                'status' => $status,
                'health' => 'unknown',
                'reason' => null,
                'speed' => ['ttft' => null, 'tps' => null],
                'available' => ! in_array($status, ['deprecated', 'retired', 'offline', 'disabled'], true),
                'context_limit' => self::intOrNull($limit['context'] ?? null),
                'output_limit' => self::intOrNull($limit['output'] ?? null),
                'recommended_api' => self::stringOrNull($model['recommended_api'] ?? null),
                'last_updated' => self::stringOrNull($model['last_updated'] ?? null),
                'modalities' => is_array($model['modalities'] ?? null) ? $model['modalities'] : [],
                'capabilities' => is_array($model['capabilities'] ?? null) ? $model['capabilities'] : [],
            ];
        }

        return $models;
    }

    /**
     * @return ModelCatalog
     */
    private static function fallbackCatalog(): array
    {
        return [
            'models' => [
                self::DEFAULT_MODEL => [
                    'label' => 'DeepSeek V4.1 Flash',
                    'pricing' => self::fallbackPricing(),
                    'type' => 'chat',
                    'status' => 'unknown',
                    'health' => 'unknown',
                    'reason' => null,
                    'speed' => ['ttft' => null, 'tps' => null],
                    'available' => false,
                    'context_limit' => null,
                    'output_limit' => null,
                    'recommended_api' => 'chat-completions',
                    'last_updated' => null,
                    'modalities' => [],
                    'capabilities' => [],
                ],
            ],
            'source' => 'fallback',
            'fetched_at' => null,
            'service_status' => 'unknown',
            'status_source' => 'fallback',
            'status_checked_at' => null,
        ];
    }

    /**
     * @return ModelPricing
     */
    private static function fallbackPricing(): array
    {
        return [
            'input' => 0.15,
            'output' => 0.60,
            'cache_read' => 0.003,
            'cache_write' => 0.0,
        ];
    }

    /**
     * @param  array{name: string, key: string, url: string, user_agent: string}  $credentials
     */
    private static function cacheKey(array $credentials): string
    {
        return 'ai-opencode-go:models:'.sha1($credentials['url'].'|'.$credentials['name']);
    }

    /**
     * @param  Closure(): ?array<string, mixed>  $fetch
     * @param  Closure(mixed): bool  $isValid
     * @return array{data: array<string, mixed>, source: 'api'|'cache'}|null
     */
    private static function remember(
        string $key,
        int $ttl,
        int $lastKnownTtl,
        Closure $fetch,
        Closure $isValid,
    ): ?array {
        $cached = rescue(static fn (): mixed => self::cache()->get($key), null, false);

        if ($isValid($cached)) {
            /** @var array<string, mixed> $cached */
            return ['data' => $cached, 'source' => 'cache'];
        }

        $lastKnownKey = $key.':last-known';
        $live = $fetch();

        if ($live !== null) {
            rescue(static fn (): bool => self::cache()->put($key, $live, $ttl), false, false);
            rescue(static fn (): bool => self::cache()->put($lastKnownKey, $live, $lastKnownTtl), false, false);

            return ['data' => $live, 'source' => 'api'];
        }

        $lastKnown = rescue(static fn (): mixed => self::cache()->get($lastKnownKey), null, false);

        if ($isValid($lastKnown)) {
            /** @var array<string, mixed> $lastKnown */
            return ['data' => $lastKnown, 'source' => 'cache'];
        }

        return null;
    }

    private static function cache(): Repository
    {
        $store = config('opencode-go.models_cache_store');

        return Cache::store(is_string($store) && trim($store) !== '' ? trim($store) : null);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function numberOrZero(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function cacheWritePrice(mixed $value): float
    {
        $prices = array_map('floatval', array_filter(Arr::flatten(Arr::wrap($value)), 'is_numeric'));

        return $prices === [] ? 0.0 : min($prices);
    }
}
