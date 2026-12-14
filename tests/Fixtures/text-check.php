<?php

/*
 * The app, the line of text and the pixel reads the Mindbrix text tests share, the routed-text child
 * included.
 */

use Surface\Fonts\Text;
use Surface\Core\Bootstrap\LoadFonts;
use Voyager\Config\Repository;
use Surface\Drawing\CommandBuffer;
use Voyager\Core\RenderedInstance;
use Surface\Fonts\FontsServiceProvider;
use Surface\Contracts\Fonts\SetLine;
use Surface\Contracts\Fonts\SetParagraph;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Toolkits\UI\TextAlign;
use Surface\Contracts\Drawing\Commands\Source;
use Jovian\Graphics\Mindbrix\Fonts\MindbrixGlyphRun;
use Jovian\UIToolkits\Appkit\Providers\AppkitServiceProvider;
use Jovian\Graphics\Mindbrix\Providers\MindbrixServiceProvider;

const MINDBRIX_TEXT_WIDTH = 400;
const MINDBRIX_TEXT_HEIGHT = 64;

/**
 * An application that paints with Mindbrix and ships one font from the system's font folder, with
 * the Fonts component, the AppKit package (whose provider adds Core Text's font loading driver) and
 * this package registered and its fonts found and opened as the bootstrapper finds and opens them.
 */
function makeMindbrixTextApp(?object $log = null): RenderedInstance
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository([
        'painting' => ['default' => 'mindbrix'],
        'fonts' => [
            'paths' => ['/System/Library/Fonts'],
            'fonts' => ['body' => ['file' => 'Helvetica.ttc']],
        ],
    ]));

    if (!is_null($log)) {
        $app->registerInstance('log', $log);
    }

    $app->register(FontsServiceProvider::class);
    $app->register(AppkitServiceProvider::class);
    $app->register(MindbrixServiceProvider::class);
    (new LoadFonts())->bootstrap($app);

    return $app;
}

/**
 * One line in the font of the app made last, asked of Text as an app asks for it, and set for
 * Mindbrix.
 */
function mindbrixLine(): ?MindbrixGlyphRun
{
    return Text::line('Hamburgefonstiv', 'body', 32.0);
}

/**
 * Text too long for a width of 120 at size 12.0, asked of Text as an app asks for a paragraph, and set
 * by Core Text for Mindbrix in lines aligned as $align says.
 */
function mindbrixTextParagraph(TextAlign $align = TextAlign::LEFT): ?SetParagraph
{
    return Text::paragraph('Hamburgefonstiv is set on more than one line of this box', 'body', 12.0, 120.0, $align);
}

/**
 * A recording that draws the line or paragraph in $source, 8 pixels in, its top 8 pixels down.
 */
function mindbrixTextBuffer(SetLine|SetParagraph $run, int|Source $source = 0xFFFFFFFF): CommandBuffer
{
    $buffer = new CommandBuffer();
    $buffer->glyphs($run, 8.0, 8.0 + $run->ascent(), $source);
    $buffer->finish();

    return $buffer;
}

/**
 * The painted rows, read out of the target with ext-posi.
 */
function mindbrixTextPixels(PixelMemory $memory): string
{
    $pixels = '';

    for ($row = 0; $row < MINDBRIX_TEXT_HEIGHT; $row++) {
        $pixels .= posi_mem_read($memory->address, MINDBRIX_TEXT_WIDTH * 4, $row * $memory->pitch);
    }

    return $pixels;
}

/**
 * How many pixels hold ink inside the line's box (its advance, from its ascent above the baseline
 * to its descent below it, one pixel of antialiasing around), and how many outside it; and how many
 * inked pixels have red and blue above zero, the B and R bytes of each ARGB8888 pixel.
 *
 * @return array{inside: int, outside: int, red: int, blue: int}
 */
function mindbrixTextInk(string $pixels, MindbrixGlyphRun $run): array
{
    $baseline = 8.0 + $run->ascent();
    $x0 = (int) floor(8.0) - 1;
    $x1 = (int) ceil(8.0 + $run->advance()) + 1;
    $y0 = (int) floor($baseline - $run->ascent()) - 1;
    $y1 = (int) ceil($baseline + $run->descent()) + 1;
    $ink = ['inside' => 0, 'outside' => 0, 'red' => 0, 'blue' => 0];

    for ($y = 0; $y < MINDBRIX_TEXT_HEIGHT; $y++) {
        for ($x = 0; $x < MINDBRIX_TEXT_WIDTH; $x++) {
            $at = (($y * MINDBRIX_TEXT_WIDTH) + $x) * 4;

            if (ord($pixels[$at + 3]) !== 0) {
                $inside = $x >= $x0 && $x < $x1 && $y >= $y0 && $y < $y1;
                $ink[$inside ? 'inside' : 'outside']++;
                $ink['red'] += (int) (ord($pixels[$at + 2]) > 0);
                $ink['blue'] += (int) (ord($pixels[$at]) > 0);
            }
        }
    }

    return $ink;
}

/**
 * How many pixels hold ink inside the paragraph's box (its width across and its height down from its
 * top, one pixel of antialiasing around), how many outside it, how many rows hold ink, and the first
 * column that holds any.
 *
 * @return array{inside: int, outside: int, rows: int, left: int}
 */
function mindbrixParagraphInk(string $pixels, SetParagraph $paragraph): array
{
    $x0 = 8 - 1;
    $x1 = (int) ceil(8.0 + $paragraph->width()) + 1;
    $y0 = 8 - 1;
    $y1 = (int) ceil(8.0 + $paragraph->height()) + 1;
    $ink = ['inside' => 0, 'outside' => 0, 'rows' => 0, 'left' => MINDBRIX_TEXT_WIDTH];

    for ($y = 0; $y < MINDBRIX_TEXT_HEIGHT; $y++) {
        $row_inked = false;

        for ($x = 0; $x < MINDBRIX_TEXT_WIDTH; $x++) {
            if (ord($pixels[(($y * MINDBRIX_TEXT_WIDTH) + $x) * 4 + 3]) !== 0) {
                $inside = $x >= $x0 && $x < $x1 && $y >= $y0 && $y < $y1;
                $ink[$inside ? 'inside' : 'outside']++;
                $ink['left'] = min($ink['left'], $x);
                $row_inked = true;
            }
        }

        $ink['rows'] += (int) $row_inked;
    }

    return $ink;
}
