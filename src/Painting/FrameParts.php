<?php

namespace Jovian\Graphics\Mindbrix\Painting;

use Surface\Contracts\Drawing\Commands\Rect;

/**
 * The parts of a frame that Rasterizer is asked to draw, each a rectangle of whole pixels.
 *
 * Rasterizer's Core Graphics drawing clears and returns every pixel of the picture it is asked for, so what
 * a frame costs follows the pixels asked for and not what is drawn in them. A frame that changed in a few
 * places is therefore drawn as a few small pictures. Rectangles that lie together are drawn as one, since
 * each picture has a cost of its own, and rectangles that lie apart are drawn each alone, since the pixels
 * between them would be drawn for nothing.
 *
 * Core Graphics smooths a slanted edge by the whole of the shape it has before it, so a shape that the edge
 * of a picture cuts gets other pixels along its edges than the same shape drawn whole. A part therefore
 * grows until it holds all of everything that it would have cut.
 */
final class FrameParts
{
    /**
     * @param list<Rect> $changed the rectangles that changed, in whole pixels within the frame; none
     *                            when all of the frame did
     * @param list<Rect> $uncut the bounds of what no part may cut, within the frame: a part that
     *                          holds some of one grows to hold all of it
     * @param int $apart as many pixels as a picture of its own is worth: two parts are drawn as one
     *                   when that draws no more than this many pixels beyond their own
     * @param int $most above this many rectangles they are not sorted into parts: the box around
     *                  them all is one
     * @return list<Rect> what to draw, in whole pixels, so that every changed pixel is in a part
     */
    public static function of(array $changed, Rect $frame, array $uncut = [], int $apart = 65_536, int $most = 64): array
    {
        if (empty($changed)) {
            return [$frame];
        }

        $parts = count($changed) > $most ? [self::around(...$changed)] : self::joined(array_values($changed), $apart);

        // A part that grew may lie with another now, or reach something else that it must not cut.
        do {
            $before = $parts;
            $parts = self::joined(array_map(static fn(Rect $part): Rect => self::holding($part, $uncut, $frame), $parts), $apart);
        } while ($parts != $before);

        return $parts;
    }

    /**
     * Each part takes in every later one that lies with it, and looks again when it has grown.
     *
     * @param list<Rect> $parts
     * @return list<Rect>
     */
    private static function joined(array $parts, int $apart): array
    {
        for ($i = 0; $i < count($parts); $i++) {
            do {
                $grew = false;

                for ($j = $i + 1; $j < count($parts);) {
                    $both = self::around($parts[$i], $parts[$j]);

                    if (self::area($both) <= self::area($parts[$i]) + self::area($parts[$j]) + $apart) {
                        $parts[$i] = $both;
                        array_splice($parts, $j, 1);
                        $grew = true;
                    } else {
                        $j++;
                    }
                }
            } while ($grew);
        }

        return $parts;
    }

    /**
     * The part, grown to whole pixels around everything it would have cut.
     *
     * @param list<Rect> $uncut
     */
    private static function holding(Rect $part, array $uncut, Rect $frame): Rect
    {
        do {
            $grew = false;

            foreach ($uncut as $whole) {
                $meets = $whole->x < $part->x + $part->width && $whole->x + $whole->width > $part->x
                    && $whole->y < $part->y + $part->height && $whole->y + $whole->height > $part->y;
                $holds = $whole->x >= $part->x && $whole->x + $whole->width <= $part->x + $part->width
                    && $whole->y >= $part->y && $whole->y + $whole->height <= $part->y + $part->height;

                if ($meets && !$holds) {
                    $both = self::around($part, $whole);
                    $x0 = max($frame->x, floor($both->x));
                    $y0 = max($frame->y, floor($both->y));
                    $x1 = min($frame->x + $frame->width, ceil($both->x + $both->width));
                    $y1 = min($frame->y + $frame->height, ceil($both->y + $both->height));
                    $grown = new Rect($x0, $y0, $x1 - $x0, $y1 - $y0);

                    // What is cut by the frame itself is cut the same in the whole frame.
                    if ($grown != $part) {
                        $part = $grown;
                        $grew = true;
                    }
                }
            }
        } while ($grew);

        return $part;
    }

    private static function around(Rect $first, Rect ...$rest): Rect
    {
        [$x0, $y0, $x1, $y1] = [$first->x, $first->y, $first->x + $first->width, $first->y + $first->height];

        foreach ($rest as $rect) {
            $x0 = min($x0, $rect->x);
            $y0 = min($y0, $rect->y);
            $x1 = max($x1, $rect->x + $rect->width);
            $y1 = max($y1, $rect->y + $rect->height);
        }

        return new Rect($x0, $y0, $x1 - $x0, $y1 - $y0);
    }

    private static function area(Rect $rect): float
    {
        return $rect->width * $rect->height;
    }
}
