<?php

/*
 * Draws pictures one after another as a painting process does, with no run loop, and answers with how
 * many of the rasterizer's layers and Core Animation's are alive after a few and after many.
 */

use Surface\Painting\Testing\WatchedScript;
use Jovian\Graphics\Mindbrix\Painting\MindbrixPaintingAPI;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$api = new MindbrixPaintingAPI();

$draw = function (int $times) use ($api): void {
    for ($i = 0; $i < $times; $i++) {
        $api->renderTarget(64, 48, $api->newTarget(48));
    }
};

$layers = function (): int {
    preg_match_all('/^\s*(\d+)\s+.*\bCALayer\b/m', (string) shell_exec('/usr/bin/heap '.getmypid().' 2>/dev/null'), $found);

    return array_sum(array_map(intval(...), $found[1]));
};

$draw(5);
$few = $layers();
$draw(60);

WatchedScript::report(['few' => $few, 'many' => $layers()]);
