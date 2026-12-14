<?php

declare(strict_types=1);

/*
 * Paints every shared scene through one route, as a child process of the test that runs it:
 * routed-scenes.php <route>.
 */

use Voyager\IOPools\EventLoop;
use Voyager\IOPools\LoopWaiter;
use Voyager\IOPools\ResourceRegistry;
use Surface\Painting\Testing\WatchedScript;
use Surface\Painting\Routing\PaintingRouter;
use Surface\Contracts\Painting\PaintingRoute;
use Voyager\IOPools\Waiter\StreamSelectWaiterBackend;
use Voyager\IOPools\PromiseEngines\GuzzlePromiseEngine;
use Jovian\Graphics\Mindbrix\Painting\MindbrixPaintingBridge;

$autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
require $autoload;
require __DIR__.'/scene-check.php';

$check = mindbrixSceneCheck();
$app = makeMindbrixApp();
$registry = new ResourceRegistry();
$loop = new EventLoop($registry, new LoopWaiter($registry, new StreamSelectWaiterBackend(), 5_000_000), new GuzzlePromiseEngine());
$router = new PaintingRouter($app, $loop, $autoload);

$failures = $check->routed($router, new MindbrixPaintingBridge($app), PaintingRoute::from($argv[1]), $loop);
$router->shutdown();

WatchedScript::report(['failures' => $failures]);
