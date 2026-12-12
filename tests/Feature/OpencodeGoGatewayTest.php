<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Siddiqar\AiOpencodeGo\OpencodeGoModels;
use Siddiqar\AiOpencodeGo\OpencodeInvalidKeyException;
use Siddiqar\AiOpencodeGo\OpencodeSessionContext;

beforeEach(function (): void {
    config([
        'ai.default' => 'opencode-go-1',
        'ai.providers' => [
            'opencode-go-1' => opencodeGoProviderConfig('key-1'),
            'opencode-go-2' => opencodeGoProviderConfig('key-2'),
        ],
    ]);

    app(OpencodeSessionContext::class)->flush();
});

it('sends the required opencode go headers, endpoint, and model', function (): void {
    app(OpencodeSessionContext::class)->set('thread-123');
    Http::fake(['*' => Http::response(opencodeGoSuccessResponse('Halo'), 200)]);

    $response = opencodeGoAgent()->prompt(
        'Halo',
        provider: ['opencode-go-1' => 'deepseek-v4.1-flash'],
    );

    expect($response->text)->toBe('Halo');

    Http::assertSent(function (Request $request): bool {
        $data = $request->data();

        return $request->url() === OpencodeGoModels::DEFAULT_BASE_URL.'/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer key-1')
            && $request->hasHeader('x-opencode-session', 'reken-thread-123')
            && $request->hasHeader('User-Agent', 'reken-assistant/1.0')
            && ($data['model'] ?? null) === 'deepseek-v4.1-flash';
    });
});

it('fails over to the next provider on a failed attempt', function (int $status, array $body): void {
    Http::fake(function (Request $request) use ($status, $body) {
        if ($request->hasHeader('Authorization', 'Bearer key-1')) {
            return Http::response($body, $status);
        }

        return Http::response(opencodeGoSuccessResponse('dari key 2'), 200);
    });

    app(OpencodeSessionContext::class)->set('thread-failover');

    $response = opencodeGoAgent()->prompt(
        'Halo',
        provider: ['opencode-go-1' => null, 'opencode-go-2' => null],
    );

    expect($response->text)->toBe('dari key 2');

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer key-2'));
})->with([
    'rate limited' => [429, ['error' => ['message' => 'rate limited']]],
    'overloaded 500' => [500, ['error' => ['message' => 'server error']]],
    'overloaded 503' => [503, ['error' => ['message' => 'service unavailable']]],
    'invalid key 400' => [400, ['error' => ['message' => 'invalid api key']]],
    'unauthorized 401' => [401, ['error' => ['message' => 'unauthorized']]],
    'forbidden 403' => [403, ['error' => ['message' => 'forbidden']]],
]);

it('resolves the session context dynamically instead of caching it in the provider', function (): void {
    Http::fake(['*' => Http::response(opencodeGoSuccessResponse('ok'), 200)]);

    $agent = opencodeGoAgent();

    app(OpencodeSessionContext::class)->set('thread-one');
    $agent->prompt('Satu', provider: ['opencode-go-1' => null]);

    app()->forgetScopedInstances();

    app(OpencodeSessionContext::class)->set('thread-two');
    $agent->prompt('Dua', provider: ['opencode-go-1' => null]);

    $sessions = Http::recorded()
        ->map(static fn (array $pair): array => $pair[0]->header('x-opencode-session'))
        ->all();

    expect($sessions)->toBe([
        ['reken-thread-one'],
        ['reken-thread-two'],
    ]);
});

it('fails over to the next provider after a connection timeout', function (): void {
    Http::fake(function (Request $request) {
        if ($request->hasHeader('Authorization', 'Bearer key-1')) {
            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        return Http::response(opencodeGoSuccessResponse('dari key 2'), 200);
    });

    app(OpencodeSessionContext::class)->set('thread-timeout');

    $response = opencodeGoAgent()->prompt(
        'Halo',
        provider: ['opencode-go-1' => null, 'opencode-go-2' => null],
    );

    expect($response->text)->toBe('dari key 2');

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer key-2'));
});

it('surfaces a failoverable exception when every provider fails', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => 'invalid api key']], 400)]);
    app(OpencodeSessionContext::class)->set('thread-exhausted');

    $agent = opencodeGoAgent();

    expect(fn () => $agent->prompt('Halo', provider: ['opencode-go-1' => null, 'opencode-go-2' => null]))
        ->toThrow(OpencodeInvalidKeyException::class);

    Http::assertSentCount(2);
});

it('keeps the session header stable until the context is flushed', function (): void {
    $context = app(OpencodeSessionContext::class);
    $context->set('thread-stable');

    expect($context->header('reken'))->toBe('reken-thread-stable')
        ->and($context->header('reken'))->toBe('reken-thread-stable')
        ->and($context->get())->toBe('thread-stable');

    $context->flush();

    expect($context->get())->toBeNull()
        ->and($context->header('reken'))->toStartWith('reken-');
});
