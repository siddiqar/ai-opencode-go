<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Siddiqar\AiOpencodeGo\OpencodeGoModels;

/**
 * @return array<string, mixed>
 */
function opencodeGoLiveModel(): array
{
    return [
        'id' => 'live-model',
        'object' => 'model',
        'name' => 'Live Model',
        'type' => 'chat',
        'status' => 'beta',
        'cost' => [
            'text' => [
                'input' => [
                    'price' => 0.2,
                    'cache' => [
                        'read' => 0.02,
                        'write' => ['30m' => 0.25, '12h' => 0.5],
                    ],
                ],
                'output' => [
                    'price' => 1.2,
                ],
            ],
        ],
        'limit' => [
            'context' => 1_000_000,
            'output' => 384_000,
        ],
        'recommended_api' => 'chat-completions',
        'last_updated' => '2026-10-17',
        'modalities' => ['input' => ['text'], 'output' => ['text']],
        'capabilities' => ['tools' => ['supported' => true]],
    ];
}

/**
 * @return array<string, mixed>
 */
function opencodeGoModelsResponse(): array
{
    return ['object' => 'list', 'data' => [opencodeGoLiveModel()]];
}

it('reads the live model catalog, pricing, and status from the API', function (): void {
    config(['ai.providers' => [
        'opencode-go-1' => opencodeGoProviderConfig('key-1'),
    ]]);

    Http::fake([
        '*/models' => Http::response(opencodeGoModelsResponse(), 200),
        '*/status/api/status' => Http::response(opencodeGoStatusResponse([
            'live-model' => ['status' => 'operational', 'ttft' => 1234, 'tps' => 300],
        ]), 200),
    ]);

    $catalog = OpencodeGoModels::refresh();

    expect($catalog['source'])->toBe('api')
        ->and($catalog['service_status'])->toBe('operational')
        ->and($catalog['status_source'])->toBe('api')
        ->and($catalog['status_checked_at'])->toBeInt()
        ->and($catalog['models']['live-model']['label'])->toBe('Live Model')
        ->and($catalog['models']['live-model']['status'])->toBe('beta')
        ->and($catalog['models']['live-model']['health'])->toBe('operational')
        ->and($catalog['models']['live-model']['speed'])->toBe(['ttft' => 1234, 'tps' => 300])
        ->and($catalog['models']['live-model']['available'])->toBeTrue()
        ->and($catalog['models']['live-model']['context_limit'])->toBe(1_000_000)
        ->and($catalog['models']['live-model']['pricing'])->toBe([
            'input' => 0.2,
            'output' => 1.2,
            'cache_read' => 0.02,
            'cache_write' => 0.25,
        ])
        ->and(OpencodeGoModels::pricingFor('live-model'))->toBe([
            'input' => 0.2,
            'output' => 1.2,
            'cache_read' => 0.02,
            'cache_write' => 0.25,
        ])
        ->and(OpencodeGoModels::statusFor('live-model'))->toBe('beta')
        ->and(OpencodeGoModels::healthFor('live-model'))->toBe('operational')
        ->and(OpencodeGoModels::speedFor('live-model'))->toBe(['ttft' => 1234, 'tps' => 300])
        ->and(OpencodeGoModels::isAvailable('live-model'))->toBeTrue();
});

it('marks outage models unavailable while keeping degraded models usable', function (): void {
    config(['ai.providers' => [
        'opencode-go-1' => opencodeGoProviderConfig('key-1'),
    ]]);

    Http::fake([
        '*/models' => Http::response(['object' => 'list', 'data' => [
            opencodeGoLiveModel(),
            ['id' => 'degraded-model', 'name' => 'Degraded Model', 'type' => 'chat'],
            ['id' => 'outage-model', 'name' => 'Outage Model', 'type' => 'chat'],
        ]], 200),
        '*/status/api/status' => Http::response(opencodeGoStatusResponse([
            'degraded-model' => ['status' => 'degraded', 'reason' => 'latency'],
            'outage-model' => ['status' => 'outage', 'reason' => 'errors'],
        ]), 200),
    ]);

    OpencodeGoModels::refresh();

    expect(OpencodeGoModels::healthFor('degraded-model'))->toBe('degraded')
        ->and(OpencodeGoModels::isAvailable('degraded-model'))->toBeTrue()
        ->and(OpencodeGoModels::healthFor('outage-model'))->toBe('outage')
        ->and(OpencodeGoModels::isAvailable('outage-model'))->toBeFalse();
});

it('marks models missing from the live catalog as unavailable', function (): void {
    config(['ai.providers' => [
        'opencode-go-1' => opencodeGoProviderConfig('key-1'),
    ]]);

    Http::fake([
        '*/models' => Http::response(opencodeGoModelsResponse(), 200),
        '*/status/api/status' => Http::response(opencodeGoStatusResponse(), 200),
    ]);

    OpencodeGoModels::refresh();

    expect(OpencodeGoModels::statusFor('dropped-model'))->toBe('unavailable')
        ->and(OpencodeGoModels::healthFor('dropped-model'))->toBe('unavailable')
        ->and(OpencodeGoModels::isAvailable('dropped-model'))->toBeFalse();
});

it('serves the catalog and status from cache after the first fetch', function (): void {
    config(['ai.providers' => [
        'opencode-go-1' => opencodeGoProviderConfig('key-1'),
    ]]);

    Http::fake([
        '*/models' => Http::response(opencodeGoModelsResponse(), 200),
        '*/status/api/status' => Http::response(opencodeGoStatusResponse(), 200),
    ]);

    OpencodeGoModels::refresh();
    OpencodeGoModels::all();

    Http::assertSentCount(2);
});

it('uses the last known catalog when a later refresh fails', function (): void {
    config(['ai.providers' => [
        'opencode-go-1' => opencodeGoProviderConfig('key-1'),
    ]]);

    Http::fake([
        '*/models' => Http::sequence()
            ->push(opencodeGoModelsResponse(), 200)
            ->push(['error' => ['message' => 'unavailable']], 503),
        '*/status/api/status' => Http::response(opencodeGoStatusResponse([
            'live-model' => ['status' => 'operational'],
        ]), 200),
    ]);

    OpencodeGoModels::refresh();

    $catalog = OpencodeGoModels::refresh();

    expect($catalog['source'])->toBe('cache')
        ->and(OpencodeGoModels::statusFor('live-model'))->toBe('beta')
        ->and(OpencodeGoModels::healthFor('live-model'))->toBe('operational')
        ->and(OpencodeGoModels::isAvailable('live-model'))->toBeTrue();
});

it('falls back to unknown status when the models API is unreachable', function (): void {
    config(['ai.providers' => [
        'opencode-go-1' => opencodeGoProviderConfig('key-1'),
    ]]);

    Http::fake([
        '*/models' => Http::response(['error' => ['message' => 'unavailable']], 503),
        '*/status/api/status' => Http::response(opencodeGoStatusResponse(), 200),
    ]);

    $catalog = OpencodeGoModels::refresh();

    expect($catalog['source'])->toBe('fallback')
        ->and(OpencodeGoModels::statusFor(OpencodeGoModels::DEFAULT_MODEL))->toBe('unknown')
        ->and(OpencodeGoModels::healthFor(OpencodeGoModels::DEFAULT_MODEL))->toBe('unknown')
        ->and(OpencodeGoModels::isAvailable(OpencodeGoModels::DEFAULT_MODEL))->toBeFalse()
        ->and(OpencodeGoModels::pricingFor(OpencodeGoModels::DEFAULT_MODEL))->toBe([
            'input' => 0.15,
            'output' => 0.60,
            'cache_read' => 0.003,
            'cache_write' => 0.0,
        ]);
});

it('does not claim availability when no platform key is configured', function (): void {
    config(['ai.providers' => []]);

    $catalog = OpencodeGoModels::refresh();

    expect($catalog['source'])->toBe('fallback')
        ->and(OpencodeGoModels::statusFor(OpencodeGoModels::DEFAULT_MODEL))->toBe('unknown')
        ->and(OpencodeGoModels::healthFor(OpencodeGoModels::DEFAULT_MODEL))->toBe('unknown');

    Http::assertNothingSent();
});

it('reads pricing without polling status and falls over to the next key when fetching models', function (): void {
    config(['ai.providers' => [
        'opencode-go-1' => opencodeGoProviderConfig('bad-key'),
        'opencode-go-2' => opencodeGoProviderConfig('good-key'),
    ]]);

    Http::fake([
        '*/models' => Http::sequence()
            ->push(['error' => ['message' => 'invalid api key']], 400)
            ->push(opencodeGoModelsResponse(), 200),
        '*/status/api/status' => Http::response([], 500),
    ]);

    $pricing = OpencodeGoModels::pricingFor('live-model');

    expect($pricing)->toBe([
        'input' => 0.2,
        'output' => 1.2,
        'cache_read' => 0.02,
        'cache_write' => 0.25,
    ]);

    Http::assertSentCount(2);
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/status/api/status'));
});
