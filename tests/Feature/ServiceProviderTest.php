<?php

declare(strict_types=1);

use Siddiqar\AiOpencodeGo\AiOpencodeGoServiceProvider;

it('boots the package service provider', function (): void {
    expect(app()->getProvider(AiOpencodeGoServiceProvider::class))->not->toBeNull();
});
