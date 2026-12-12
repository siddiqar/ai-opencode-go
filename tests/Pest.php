<?php

declare(strict_types=1);

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Siddiqar\AiOpencodeGo\OpencodeGoModels;
use Siddiqar\AiOpencodeGo\OpencodeGoProviderList;
use Siddiqar\AiOpencodeGo\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * @return array<string, mixed>
 */
function opencodeGoSuccessResponse(string $text = 'Halo dari OpenCode Go'): array
{
    return [
        'id' => 'chatcmpl-test',
        'object' => 'chat.completion',
        'model' => OpencodeGoModels::DEFAULT_MODEL,
        'choices' => [
            [
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => $text,
                ],
                'finish_reason' => 'stop',
            ],
        ],
        'usage' => [
            'prompt_tokens' => 10,
            'completion_tokens' => 4,
        ],
    ];
}

/**
 * @param  array<string, array{status?: string, reason?: string, ttft?: int, tps?: int}>  $models
 * @return array<string, mixed>
 */
function opencodeGoStatusResponse(array $models = []): array
{
    $breakdown = [];

    foreach ($models as $id => $data) {
        $breakdown[] = [
            'id' => $id,
            'status' => $data['status'] ?? 'operational',
            'reason' => $data['reason'] ?? 'none',
            'speed' => [
                'ttft' => $data['ttft'] ?? 1000,
                'tps' => $data['tps'] ?? 100,
            ],
        ];
    }

    return [
        'updatedAt' => 1796553333660,
        'status' => 'operational',
        'components' => [
            [
                'service' => 'go',
                'status' => 'operational',
                'breakdown' => $breakdown,
                'speed' => [],
            ],
        ],
        'incidents' => [],
    ];
}

function opencodeGoAgent(): Agent
{
    return new class implements Agent
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Balas singkat dalam Bahasa Indonesia.';
        }
    };
}

/**
 * @return array<string, mixed>
 */
function opencodeGoProviderConfig(string $key, string $model = OpencodeGoModels::DEFAULT_MODEL): array
{
    return [
        'driver' => OpencodeGoProviderList::DRIVER,
        'key' => $key,
        'url' => OpencodeGoModels::DEFAULT_BASE_URL,
        'user_agent' => 'reken-assistant/1.0',
        'session_prefix' => 'reken',
        'models' => [
            'text' => [
                'default' => $model,
            ],
        ],
    ];
}
