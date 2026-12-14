<?php

namespace Jovian\Graphics\Mindbrix\Painting;

use RAPath;
use CGPath;
use Surface\Contracts\Drawing\Commands\Matrix;
use Surface\Contracts\Drawing\Commands\PathVerb;

/**
 * A Rasterizer path with the outline it was built from, kept so the painter can build the same
 * outline in pixels (a clip path, which Rasterizer applies before the draw's own transform) and as a
 * Core Graphics path (a pattern's fill or stroke, a clip path a second target is composited through).
 */
final class RasterizerPath
{
    /** @var list<PathVerb> */
    private array $verbs = [];

    /** @var list<float> */
    private array $points = [];

    /** @var array<string, RAPath> */
    private array $mapped = [];

    private ?CGPath $cg_path = null;

    public function __construct(public readonly RAPath $path) {}

    public function moveTo(float $x, float $y): void
    {
        $this->path->moveToY($x, $y);
        $this->verbs[] = PathVerb::MOVE;
        array_push($this->points, $x, $y);
    }

    public function lineTo(float $x, float $y): void
    {
        $this->path->lineToY($x, $y);
        $this->verbs[] = PathVerb::LINE;
        array_push($this->points, $x, $y);
    }

    public function cubicTo(float $x1, float $y1, float $x2, float $y2, float $x, float $y): void
    {
        $this->path->cubicToY1X2Y2X3Y3($x1, $y1, $x2, $y2, $x, $y);
        $this->verbs[] = PathVerb::CUBIC;
        array_push($this->points, $x1, $y1, $x2, $y2, $x, $y);
    }

    public function close(): void
    {
        $this->path->close();
        $this->verbs[] = PathVerb::CLOSE;
    }

    /**
     * The outline with every point mapped by $matrix, kept per matrix. An affine map takes a cubic
     * to the cubic through the mapped control points, so the mapped outline is exact.
     */
    public function mapped(Matrix $matrix, MindbrixPaintingAPI $api): RAPath
    {
        $key = "{$matrix->xx},{$matrix->yx},{$matrix->xy},{$matrix->yy},{$matrix->x0},{$matrix->y0}";

        if (!isset($this->mapped[$key])) {
            $this->mapped[$key] = $api->mappedPath($this->verbs, $this->points, $matrix);
        }

        return $this->mapped[$key];
    }

    /**
     * The outline as a Core Graphics path, in the space it was built in.
     */
    public function cgPath(MindbrixPaintingAPI $api): CGPath
    {
        if (is_null($this->cg_path)) {
            $this->cg_path = $api->cgPath($this->verbs, $this->points);
        }

        return $this->cg_path;
    }
}
