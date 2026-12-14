<?php

use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Painting\PaintingStatus;
use Surface\Painting\Testing\WatchedScript;
use Jovian\Graphics\Mindbrix\Painting\MindbrixPaintingBridge;

require_once dirname(__DIR__).'/Fixtures/scene-check.php';

it('paints every shared scene', function () {
    $check = mindbrixSceneCheck();
    $bridge = new MindbrixPaintingBridge(makeMindbrixApp($check->log()));
    expect($bridge->bringOnline())->toBeTrue();

    try {
        expect($check->painters($bridge))->toBe([]);
    } finally {
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('paints every shared scene through the process route', function () {
    $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/routed-scenes.php', ['process'], 120.0);

    expect($run['timed_out'])->toBeFalse('The process route hung.')
        ->and($run['result'])->toBe(['failures' => []], $run['output']);
});

it('allocates its own memory, reports status and geometry, and handles refusals cleanly', function () {
    $app = makeMindbrixApp();
    $bridge = new MindbrixPaintingBridge($app);

    $painter = $bridge->painter('own-memory');
    expect($painter->status())->toBe(PaintingStatus::UNPREPARED)
        ->and($painter->prepare(new SurfaceGeometry(64, 64)))->toBeFalse();

    expect($bridge->bringOnline())->toBeTrue()
        ->and($painter->prepare(new SurfaceGeometry(64, 48)))->toBeTrue()
        ->and($painter->status())->toBe(PaintingStatus::READY)
        ->and($painter->memory())->not->toBeNull()
        ->and($painter->memory()->address)->not->toBe(0)
        ->and($painter->memory()->pitch)->toBeGreaterThanOrEqual(64 * 4);

    expect($bridge->takeOffline())->toBeFalse()
        ->and($bridge->online())->toBeTrue();

    $painter->release();
    expect($painter->status())->toBe(PaintingStatus::UNPREPARED)
        ->and($bridge->takeOffline())->toBeTrue()
        ->and($bridge->online())->toBeFalse();
});
