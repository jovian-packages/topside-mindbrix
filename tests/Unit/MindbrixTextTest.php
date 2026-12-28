<?php

use Surface\Fonts\Text;
use Surface\Fonts\FontLoading;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Painting\Testing\WatchedScript;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Toolkits\UI\TextAlign;
use Surface\Drawing\CommandBuffer;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Source;
use Surface\Contracts\Drawing\Commands\ColorStop;
use Surface\Contracts\Drawing\Commands\FontSource;
use Surface\Contracts\Drawing\Commands\LinearGradient;
use Surface\Painting\Testing\SceneLog as RecordingLog;
use Jovian\Graphics\Mindbrix\Fonts\MindbrixText;
use Jovian\Graphics\Mindbrix\Painting\MindbrixPaintingBridge;

require_once dirname(__DIR__).'/Fixtures/text-check.php';

/**
 * The line painted in $source by a Mindbrix painter in this process, as read out of its target.
 */
function paintMindbrixLineHere(int|Source $source = 0xFFFFFFFF, ?TextAlign $paragraph = null): array
{
    $log = new RecordingLog();
    $app = makeMindbrixTextApp($log);
    $run = is_null($paragraph) ? mindbrixLine() : mindbrixTextParagraph($paragraph);
    $bridge = new MindbrixPaintingBridge($app);
    $pitch = MINDBRIX_TEXT_WIDTH * 4;
    $target = posi_mem_alloc($pitch * MINDBRIX_TEXT_HEIGHT);
    $result = ['run' => $run, 'log' => $log, 'painted' => false, 'pixels' => ''];

    expect($bridge->bringOnline())->toBeTrue();
    $painter = $bridge->painter('text');

    try {
        $prepared = $painter->prepare(
            new SurfaceGeometry(MINDBRIX_TEXT_WIDTH, MINDBRIX_TEXT_HEIGHT),
            PixelFormat::ARGB8888,
            new PixelMemory($target, $pitch),
        );

        if ($prepared && !is_null($run)) {
            $result['painted'] = $painter->render(mindbrixTextBuffer($run, $source));
            $result['pixels'] = mindbrixTextPixels($painter->memory());
        }
    } finally {
        $painter->release();
        $bridge->takeOffline();
        posi_mem_free($target);
    }

    return $result;
}

it('sets a line in the app\'s font for mindbrix, and its painter draws it in its colour inside the line\'s box', function () {
    $here = paintMindbrixLineHere(0xFFFF0000);
    $run = $here['run'];

    expect($run)->not->toBeNull()
        ->and($run->library())->toBe('mindbrix')
        ->and($run->outline())->toBeNull()
        ->and($run->text())->toBe('Hamburgefonstiv')
        ->and($run->count())->toBe(strlen('Hamburgefonstiv'))
        ->and($run->advance())->toBeGreaterThan(0.0)
        ->and($run->ascent())->toBeGreaterThan(0.0)
        ->and($run->descent())->toBeGreaterThan(0.0)
        ->and($here['painted'])->toBeTrue()
        ->and($here['log']->warnings())->toBe([]);

    $ink = mindbrixTextInk($here['pixels'], $run);

    expect($ink['inside'])->toBeGreaterThan(300)
        ->and($ink['outside'])->toBe(0)
        ->and($ink['red'])->toBe($ink['inside'])
        ->and($ink['blue'])->toBe(0);
});

it('fills the line with a gradient through its glyphs, inside the line\'s box', function () {
    $red_to_blue = new LinearGradient(8.0, 0.0, 300.0, 0.0, [new ColorStop(0.0, 0xFFFF0000), new ColorStop(1.0, 0xFF0000FF)]);
    $here = paintMindbrixLineHere($red_to_blue);
    $ink = mindbrixTextInk($here['pixels'], $here['run']);

    expect($here['painted'])->toBeTrue()
        ->and($here['log']->warnings())->toBe([])
        ->and($ink['inside'])->toBeGreaterThan(300)
        ->and($ink['outside'])->toBe(0)
        ->and($ink['red'])->toBeGreaterThan(0)
        ->and($ink['blue'])->toBeGreaterThan(0);
});

it('paints the line through the process route as it paints it here', function () {
    $here = md5(paintMindbrixLineHere()['pixels']);
    $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/routed-text.php', ['process'], 60.0);

    expect($run['timed_out'])->toBeFalse('The process route hung.')
        ->and($run['result'])->toBe(['error' => null, 'pixels' => $here, 'ink' => true], $run['output']);
});

it('sets a paragraph to a width with mindbrix, and its painter draws its lines inside the paragraph\'s box, aligned', function () {
    $here = paintMindbrixLineHere(paragraph: TextAlign::LEFT);
    $right = paintMindbrixLineHere(paragraph: TextAlign::RIGHT);
    $paragraph = $here['run'];

    expect($paragraph)->not->toBeNull()
        ->and($paragraph->library())->toBe('mindbrix')
        ->and($paragraph->width())->toBe(120.0)
        ->and($paragraph->align())->toBe(TextAlign::LEFT)
        ->and($paragraph->lines())->toBeGreaterThan(2)
        ->and($paragraph->ascent())->toBeGreaterThan(0.0)
        ->and($paragraph->height())->toBeGreaterThan($paragraph->lines() * 12.0)
        ->and($right['run']->lines())->toBe($paragraph->lines())
        ->and($here['painted'])->toBeTrue()
        ->and($right['painted'])->toBeTrue()
        ->and($here['log']->warnings())->toBe([]);

    $ink = mindbrixParagraphInk($here['pixels'], $paragraph);
    $right_ink = mindbrixParagraphInk($right['pixels'], $right['run']);

    // Each line's glyphs ink rows of their own, and a right-aligned line starts further in.
    expect($ink['inside'])->toBeGreaterThan(0)
        ->and($ink['outside'])->toBe(0)
        ->and($ink['rows'])->toBeGreaterThan($paragraph->lines() * 5)
        ->and($right_ink['outside'])->toBe(0)
        ->and($right_ink['left'])->toBeGreaterThan($ink['left']);
});

it('paints the paragraph through the process route as it paints it here', function () {
    $here = md5(paintMindbrixLineHere(paragraph: TextAlign::LEFT)['pixels']);

    foreach (['process'] as $route) {
        $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/routed-text.php', [$route, 'paragraph'], 60.0);

        expect($run['timed_out'])->toBeFalse("The {$route} route hung.")
            ->and($run['result'])->toBe(['error' => null, 'pixels' => $here, 'ink' => true], $run['output']);
    }
});

it('sets no line when the font\'s file is not there, and says why', function () {
    $log = new RecordingLog();
    $text = new MindbrixText(makeMindbrixTextApp($log));

    expect($text->line('Hamburgefonstiv', new FontSource('/no/such/font.ttf'), 32.0))->toBeNull()
        ->and($log->logged('Font [/no/such/font.ttf] was not loaded: there is no file there.'))->toBeTrue()
        ->and($log->logged('Text was not set: Core Text refused it in font [/no/such/font.ttf] at size [32].'))->toBeTrue();
});

it('opens the app\'s font in mindbrix, through core text as the app boots, before any line is set, and lets it go on close', function () {
    $log = new RecordingLog();
    makeMindbrixTextApp($log);
    $loader = FontLoading::driver('coretext');

    // A font loading driver with a font open refuses to go offline.
    expect($loader->takeOffline())->toBeFalse()
        ->and($log->logged('Core Text font library refused to go offline: a font is still open.'))->toBeTrue();

    Text::close();

    expect($loader->takeOffline())->toBeTrue();
});

it('cuts no letter at the edge of a part of the frame, so that a line is smoothed as in the whole frame', function () {
    $app = makeMindbrixTextApp(new RecordingLog());
    $bridge = new MindbrixPaintingBridge($app);
    expect($bridge->bringOnline())->toBeTrue();

    [$width, $height, $pitch] = [900, 320, 900 * 4];
    $frames = [];

    foreach (['whole', 'in-parts'] as $name) {
        $address = posi_mem_alloc($pitch * $height);
        $painter = $bridge->painter($name);
        expect($painter->prepare(new SurfaceGeometry($width, $height), PixelFormat::ARGB8888, new PixelMemory($address, $pitch)))->toBeTrue();
        $frames[$name] = [$painter, $address];
    }

    // The pixels of a frame from one row to before another.
    $rows = fn(string $name, int $from, int $to): string => posi_mem_read($frames[$name][1], ($to - $from) * $pitch, $from * $pitch);

    try {
        // Letters 240 pixels high with long slanted strokes, on white.
        $line = Text::line('WAVY', 'body', 240.0);
        $scene = new CommandBuffer();
        $scene->paint(0xFFFFFFFF);
        $scene->glyphs($line, 20.0, 250.0, 0xFF203040);
        $scene->finish();

        $grey = new CommandBuffer();
        $grey->paint(0xFF808080);

        // Twelve rows through the middle of the letters changed: every stroke goes on above and below.
        expect($line)->not->toBeNull()
            ->and($line->advance())->toBeGreaterThan(500.0)
            ->and($frames['whole'][0]->render($scene))->toBeTrue()
            ->and($frames['in-parts'][0]->render($grey->finish()))->toBeTrue()
            ->and($frames['in-parts'][0]->render($scene, new Rect(0.0, 150.0, 900.0, 12.0)))->toBeTrue();

        $one = $rows('whole', 150, 162);
        $other = $rows('in-parts', 150, 162);
        $most = 0;

        foreach (unpack('C*', $one ^ $other) as $at => $changed) {
            if ($changed !== 0) {
                $most = max($most, abs(ord($one[$at - 1]) - ord($other[$at - 1])));
            }
        }

        // Ink is there, it is the same as in the whole frame to the level that counts as one colour, and
        // above and below the changed rows nothing was painted.
        expect(substr_count($one, "\x40\x30\x20\xFF"))->toBeGreaterThan(1000)
            ->and($most)->toBeLessThanOrEqual(1)
            ->and($rows('in-parts', 0, 150))->toBe(str_repeat("\x80\x80\x80\xFF", 900 * 150))
            ->and($rows('in-parts', 162, 320))->toBe(str_repeat("\x80\x80\x80\xFF", 900 * 158));
    } finally {
        foreach ($frames as [$painter, $address]) {
            $painter->release();
            posi_mem_free($address);
        }

        expect($bridge->takeOffline())->toBeTrue();
    }
});
