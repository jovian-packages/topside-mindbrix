<?php

use Surface\Drawing\CommandBuffer;
use Surface\Drawing\PixelSurface;
use Surface\Painting\Testing\SceneLog;
use Surface\Painting\Routing\RoutedSurfaceHost;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\NativeHandleKind;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Painting\PaintingStatus;
use Jovian\Graphics\Mindbrix\Painting\MindbrixPaintingBridge;

require_once dirname(__DIR__).'/Fixtures/scene-check.php';

// Run this file alone. The default suite is offscreen.
it('shows frames with a view of its own in the view it is handed, follows that view, and leaves it as it found it', function () {
    $log = new SceneLog();
    $painting = new MindbrixPaintingBridge(makeMindbrixApp($log));
    expect($painting->bringOnline())->toBeTrue();

    $application = NSApplication::sharedApplication();
    $application->setActivationPolicy(NSApplicationActivationPolicy::REGULAR);
    $application->finishLaunching();
    $window = NSWindow::initWithContentRectStyleMaskBackingDefer(
        new NSRect(0, 0, 320, 240), NSWindowStyleMask::TITLED, NSBackingStoreType::BUFFERED, false,
    );
    $window->setReleasedWhenClosed(false);
    $target = new RoutedSurfaceHost($painting);
    $surface = $target->drawingSurface();
    $painter = $painting->painter('main');

    try {
        $view = $window->contentView();
        $view->setWantsLayer(true);
        $window->orderFront(null);
        $application->updateWindows();
        $measure = static function () use ($view, $window): SurfaceGeometry {
            $pixels = $view->convertRectToBacking($view->bounds());

            return new SurfaceGeometry((int) round($pixels->width), (int) round($pixels->height), $window->backingScaleFactor());
        };
        $geometry = $measure();
        $whole = [new Rect(0.0, 0.0, (float) $geometry->width, (float) $geometry->height)];
        $inside = static fn (): array => array_map(static fn ($sub) => $sub->pointer(), $view->subviews());
        $frame = static function (int $color): CommandBuffer {
            $buffer = new CommandBuffer();
            $buffer->paint(0xFF112233);
            $buffer->fillRect(40.0, 40.0, 120.0, 80.0, $color);
            $buffer->finish();

            return $buffer;
        };
        $before = $inside();

        // A layer is no place for a view, a pixel surface is shown by its host, and a surface not attached has no handle.
        expect($painter->prepareOn($surface))->toBeFalse()
            ->and($target->place($geometry, new NativeHandle(NativeHandleKind::COCOA_LAYER, $view->layer()->pointer())))->toBeTrue()
            ->and($painter->prepareOn($surface))->toBeFalse()
            ->and($painter->prepareOn(new PixelSurface()))->toBeFalse()
            ->and($painter->status())->toBe(PaintingStatus::UNPREPARED)
            ->and($inside())->toBe($before)
            ->and($log->warnings())->toHaveCount(3);

        expect($target->place($geometry, new NativeHandle(NativeHandleKind::COCOA_VIEW, $view->pointer())))->toBeTrue()
            ->and($painter->prepareOn($surface))->toBeTrue()
            ->and($painter->surface())->toBe($surface)
            ->and($painter->memory())->toBeNull()
            ->and($painter->geometry())->toEqual($geometry)
            ->and($inside())->toHaveCount(count($before) + 1);

        $own = NSView::fromPointer(array_values(array_diff($inside(), $before))[0]);
        expect([$own->frame()->width, $own->frame()->height])->toBe([$view->bounds()->width, $view->bounds()->height])
            ->and($own->layer()->contentsScale())->toBe($geometry->scale);

        // Rasterizer draws the whole of the list it is shown: a frame is the whole picture, whatever is said to have changed.
        expect($painter->render($frame(0xFFFFCC00)))->toBeTrue()
            ->and($painter->repainted())->toEqual($whole)
            ->and($painter->render($frame(0xFF00CCFF), new Rect(40.0, 40.0, 120.0, 80.0)))->toBeTrue()
            ->and($painter->repainted())->toEqual($whole);

        // The window grows: the next frame is drawn at the view's new size, in the same view.
        $window->setContentSize(new NSSize(400.0, 300.0));
        $application->updateWindows();
        $grown = $measure();

        expect($grown->width)->toBeGreaterThan($geometry->width)
            ->and($target->place($grown, $surface->backing()->handle))->toBeTrue()
            ->and($painter->render($frame(0xFFFFCC00)))->toBeTrue()
            ->and($painter->geometry())->toEqual($grown)
            ->and($painter->repainted())->toEqual([new Rect(0.0, 0.0, (float) $grown->width, (float) $grown->height)])
            ->and($inside())->toHaveCount(count($before) + 1)
            ->and([$own->frame()->width, $own->frame()->height])->toBe([400.0, 300.0]);

        // Handed another view, it moves there and leaves the first as it found it.
        $other = NSView::initWithFrame(new NSRect(0.0, 0.0, 100.0, 80.0));
        $view->addSubview($other);
        $with_other = $inside();

        expect($target->place(new SurfaceGeometry(100, 80, 1.0), new NativeHandle(NativeHandleKind::COCOA_VIEW, $other->pointer())))->toBeTrue()
            ->and($painter->render($frame(0xFFFFCC00)))->toBeTrue()
            ->and($inside())->toBe([...$before, $other->pointer()])
            ->and($other->subviews())->toHaveCount(1)
            ->and($target->place($grown, new NativeHandle(NativeHandleKind::COCOA_VIEW, $view->pointer())))->toBeTrue()
            ->and($painter->render($frame(0xFF00CCFF)))->toBeTrue()
            ->and($other->subviews())->toHaveCount(0)
            ->and($inside())->toHaveCount(count($with_other));

        $other->removeFromSuperview();

        // Asked for memory, it leaves the view; released from a surface, it leaves it too.
        expect($painter->prepare(new SurfaceGeometry(64, 48)))->toBeTrue()
            ->and($painter->surface())->toBeNull()
            ->and($painter->memory())->not->toBeNull()
            ->and($inside())->toBe($before)
            ->and($painter->prepareOn($surface))->toBeTrue()
            ->and($painter->memory())->toBeNull()
            ->and($inside())->toHaveCount(count($before) + 1);

        $painter->release();

        expect($inside())->toBe($before)
            ->and($painter->surface())->toBeNull()
            ->and($log->warnings())->toHaveCount(3);
    } finally {
        $painter->release();
        $surface->detach($target);
        $surface->release($target);
        $window->close();
        $painting->takeOffline();
    }
});
