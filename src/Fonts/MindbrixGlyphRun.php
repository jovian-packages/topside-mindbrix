<?php

namespace Jovian\Graphics\Mindbrix\Fonts;

use Surface\Contracts\Fonts\SetLine;
use Surface\Contracts\Drawing\Commands\Path;
use Surface\Contracts\Drawing\Commands\FontSource;

/**
 * A line of text set for Mindbrix. Rasterizer lays text out with Core Text as it adds it to a scene,
 * mapping the characters to their glyphs and placing them there, so the run is the text, its font
 * and its size; it holds no glyph ids or placements in memory. Only a Mindbrix painter draws it.
 */
final readonly class MindbrixGlyphRun implements SetLine
{
    public function __construct(
        private string $text,
        private int $count,
        private FontSource $font,
        private float $size,
        private float $advance,
        private float $ascent,
        private float $descent,
    ) {}

    /**
     * How many glyphs Core Text set the text in.
     */
    public function count(): int
    {
        return $this->count;
    }

    /**
     * Rasterizer keeps no glyph ids here: it lays the text out again as it adds it to a scene.
     */
    public function glyphs(): int
    {
        return 0;
    }

    public function glyphStride(): int
    {
        return 0;
    }

    /**
     * Rasterizer keeps no placements here: its layout places the glyphs as it adds them.
     */
    public function positions(): int
    {
        return 0;
    }

    public function positionStride(): int
    {
        return 0;
    }

    public function placement(): int
    {
        return 0;
    }

    public function size(): float
    {
        return $this->size;
    }

    public function font(): FontSource
    {
        return $this->font;
    }

    public function library(): string
    {
        return 'mindbrix';
    }

    public function text(): string
    {
        return $this->text;
    }

    public function outline(): ?Path
    {
        return null;
    }

    /**
     * How far the line moves along its baseline, in points at its size.
     */
    public function advance(): float
    {
        return $this->advance;
    }

    /**
     * How far the font rises above the baseline, in points at its size.
     */
    public function ascent(): float
    {
        return $this->ascent;
    }

    /**
     * How far the font drops below the baseline, in points at its size.
     */
    public function descent(): float
    {
        return $this->descent;
    }
}
