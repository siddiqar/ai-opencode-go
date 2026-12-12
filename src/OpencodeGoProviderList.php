<?php

declare(strict_types=1);

namespace Siddiqar\AiOpencodeGo;

use Illuminate\Support\Env;

/**
 * Builds the ordered OpenCode Go provider series from the platform key list.
 *
 * There is no registry or database credential table: every key becomes a
 * standard laravel/ai provider (`opencode-go-1`, `opencode-go-2`, ...), and the
 * map returned by providers() is passed to Agent::prompt() so laravel/ai's
 * native failover walks the keys in order.
 */
final class OpencodeGoProviderList
{
    public const string DRIVER = 'opencode-go';

    public const string PREFIX = 'opencode-go-';

    /**
     * @return list<string>
     */
    public static function parseKeys(string $value): array
    {
        return array_values(array_unique(array_filter(
            array_map(trim(...), explode(',', $value)),
            static fn (string $key): bool => $key !== '',
        )));
    }

    /**
     * Read the platform key list, preferring OPENCODE_GO_API_KEYS and then the
     * single-key fallback.
     *
     * @return list<string>
     */
    public static function keysFromEnvironment(): array
    {
        $list = Env::get('OPENCODE_GO_API_KEYS');

        if (is_string($list)) {
            $keys = self::parseKeys($list);

            if ($keys !== []) {
                return $keys;
            }
        }

        $single = Env::get('OPENCODE_GO_API_KEY');

        return is_string($single) && trim($single) !== ''
            ? [trim($single)]
            : [];
    }

    /**
     * The provider entries merged into config/ai.php.
     *
     * User-Agent and session prefix are omitted unless explicitly supplied so
     * the gateway can read them from config/opencode-go.php at runtime.
     *
     * @param  list<string>|null  $keys
     * @return array<string, array{
     *     driver: string,
     *     key: string,
     *     url: string,
     *     models: array{text: array{default: string}},
     *     user_agent?: string,
     *     session_prefix?: string
     * }>
     */
    public static function providerConfigs(
        ?array $keys = null,
        ?string $model = null,
        ?string $baseUrl = null,
        ?string $userAgent = null,
        ?string $sessionPrefix = null,
    ): array {
        $keys ??= self::keysFromEnvironment();
        $model = $model ?? self::environmentString('OPENCODE_GO_MODEL') ?? OpencodeGoModels::DEFAULT_MODEL;
        $baseUrl = $baseUrl ?? self::environmentString('OPENCODE_GO_BASE_URL') ?? OpencodeGoModels::DEFAULT_BASE_URL;

        $providers = [];
        $position = 0;

        foreach ($keys as $key) {
            $key = trim($key);

            if ($key === '') {
                continue;
            }

            $position++;
            $name = self::PREFIX.$position;

            $provider = [
                'driver' => self::DRIVER,
                'key' => $key,
                'url' => $baseUrl,
                'models' => [
                    'text' => [
                        'default' => $model,
                    ],
                ],
            ];

            if ($userAgent !== null) {
                $provider['user_agent'] = $userAgent;
            }

            if ($sessionPrefix !== null) {
                $provider['session_prefix'] = $sessionPrefix;
            }

            $providers[$name] = $provider;
        }

        return $providers;
    }

    /**
     * The ordered provider => model map accepted by Agent::prompt().
     *
     * A null model lets each provider use its configured default model.
     *
     * @return array<string, string|null>
     */
    public static function providers(?string $model = null): array
    {
        $configured = config('ai.providers', []);

        if (! is_array($configured)) {
            return [];
        }

        $providers = [];

        foreach ($configured as $name => $config) {
            if (! is_string($name) || ! is_array($config) || ($config['driver'] ?? null) !== self::DRIVER) {
                continue;
            }

            $providers[$name] = $model;
        }

        return $providers;
    }

    public static function canonicalName(string $providerName): string
    {
        $config = config('ai.providers.'.$providerName);

        if (is_array($config) && is_string($config['driver'] ?? null) && $config['driver'] !== '') {
            return $config['driver'];
        }

        return str_starts_with($providerName, self::PREFIX)
            ? self::DRIVER
            : $providerName;
    }

    /**
     * Credentials for the first usable OpenCode Go provider, used to read the
     * live model catalog.
     *
     * @return array{name: string, key: string, url: string, user_agent: string}|null
     */
    public static function firstCredentials(): ?array
    {
        return self::allCredentials()[0] ?? null;
    }

    /**
     * All configured OpenCode Go provider credentials in failover order.
     *
     * @return list<array{name: string, key: string, url: string, user_agent: string}>
     */
    public static function allCredentials(): array
    {
        $configured = config('ai.providers', []);

        if (! is_array($configured)) {
            return [];
        }

        $credentials = [];

        foreach ($configured as $name => $config) {
            if (! is_string($name) || ! is_array($config) || ($config['driver'] ?? null) !== self::DRIVER) {
                continue;
            }

            $key = $config['key'] ?? null;

            if (! is_string($key) || trim($key) === '') {
                continue;
            }

            $url = $config['url'] ?? config('opencode-go.base_url', OpencodeGoModels::DEFAULT_BASE_URL);
            $userAgent = $config['user_agent'] ?? config('opencode-go.user_agent', OpencodeGoModels::DEFAULT_USER_AGENT);

            $credentials[] = [
                'name' => $name,
                'key' => trim($key),
                'url' => is_string($url) && trim($url) !== '' ? rtrim(trim($url), '/') : OpencodeGoModels::DEFAULT_BASE_URL,
                'user_agent' => is_string($userAgent) && trim($userAgent) !== '' ? trim($userAgent) : OpencodeGoModels::DEFAULT_USER_AGENT,
            ];
        }

        return $credentials;
    }

    private static function environmentString(string $key): ?string
    {
        $value = Env::get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
