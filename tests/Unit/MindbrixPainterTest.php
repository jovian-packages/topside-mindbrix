<?php

use Surface\Drawing\PathBuilder;
use Surface\Drawing\CommandBuffer;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Matrix;
use Surface\Contracts\Drawing\Commands\Stroke;
use Surface\Contracts\Painting\PaintingStatus;
use Surface\Painting\Testing\WatchedScript;
use Jovian\Graphics\Mindbrix\Painting\FrameParts;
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

it('leaves no layers behind when it draws with no run loop', function () {
    $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/layers-left.php', deadline: 60.0);

    expect($run['result'])->not->toBeNull($run['output'])
        ->and($run['result']['few'])->toBeGreaterThan(0)
        ->and($run['result']['many'])->toBe($run['result']['few']);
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

/**
 * A painter prepared on memory this test owns, so that its pixels can be read.
 *
 * @return object{painter: object, address: int, pitch: int}
 */
function mindbrixFrame(MindbrixPaintingBridge $bridge, string $name, int $width, int $height, float $scale = 1.0): object
{
    $pitch = $width * 4;
    $address = posi_mem_alloc($pitch * $height);
    $painter = $bridge->painter($name);

    expect($painter->prepare(new SurfaceGeometry($width, $height, $scale), PixelFormat::ARGB8888, new PixelMemory($address, $pitch)))->toBeTrue();

    return (object) ['painter' => $painter, 'address' => $address, 'pitch' => $pitch];
}

function mindbrixLetGo(object ...$frames): void
{
    foreach ($frames as $frame) {
        $frame->painter->release();
        posi_mem_free($frame->address);
    }
}

/** The pixel at a place of a frame, as 0xAARRGGBB. */
function mindbrixPixel(object $frame, int $x, int $y): int
{
    return unpack('V', posi_mem_read($frame->address, 4, $y * $frame->pitch + $x * 4))[1];
}

/** Some pixels of each row of a frame from one row to before another, as bytes. */
function mindbrixRows(object $frame, int $from, int $to, int $x = 0, ?int $pixels = null): string
{
    $bytes = '';

    for ($y = $from; $y < $to; $y++) {
        $bytes .= posi_mem_read($frame->address, ($pixels ?? intdiv($frame->pitch, 4) - $x) * 4, $y * $frame->pitch + $x * 4);
    }

    return $bytes;
}

it('repaints changed rectangles that lie far apart, each as a part of its own, and nothing between them', function () {
    $bridge = new MindbrixPaintingBridge(makeMindbrixApp());
    expect($bridge->bringOnline())->toBeTrue();
    $frame = mindbrixFrame($bridge, 'parts', 512, 512);

    try {
        $red = new CommandBuffer();
        $red->paint(0xFFFF0000);
        $blue = new CommandBuffer();
        $blue->paint(0xFF0000FF);

        // Two strips with 472 rows between them: together they are two parts, not the box around both.
        $strips = [new Rect(0.0, 0.0, 512.0, 8.0), new Rect(100.0, 480.0, 300.0, 8.0)];
        expect(FrameParts::of($strips, new Rect(0.0, 0.0, 512.0, 512.0)))->toHaveCount(2)
            ->and($frame->painter->render($red->finish()))->toBeTrue()
            ->and($frame->painter->render($blue->finish(), ...$strips))->toBeTrue();

        expect(mindbrixPixel($frame, 0, 0))->toBe(0xFF0000FF)
            ->and(mindbrixPixel($frame, 511, 7))->toBe(0xFF0000FF)
            ->and(mindbrixPixel($frame, 256, 8))->toBe(0xFFFF0000)
            ->and(mindbrixPixel($frame, 256, 250))->toBe(0xFFFF0000)
            ->and(mindbrixPixel($frame, 256, 479))->toBe(0xFFFF0000)
            ->and(mindbrixPixel($frame, 100, 480))->toBe(0xFF0000FF)
            ->and(mindbrixPixel($frame, 399, 487))->toBe(0xFF0000FF)
            ->and(mindbrixPixel($frame, 99, 484))->toBe(0xFFFF0000)
            ->and(mindbrixPixel($frame, 400, 484))->toBe(0xFFFF0000)
            ->and(mindbrixPixel($frame, 256, 488))->toBe(0xFFFF0000);
    } finally {
        mindbrixLetGo($frame);
        expect($bridge->takeOffline())->toBeTrue();
    }
});

/** The most that a channel of any pixel differs between two runs of bytes of the same length. */
function mindbrixApart(string $one, string $other): int
{
    $most = 0;

    if ($one !== $other) {
        foreach (unpack('C*', $one ^ $other) as $at => $changed) {
            if ($changed !== 0) {
                $most = max($most, abs(ord($one[$at - 1]) - ord($other[$at - 1])));
            }
        }
    }

    return $most;
}

it('paints rectangles, and what lies wholly inside a part, in the part as it paints them in the whole frame', function () {
    $bridge = new MindbrixPaintingBridge(makeMindbrixApp());
    expect($bridge->bringOnline())->toBeTrue();
    [$whole, $parts] = [mindbrixFrame($bridge, 'whole', 512, 512, 2.0), mindbrixFrame($bridge, 'in-parts', 512, 512, 2.0)];

    try {
        // At two pixels a point: rectangles across both parts, off the pixels and one behind a clip, and a
        // triangle inside the first part.
        $scene = new CommandBuffer();
        $scene->paint(0xFFFFFFFF);
        $scene->fillRect(20.5, 3.25, 100.0, 240.0, 0x802060C0);
        $scene->fillRect(100.0, 10.0, 130.3, 200.7, 0x80C03020);
        $scene->save();
        $scene->clipRect(60.0, 30.0, 120.0, 200.0);
        $scene->fillRect(0.0, 100.0, 256.0, 30.0, 0x80208020);
        $scene->restore();
        $scene->fill((new PathBuilder())->moveTo(40.0, 21.0)->lineTo(200.0, 24.0)->lineTo(90.0, 29.5)->close()->path(), 0xFF2060C0);
        $scene->finish();

        $grey = new CommandBuffer();
        $grey->paint(0xFF808080);

        // In points: rows 20 to 30 and 110 to 125 of 256. In pixels: 40 to 60 and 220 to 250 of 512.
        $changed = [new Rect(0.0, 20.0, 256.0, 10.0), new Rect(30.0, 110.0, 200.0, 15.0)];
        expect($whole->painter->render($scene))->toBeTrue()
            ->and($parts->painter->render($grey->finish()))->toBeTrue()
            ->and($parts->painter->render($scene, ...$changed))->toBeTrue();

        // Something is drawn there, and it is the same in both, byte for byte.
        expect(mindbrixRows($whole, 40, 60))->not->toBe(str_repeat("\xFF", 20 * $whole->pitch))
            ->and(mindbrixRows($parts, 40, 60))->toBe(mindbrixRows($whole, 40, 60))
            ->and(mindbrixRows($parts, 220, 250, 60, 400))->toBe(mindbrixRows($whole, 220, 250, 60, 400));

        // Outside the rectangles the frame before is still there.
        expect(mindbrixPixel($parts, 256, 39))->toBe(0xFF808080)
            ->and(mindbrixPixel($parts, 256, 60))->toBe(0xFF808080)
            ->and(mindbrixPixel($parts, 59, 235))->toBe(0xFF808080)
            ->and(mindbrixPixel($parts, 460, 235))->toBe(0xFF808080)
            ->and(mindbrixPixel($parts, 256, 400))->toBe(0xFF808080);
    } finally {
        mindbrixLetGo($whole, $parts);
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('cuts no slanted shape at the edge of a part, so that its edges are smoothed as in the whole frame', function () {
    $bridge = new MindbrixPaintingBridge(makeMindbrixApp());
    expect($bridge->bringOnline())->toBeTrue();
    [$whole, $parts] = [mindbrixFrame($bridge, 'whole', 512, 512, 2.0), mindbrixFrame($bridge, 'in-parts', 512, 512, 2.0)];

    try {
        // A triangle and two strokes that reach far beyond both changed rectangles, a curve among them, and a
        // rectangle turned by a tenth of a turn. Drawn in a picture that cut them, their edges came out up to
        // 19 levels off.
        $scene = new CommandBuffer();
        $scene->paint(0xFFFFFFFF);
        $scene->fill((new PathBuilder())->moveTo(10.0, 2.0)->lineTo(250.0, 120.0)->lineTo(40.0, 250.0)->close()->path(), 0xFF2060C0);
        $scene->stroke((new PathBuilder())->moveTo(0.0, 250.0)->lineTo(256.0, 3.0)->path(), new Stroke(5.0), 0xC0C03020);
        $scene->stroke((new PathBuilder())->moveTo(0.0, 256.0)->cubicTo(80.0, -40.0, 170.0, 300.0, 256.0, 0.0)->path(), new Stroke(3.0), 0xC0208020);
        $scene->save();
        $scene->transform(new Matrix(cos(0.628), sin(0.628), -sin(0.628), cos(0.628), 128.0, 20.0));
        $scene->fillRect(0.0, 0.0, 120.0, 60.0, 0x80A020A0);
        $scene->restore();
        $scene->finish();

        $grey = new CommandBuffer();
        $grey->paint(0xFF808080);

        $changed = [new Rect(0.0, 20.0, 256.0, 10.0), new Rect(30.0, 110.0, 200.0, 15.0)];
        expect($whole->painter->render($scene))->toBeTrue()
            ->and($parts->painter->render($grey->finish()))->toBeTrue()
            ->and($parts->painter->render($scene, ...$changed))->toBeTrue();

        // Within the one level a channel that counts as the same colour: a picture of another size rounds
        // a smoothed edge the other way here and there.
        expect(mindbrixApart(mindbrixRows($parts, 40, 60), mindbrixRows($whole, 40, 60)))->toBeLessThanOrEqual(1)
            ->and(mindbrixApart(mindbrixRows($parts, 220, 250, 60, 400), mindbrixRows($whole, 220, 250, 60, 400)))->toBeLessThanOrEqual(1)
            ->and(mindbrixPixel($parts, 256, 39))->toBe(0xFF808080)
            ->and(mindbrixPixel($parts, 256, 400))->toBe(0xFF808080);
    } finally {
        mindbrixLetGo($whole, $parts);
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('paints frames of different sizes in turn', function () {
    $bridge = new MindbrixPaintingBridge(makeMindbrixApp());
    expect($bridge->bringOnline())->toBeTrue();
    [$small, $large] = [mindbrixFrame($bridge, 'small', 64, 48), mindbrixFrame($bridge, 'large', 300, 200)];

    try {
        $color = function (int $argb): CommandBuffer {
            $buffer = new CommandBuffer();
            $buffer->paint($argb);

            return $buffer->finish();
        };

        expect($small->painter->render($color(0xFFFF0000)))->toBeTrue()
            ->and($large->painter->render($color(0xFF00FF00)))->toBeTrue()
            ->and($small->painter->render($color(0xFF0000FF), new Rect(0.0, 40.0, 64.0, 8.0)))->toBeTrue()
            ->and($large->painter->render($color(0xFFFFFF00), new Rect(290.0, 0.0, 10.0, 200.0)))->toBeTrue();

        expect(mindbrixPixel($small, 0, 0))->toBe(0xFFFF0000)
            ->and(mindbrixPixel($small, 63, 39))->toBe(0xFFFF0000)
            ->and(mindbrixPixel($small, 63, 47))->toBe(0xFF0000FF)
            ->and(mindbrixPixel($large, 0, 199))->toBe(0xFF00FF00)
            ->and(mindbrixPixel($large, 289, 100))->toBe(0xFF00FF00)
            ->and(mindbrixPixel($large, 299, 199))->toBe(0xFFFFFF00);
    } finally {
        mindbrixLetGo($small, $large);
        expect($bridge->takeOffline())->toBeTrue();
    }
});
