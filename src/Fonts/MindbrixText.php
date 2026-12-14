<?php

namespace Jovian\Graphics\Mindbrix\Fonts;

use Surface\Fonts\FontLoading;
use Voyager\Contracts\Core\FrameworkCore;
use Surface\Fonts\TextParagraph;
use Surface\Contracts\Fonts\OpensFonts;
use Surface\Contracts\Fonts\SetsParagraphs;
use Surface\Contracts\Toolkits\UI\TextAlign;
use Surface\Contracts\Fonts\LoadedFont;
use Surface\Contracts\Fonts\TextSettingDriver;
use Jovian\UIToolkits\Appkit\Fonts\CoreTextLines;
use Jovian\UIToolkits\Appkit\Fonts\CoreTextFontsAPI;
use Surface\Contracts\Drawing\Commands\FontSource;

/**
 * Sets text for Mindbrix. Rasterizer opens no font file and lays text out with Core Text, so Core
 * Text's font loading driver opens the face and the line is measured as Core Text sets it; the run
 * that comes back is the text, which a Mindbrix painter adds to its scene as it draws.
 */
class MindbrixText implements TextSettingDriver, OpensFonts, SetsParagraphs
{
    /**
     * The fonts open() opened, by file and face.
     *
     * @var array<string, LoadedFont>
     */
    protected array $opened = [];

    protected CoreTextFontsAPI $api;

    protected CoreTextLines $lines;

    public function __construct(
        protected FrameworkCore $app,
    ) {
        $this->api = new CoreTextFontsAPI();
        $this->lines = new CoreTextLines($this->api);
    }

    /**
     * The UTF-8 $text set on one line in the face $font names, at $size; null when the text is not
     * UTF-8, the font does not open in Core Text, or Core Text refuses the text.
     */
    public function line(string $text, FontSource $font, float $size): ?MindbrixGlyphRun
    {
        $results = null;

        if (preg_match('//u', $text) !== 1) {
            $this->logFailure('Text was not set: it is not UTF-8, which Core Text reads.');
        } else {
            $line = $this->lines->line($text, $font, $size);

            if (is_null($line)) {
                $this->logFailure("Text was not set: Core Text refused it in font [{$font->file}] at size [{$size}].");
            } else {
                $metrics = $this->api->measure($line);
                $results = new MindbrixGlyphRun(
                    $text,
                    $metrics['count'],
                    $font,
                    $size,
                    $metrics['advance'],
                    $metrics['ascent'],
                    $metrics['descent'],
                );
            }
        }

        return $results;
    }

    /**
     * The UTF-8 $text set in the face $font names, at $size, into lines no wider than $width, by Core
     * Text: it breaks, stacks and aligns the lines in a frame. Null when the text is not UTF-8, the
     * font does not open in Core Text, or Core Text refuses the text.
     */
    public function paragraph(string $text, FontSource $font, float $size, float $width, TextAlign $align = TextAlign::LEFT): ?TextParagraph
    {
        $results = null;
        $count = preg_match_all('/./su', $text);

        if ($count === false) {
            $this->logFailure('Text was not set in a paragraph: it is not UTF-8, which Core Text reads.');
        } else {
            $set = $this->lines->paragraph($text, $font, $size, $width, $align);

            if (is_null($set)) {
                $this->logFailure("Text was not set in a paragraph: Core Text refused it in font [{$font->file}] at size [{$size}].");
            } else {
                $results = new TextParagraph('mindbrix', $text, $count, $font, $size, $width, $align, $set['height'], $set['lines'], $set['ascent']);
            }
        }

        return $results;
    }

    /**
     * Opens the face $font names with Core Text's font loading driver, which sets every line in it.
     */
    public function open(FontSource $font): bool
    {
        $loaded = FontLoading::driver('coretext')?->load($font);

        if (!is_null($loaded)) {
            $this->opened[$font->key()] = $loaded;
        }

        return !is_null($loaded);
    }

    /**
     * Closes the face open() opened for $font in Core Text.
     */
    public function close(FontSource $font): void
    {
        $key = $font->key();
        ($this->opened[$key] ?? null)?->release();
        unset($this->opened[$key]);
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function logFailure(string $message, array $context = []): void
    {
        if ($this->app->has('log')) {
            $this->app->make('log')->warning($message, $context);
        }
    }
}
