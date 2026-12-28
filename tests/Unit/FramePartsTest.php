<?php

use Surface\Contracts\Drawing\Commands\Rect;
use Jovian\Graphics\Mindbrix\Painting\FrameParts;

/** Each part as `x,y width x height`, in whole pixels. */
function partsOf(array $changed, int $apart = 1000): array
{
    return array_map(
        fn(Rect $part): string => sprintf('%d,%d %dx%d', $part->x, $part->y, $part->width, $part->height),
        FrameParts::of($changed, new Rect(0.0, 0.0, 400.0, 300.0), [], $apart),
    );
}

it('makes one part of the whole frame when nothing is named as changed', function () {
    expect(partsOf([]))->toBe(['0,0 400x300']);
});

it('keeps a single changed rectangle as it is', function () {
    expect(partsOf([new Rect(10.0, 20.0, 30.0, 40.0)]))->toBe(['10,20 30x40']);
});

it('draws rectangles that lie together as one part', function () {
    $rows = [new Rect(0.0, 40.0, 400.0, 20.0), new Rect(0.0, 60.0, 400.0, 20.0), new Rect(0.0, 80.0, 400.0, 20.0)];

    expect(partsOf($rows))->toBe(['0,40 400x60'])
        ->and(partsOf(array_reverse($rows)))->toBe(['0,40 400x60']);
});

it('draws rectangles that lie apart each alone', function () {
    expect(partsOf([new Rect(0.0, 20.0, 400.0, 20.0), new Rect(0.0, 240.0, 400.0, 20.0)]))
        ->toBe(['0,20 400x20', '0,240 400x20']);
});

it('joins two parts when that draws no more pixels beyond their own than a picture is worth', function () {
    // The box around both holds 400 x 23 pixels: 1,200 more than their own, twice 400 x 10.
    $near = [new Rect(0.0, 20.0, 400.0, 10.0), new Rect(0.0, 33.0, 400.0, 10.0)];

    expect(partsOf($near, apart: 1200))->toBe(['0,20 400x23'])
        ->and(partsOf($near, apart: 1199))->toBe(['0,20 400x10', '0,33 400x10']);
});

it('looks again at the parts it passed once one has grown', function () {
    // The first reaches the third only through the second, which comes after it.
    $chain = [new Rect(0.0, 0.0, 400.0, 20.0), new Rect(0.0, 40.0, 400.0, 20.0), new Rect(0.0, 20.0, 400.0, 20.0)];

    expect(partsOf($chain, apart: 0))->toBe(['0,0 400x60']);
});

it('counts a rectangle inside another as part of it', function () {
    expect(partsOf([new Rect(0.0, 0.0, 200.0, 200.0), new Rect(50.0, 50.0, 20.0, 20.0)], apart: 0))->toBe(['0,0 200x200']);
});

it('covers every changed pixel, however the rectangles lie', function () {
    mt_srand(11);

    foreach (range(1, 40) as $round) {
        $changed = array_map(function (): Rect {
            [$x, $y] = [mt_rand(0, 380), mt_rand(0, 280)];

            return new Rect((float) $x, (float) $y, (float) mt_rand(1, 400 - $x), (float) mt_rand(1, 300 - $y));
        }, range(1, mt_rand(1, 20)));
        $parts = FrameParts::of($changed, new Rect(0.0, 0.0, 400.0, 300.0), [], mt_rand(0, 5000));

        foreach ($changed as $rect) {
            $holder = array_filter($parts, fn(Rect $part): bool => $part->x <= $rect->x && $part->y <= $rect->y
                && $part->x + $part->width >= $rect->x + $rect->width && $part->y + $part->height >= $rect->y + $rect->height);

            expect($holder)->not->toBeEmpty();
        }
    }
});

it('takes the box around all of them for more rectangles than it sorts', function () {
    $many = array_map(fn(int $n): Rect => new Rect($n * 5.0, $n * 3.0, 4.0, 2.0), range(0, 9));

    expect(FrameParts::of($many, new Rect(0.0, 0.0, 400.0, 300.0), [], 0, 9))->toEqual([new Rect(0.0, 0.0, 49.0, 29.0)])
        ->and(FrameParts::of($many, new Rect(0.0, 0.0, 400.0, 300.0), [], 0, 10))->toHaveCount(10);
});

/** The parts for some changed rectangles, with what no part may cut. */
function partsAround(array $changed, array $uncut, int $apart = 0): array
{
    return array_map(
        fn(Rect $part): string => sprintf('%d,%d %dx%d', $part->x, $part->y, $part->width, $part->height),
        FrameParts::of($changed, new Rect(0.0, 0.0, 400.0, 300.0), $uncut, $apart),
    );
}

it('grows a part around what it would have cut, to whole pixels', function () {
    expect(partsAround([new Rect(0.0, 100.0, 400.0, 20.0)], [new Rect(150.2, 90.5, 30.0, 45.25)]))->toBe(['0,90 400x46']);
});

it('leaves a part as it is for what lies wholly inside it, and for what it does not touch', function () {
    $part = [new Rect(0.0, 100.0, 400.0, 20.0)];

    expect(partsAround($part, [new Rect(10.0, 101.0, 300.0, 18.0)]))->toBe(['0,100 400x20'])
        ->and(partsAround($part, [new Rect(10.0, 130.0, 300.0, 18.0)]))->toBe(['0,100 400x20'])
        // One that only touches the edge from outside is not cut either.
        ->and(partsAround($part, [new Rect(10.0, 120.0, 300.0, 18.0)]))->toBe(['0,100 400x20']);
});

it('grows on to what a part reaches once it has grown', function () {
    $chain = [new Rect(100.0, 110.0, 10.0, 40.0), new Rect(105.0, 140.0, 10.0, 60.0), new Rect(110.0, 190.0, 10.0, 30.0), new Rect(300.0, 250.0, 10.0, 10.0)];

    expect(partsAround([new Rect(0.0, 100.0, 400.0, 20.0)], $chain))->toBe(['0,100 400x120']);
});

it('draws two parts as one when growing brought them together', function () {
    $rows = [new Rect(0.0, 20.0, 400.0, 20.0), new Rect(0.0, 240.0, 400.0, 20.0)];

    expect(partsAround($rows, []))->toBe(['0,20 400x20', '0,240 400x20'])
        ->and(partsAround($rows, [new Rect(50.0, 30.0, 20.0, 220.0)]))->toBe(['0,20 400x240']);
});

it('grows a part no further than the frame', function () {
    expect(partsAround([new Rect(0.0, 0.0, 400.0, 20.0)], [new Rect(-50.0, -30.0, 600.0, 45.0)]))->toBe(['0,0 400x20'])
        ->and(partsAround([new Rect(100.0, 280.0, 50.0, 20.0)], [new Rect(120.0, 290.0, 500.0, 500.0)]))->toBe(['100,280 300x20']);
});

it('grows the one box around more rectangles than it sorts as well', function () {
    $many = array_map(fn(int $n): Rect => new Rect($n * 5.0, $n * 3.0, 4.0, 2.0), range(0, 9));

    expect(FrameParts::of($many, new Rect(0.0, 0.0, 400.0, 300.0), [new Rect(40.0, 20.0, 100.0, 100.0)], 0, 9))
        ->toEqual([new Rect(0.0, 0.0, 140.0, 120.0)]);
});
