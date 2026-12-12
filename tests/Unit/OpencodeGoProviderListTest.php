<?php

declare(strict_types=1);

use Siddiqar\AiOpencodeGo\OpencodeGoProviderList;

it('parses a comma separated key list and ignores blanks', function (): void {
    expect(OpencodeGoProviderList::parseKeys(' key-1, key-2 ,, key-1 '))
        ->toBe(['key-1', 'key-2']);
});

it('builds numbered provider configs with the opencode go driver and defaults', function (): void {
    $configs = OpencodeGoProviderList::providerConfigs(
        keys: ['key-1', 'key-2'],
        model: 'deepseek-v4.1-flash',
        baseUrl: 'https://opencode.example/v1',
        userAgent: 'reken-test/1.0',
        sessionPrefix: 'test',
    );

    expect(array_keys($configs))->toBe(['opencode-go-1', 'opencode-go-2'])
        ->and($configs['opencode-go-1']['driver'])->toBe('opencode-go')
        ->and($configs['opencode-go-1']['key'])->toBe('key-1')
        ->and($configs['opencode-go-1']['url'])->toBe('https://opencode.example/v1')
        ->and($configs['opencode-go-1']['user_agent'])->toBe('reken-test/1.0')
        ->and($configs['opencode-go-1']['session_prefix'])->toBe('test')
        ->and($configs['opencode-go-1']['models']['text']['default'])->toBe('deepseek-v4.1-flash')
        ->and($configs['opencode-go-2']['key'])->toBe('key-2');
});

it('returns configured opencode go providers in config order without other drivers', function (): void {
    config(['ai.providers' => [
        'opencode-go-1' => ['driver' => 'opencode-go'],
        'openai' => ['driver' => 'openai'],
        'opencode-go-2' => ['driver' => 'opencode-go'],
    ]]);

    expect(OpencodeGoProviderList::providers('deepseek-v4.1-flash'))->toBe([
        'opencode-go-1' => 'deepseek-v4.1-flash',
        'opencode-go-2' => 'deepseek-v4.1-flash',
    ]);
});

it('falls back from the comma separated list to the single key', function (): void {
    $variables = [
        'OPENCODE_GO_API_KEYS',
        'OPENCODE_GO_API_KEY',
    ];

    $original = [];

    foreach ($variables as $variable) {
        $original[$variable] = getenv($variable);
        putenv($variable);
        unset($_ENV[$variable], $_SERVER[$variable]);
    }

    try {
        putenv('OPENCODE_GO_API_KEYS=key-a,key-b');
        expect(OpencodeGoProviderList::keysFromEnvironment())->toBe(['key-a', 'key-b']);

        putenv('OPENCODE_GO_API_KEYS');
        putenv('OPENCODE_GO_API_KEY=single-key');
        expect(OpencodeGoProviderList::keysFromEnvironment())->toBe(['single-key']);
    } finally {
        foreach ($variables as $variable) {
            if ($original[$variable] === false) {
                putenv($variable);
            } else {
                putenv($variable.'='.$original[$variable]);
            }
        }
    }
});
