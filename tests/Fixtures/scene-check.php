<?php

/*
 * The app and the scene check this package's tests share, the routed-scenes child included.
 */

use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Painting\Testing\SceneCheck;
use Surface\Painting\Testing\SamplePoint;
use Surface\Contracts\Drawing\Commands\BlendMode;

function makeMindbrixApp(?object $log = null): RenderedInstance
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository([]));

    if (!is_null($log)) {
        $app->registerInstance('log', $log);
    }

    return $app;
}

/**
 * Every shared scene, with what this library cannot draw declared.
 */
function mindbrixSceneCheck(): SceneCheck
{
    return (new SceneCheck(
        fn(int $bytes) => posi_mem_alloc($bytes),
        fn(int $address, string $bytes) => posi_mem_write($address, $bytes),
        fn(int $address, int $bytes, int $offset) => posi_mem_read($address, $bytes, $offset),
        fn(int $address) => posi_mem_free($address),
    ))
        // Rasterizer has no ADD: it draws as NORMAL.
        ->fallback('blend_modes', 'does not support blend mode [ADD]', fn(SamplePoint $point) => $point->blend_mode === BlendMode::ADD)
        // Its SOFT_LIGHT is Core Graphics' formula.
        ->libraryResult('blend_modes', fn(SamplePoint $point) => $point->blend_mode === BlendMode::SOFT_LIGHT ? 0xFFC48B3B : null)
        // Its radial gradient has no focal point: it is drawn centred.
        ->fallback('radial_gradient_focal', 'focal point');
}
