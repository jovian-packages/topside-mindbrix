<?php

namespace Jovian\Graphics\Mindbrix\Painting;

use NSRect;
use NSView;
use RAPath;
use CGImage;
use RAPaint;
use WeakMap;
use CGBitmapContext;
use NSAttributedString;
use Surface\Painting\Painter;
use Surface\Drawing\PixelSurface;
use Surface\Contracts\Fonts\SetParagraph;
use Surface\Contracts\Painting\SecondTargetKind;
use Surface\Painting\Concerns\TracksDrawingState;
use Surface\Painting\Concerns\PaintsThroughSecondTarget;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\DrawingSurface;
use Surface\Contracts\Drawing\NativeHandleKind;
use Surface\Contracts\Painting\PaintingStatus;
use Surface\Contracts\Painting\Shading\PaintsSurface;
use Surface\Contracts\Painting\StateMachines\PainterReady;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Image;
use Surface\Contracts\Drawing\Commands\Matrix;
use Surface\Contracts\Drawing\Commands\Source;
use Surface\Contracts\Drawing\Commands\Spread;
use Surface\Contracts\Drawing\Commands\Stroke;
use Surface\Contracts\Drawing\Commands\FillRule;
use Surface\Contracts\Drawing\Commands\GlyphRun;
use Surface\Contracts\Drawing\Commands\BlendMode;
use Surface\Contracts\Drawing\Commands\StrokeCap;
use Surface\Contracts\Drawing\Commands\StrokeJoin;
use Surface\Contracts\Drawing\Commands\ImageFilter;
use Surface\Contracts\Drawing\Commands\ImagePattern;
use Surface\Contracts\Drawing\Commands\LinearGradient;
use Surface\Contracts\Drawing\Commands\RadialGradient;

/**
 * Paints through Mindbrix's Rasterizer. Prepared on a surface, the frame's list is shown by
 * Rasterizer's own view in its Metal mode, placed in the view the surface hands over (RasterizerScreen).
 * Rasterizer keeps no picture: it draws the whole of the list it is shown, so a frame on a surface
 * is the whole picture, whatever is said to have changed, and repainted() answers the whole frame.
 *
 * Prepared in memory, the list is drawn by Core Graphics (the view's `useCG`) into the target's
 * memory, and what follows is about that.
 *
 * Rasterizer's Core Graphics drawing costs by the pixels of the picture it is asked for, whatever is
 * drawn in them. A frame with changed rectangles is therefore drawn as the parts FrameParts makes of
 * them, each a picture of its own size, and a frame without any as one picture of the frame.
 *
 * Core Graphics smooths a slanted or curved edge by the whole of the shape it has before it, so a
 * shape that a picture's edge cuts gets other edge pixels than the same shape drawn whole. While a
 * frame is drawn in parts the painter therefore keeps the bounds of every draw that is not a plain
 * rectangle, and FrameParts lets no part cut one. A rectangle with a colour or a gradient, and an
 * image the size of the frame, are the same wherever they are cut.
 *
 * Rasterizer gives each draw a clip rectangle and one clip path, both applied in the frame's pixels
 * before the draw's own transform (`RasterizerCG.hpp`). The painter passes the clip rectangles'
 * intersection, or `CGRectNull` for none, and adds no draw at all when the clips leave nothing.
 * The innermost clip path is passed mapped into pixels by the transform it was set under; each clip
 * path outside it opens a second target, which is composited through it.
 *
 * Layers and those second targets are frame-sized lists, composited into the target below them on
 * the stack (or the frame) through Core Graphics. Rasterizer stretches an image paint over its
 * path's bounds, so a pattern, a masked source and every composite are built by Core Graphics as a
 * frame-sized image and drawn as a frame-sized rectangle. Nested buffers are replayed: a pattern or a
 * mask inside one is built in pixels, which a scene kept for reuse under another transform could
 * not hold.
 *
 * Rasterizer lays text out with Core Text and adds a draw for each glyph, coloured only by the
 * attributed string. The painter lays the run out the same way to find its first baseline, adds
 * the text, and gives the draws Rasterizer added the run's colour, blend mode and clip path; a
 * gradient or pattern is masked by the glyphs instead.
 */
class MindbrixPainter extends Painter implements PaintsSurface
{
    use TracksDrawingState;
    use PaintsThroughSecondTarget;

    private ?CGBitmapContext $ctx = null;

    private ?RasterizerTarget $root = null;

    /** The surface the painter is prepared on, with Rasterizer's view in the surface's and the surface's generation then. */
    private ?DrawingSurface $surface = null;

    private ?RasterizerScreen $screen = null;

    private int $generation = 0;

    /** @var list<Rect> */
    private array $frame_changed_pixels = [];

    /** @var list<Rect> The bounds, in the frame's pixels, of the frame's draws that no part may cut. */
    private array $frame_uncut = [];

    private bool $logged_focal_point = false;

    /** @var WeakMap<Image, CGImage> */
    private WeakMap $reflected;

    public function __construct(string $name, MindbrixPaintingBridge $bridge)
    {
        $this->reflected = new WeakMap();
        parent::__construct($name, $bridge);
    }

    private function api(): MindbrixPaintingAPI
    {
        /** @var MindbrixPaintingAPI $api */
        $api = $this->bridge->api();

        return $api;
    }

    protected function resetCaches(): void
    {
        parent::resetCaches();
        $this->reflected = new WeakMap();
    }

    /**
     * Rasterizer gradients have no spread mode: REPEAT and REFLECT reach this painter laid out as
     * PAD gradients over the clip.
     *
     * @return list<Spread>
     */
    protected function gradientSpreads(): array
    {
        return [Spread::PAD];
    }

    protected function supportedBlendModes(): array
    {
        return [
            BlendMode::NORMAL,
            BlendMode::MULTIPLY,
            BlendMode::SCREEN,
            BlendMode::OVERLAY,
            BlendMode::DARKEN,
            BlendMode::LIGHTEN,
            BlendMode::COLOR_DODGE,
            BlendMode::COLOR_BURN,
            BlendMode::HARD_LIGHT,
            BlendMode::SOFT_LIGHT,
            BlendMode::DIFFERENCE,
            BlendMode::EXCLUSION,
        ];
    }

    protected function supportedImageFormats(): array
    {
        return [PixelFormat::ARGB8888];
    }

    public function surface(): ?DrawingSurface
    {
        return $this->surface;
    }

    /**
     * Places Rasterizer's view in the view the surface hands over, or fits the one that is there
     * already to it.
     */
    public function prepareOn(DrawingSurface $surface): bool
    {
        $geometry = $surface->geometry();
        $handle = $surface->backing()?->handle;
        $refusal = match (true) {
            is_null($geometry) => 'it is not attached',
            $surface instanceof PixelSurface => 'its host shows pixels it is handed',
            is_null($handle) => 'its host gave no native handle',
            $handle->kind !== NativeHandleKind::COCOA_VIEW => "Rasterizer shows frames with a view of its own, which goes in a Cocoa view, not in a {$handle->kind->name} handle",
            default => $this->targetRefusal($geometry),
        };

        if (!is_null($refusal)) {
            $this->bridge->logFailure("Painter [{$this->name}] was not prepared on a surface: {$refusal}.");

            return false;
        }

        // The view that is in this host already stays there: freeTarget() takes out one that is in another.
        $screen = $this->screen?->isIn($handle->address) ? $this->screen : null;

        if (!is_null($screen)) {
            $this->screen = null;
        }

        if ($this->status() !== PaintingStatus::UNPREPARED) {
            $this->freeTarget();
        }

        $this->screen = $screen ?? new RasterizerScreen(NSView::fromPointer($handle->address));
        $this->screen->fit($geometry->scale);
        $this->surface = $surface;
        $this->generation = $surface->generation();
        $this->given_memory = null;
        $this->last_buffer = null;
        $this->repainted = [];
        $this->state = new PainterReady($geometry, null);

        return true;
    }

    /**
     * Memory asked of a painter that is on a surface: it leaves the surface first.
     */
    public function prepare(
        SurfaceGeometry $geometry,
        PixelFormat $format = PixelFormat::ARGB8888,
        ?PixelMemory $into = null,
    ): bool {
        if (!is_null($this->surface) && is_null($this->prepareRefusal($geometry, $format, $into))) {
            $this->release();
        }

        return parent::prepare($geometry, $format, $into);
    }

    /**
     * Starts a frame. On a surface whose geometry or backing changed since the painter was prepared on
     * it, Rasterizer's view is fitted to it first.
     */
    public function begin(Rect ...$changed): bool
    {
        $surface = $this->surface;
        $moved = !is_null($surface) && ($this->status() === PaintingStatus::READY)
            && ($surface->generation() !== $this->generation);

        if ($moved && !$this->prepareOn($surface)) {
            return false;
        }

        return parent::begin(...$changed);
    }

    /**
     * On a surface Rasterizer draws the whole of the list: the whole frame is repainted.
     */
    protected function resolveRepainted(SurfaceGeometry $geometry, array $changed_pixels): array
    {
        return is_null($this->surface) ? $changed_pixels : [$this->frameRect()];
    }

    protected function allocateTarget(SurfaceGeometry $geometry, ?PixelMemory $into): ?PixelMemory
    {
        $pitch = !is_null($into) ? $into->pitch : ($geometry->width * 4);
        $address = !is_null($into) ? $into->address : 0;
        $ctx = $this->api()->createBitmapContext($address, $geometry->width, $geometry->height, $pitch);

        if (is_null($ctx)) {
            return null;
        }

        $data = $ctx->getData();

        if ($data === 0) {
            return null;
        }

        $this->ctx = $ctx;

        return new PixelMemory($data, $pitch);
    }

    protected function releasePreviousTarget(): void
    {
        // The bitmap context is released when allocateTarget() replaces it.
    }

    protected function freeTarget(): void
    {
        $this->resetSecondTargets();
        $this->screen?->remove();
        $this->screen = null;
        $this->surface = null;
        $this->ctx = null;
        $this->root = null;
    }

    protected function beginFrame(Matrix $base, array $changed_points, array $changed_pixels): bool
    {
        $this->resetSecondTargets();
        $this->resetDrawingState($base);
        $this->root = $this->api()->newTarget($this->geometry()->height);
        $this->frame_changed_pixels = is_null($this->surface) ? $changed_pixels : [];
        $this->frame_uncut = [];

        return true;
    }

    /**
     * Has Rasterizer draw what changed, a part of the frame at a time, and copies each part into the
     * target's memory. A frame that changed all over is one part. On a surface the frame's list is
     * shown by Rasterizer's view instead.
     */
    protected function endFrame(): bool
    {
        $this->finishSecondTargets();
        $api = $this->api();
        $height = $this->geometry()->height;

        if (!is_null($this->screen)) {
            $this->screen->show($api->listOf($this->root, $height, $this->geometry()->scale));

            return true;
        }

        foreach (FrameParts::of($this->frame_changed_pixels, $this->frameRect(), $this->frame_uncut) as $part) {
            $image = $api->renderPart($this->root, $part);

            if (is_null($image)) {
                return false;
            }

            $api->drawCGImageIntoContext($this->ctx, $image, $part, $height, $this->frame_changed_pixels);
        }

        return true;
    }

    protected function pathBegin(): mixed
    {
        return $this->api()->newPath();
    }

    protected function pathMoveTo(mixed $builder, float $x, float $y): void
    {
        $builder->moveTo($x, $y);
    }

    protected function pathLineTo(mixed $builder, float $x, float $y): void
    {
        $builder->lineTo($x, $y);
    }

    protected function pathCubicTo(
        mixed $builder,
        float $x1,
        float $y1,
        float $x2,
        float $y2,
        float $x,
        float $y,
    ): void {
        $builder->cubicTo($x1, $y1, $x2, $y2, $x, $y);
    }

    protected function pathClose(mixed $builder): void
    {
        $builder->close();
    }

    protected function pathFinish(mixed $builder): mixed
    {
        return $builder;
    }

    /**
     * A gradient becomes a Rasterizer paint. A pattern stays itself: it is drawn through Core
     * Graphics over the shape it fills.
     */
    protected function buildSource(Source $source): mixed
    {
        $api = $this->api();

        if ($source instanceof LinearGradient) {
            return $api->linearGradientPaint($source->x0, $source->y0, $source->x1, $source->y1, $this->stops($source));
        }

        if ($source instanceof RadialGradient) {
            if (($source->fx != $source->cx || $source->fy != $source->cy) && !$this->logged_focal_point) {
                $this->logged_focal_point = true;
                $this->bridge->logFailure(
                    "Painter [{$this->name}] does not support off-center radial gradient focal points; centering at ({$source->cx}, {$source->cy}).",
                );
            }

            return $api->radialGradientPaint($source->cx, $source->cy, $source->radius, $this->stops($source));
        }

        if ($source instanceof ImagePattern) {
            return $source;
        }

        return $api->solidPaint(0x00000000);
    }

    protected function buildImage(Image $image): mixed
    {
        $memory = $image->memory();

        return $this->api()->createCGImageFromAddress($memory->address, $image->width(), $image->height(), $memory->pitch);
    }

    protected function glyphLibrary(): string
    {
        return 'mindbrix';
    }

    /**
     * A run set for Mindbrix is its text laid out as Rasterizer lays it out, a paragraph in a box of
     * its width, with its first line's baseline origin in the text box; a run given as an outline is filled as a path.
     */
    protected function buildGlyphRun(GlyphRun $run): mixed
    {
        if (is_null($run->library())) {
            return ['kind' => 'outline', 'path' => $this->resolvePath($run->outline())];
        }

        $results = ['kind' => 'none'];
        $text = $run->text();

        if ($run->count() > 0 && !is_null($text)) {
            $layout = $this->api()->textLayout(
                $text,
                $run->font(),
                $run->size(),
                $run instanceof SetParagraph ? [$run->width(), $run->align()] : null,
            );

            if (is_null($layout)) {
                $this->bridge->logFailure(
                    "Painter [{$this->name}] did not draw a glyph run: Core Text refused it in font [{$run->font()->file}].",
                );
            } else {
                $results = ['kind' => 'text', ...$layout];
            }
        }

        return $results;
    }

    /**
     * Covers the clip in pixels: a colour as a frame rectangle with no transform, a gradient over
     * the clip mapped back into user space, a pattern over the whole frame.
     */
    protected function drawPaint(mixed $source, BlendMode $blend): void
    {
        $api = $this->api();
        $geometry = $this->geometry();

        if ($source instanceof ImagePattern) {
            $this->emitFrameImage($this->patternOver($source, ['kind' => 'cover'], $this->currentTransform()), $blend);

            return;
        }

        if (is_int($source)) {
            $path = $api->rectPath(0.0, 0.0, (float) $geometry->width, (float) $geometry->height);
            $this->emit($path, Matrix::identity(), $api->solidPaint($source), 0.0, false, StrokeCap::BUTT, StrokeJoin::MITER, $blend, true);

            return;
        }

        $cover = $this->coverPath();

        if (!is_null($cover)) {
            $this->emit($cover, $this->currentTransform(), $this->toPaint($source), 0.0, false, StrokeCap::BUTT, StrokeJoin::MITER, $blend, true);
        }
    }

    protected function drawFillRect(
        float $x,
        float $y,
        float $width,
        float $height,
        mixed $source,
        BlendMode $blend,
    ): void {
        $this->fillWith($this->rectangle($x, $y, $width, $height), $this->currentTransform(), $source, FillRule::NON_ZERO, $blend, true);
    }

    protected function drawFill(mixed $path, mixed $source, FillRule $rule, BlendMode $blend): void
    {
        $this->fillWith($path, $this->currentTransform(), $source, $rule, $blend);
    }

    protected function drawStroke(mixed $path, mixed $stroke, mixed $source, BlendMode $blend): void
    {
        /** @var RasterizerPath $path */
        /** @var Stroke $stroke */
        if ($source instanceof ImagePattern) {
            $shape = ['kind' => 'stroke', 'path' => $path->cgPath($this->api()), 'stroke' => $stroke];
            $this->emitFrameImage($this->patternOver($source, $shape, $this->currentTransform()), $blend);

            return;
        }

        $draw_path = !empty($stroke->dashes)
            ? $path->path->dashedCopyWithPhaseLengths($stroke->dash_offset, $stroke->dashes)
            : $path->path;

        $this->emit($draw_path, $this->currentTransform(), $this->toPaint($source), $stroke->width, false, $stroke->cap, $stroke->join, $blend);
    }

    /**
     * Adds a Mindbrix run's text to the scene with its first baseline starting at $x, $y: the text
     * box is y up, so it is flipped there and moved by the line's origin in it. A colour is given to
     * the glyph draws Rasterizer added, with the blend mode and clip path; a gradient or pattern is
     * kept where the glyphs are, through a mask of them drawn alone.
     */
    protected function drawGlyphs(mixed $run, float $x, float $y, mixed $source, BlendMode $blend): void
    {
        if ($run['kind'] === 'text') {
            [$ox, $oy] = $run['origin'];
            $ctm = $this->currentTransform()
                ->multiply(new Matrix(1.0, 0.0, 0.0, -1.0, $x, $y))
                ->multiply(new Matrix(1.0, 0.0, 0.0, 1.0, -$ox, -$oy));

            if ($source instanceof RAPaint || $source instanceof ImagePattern) {
                $this->drawTextThroughMask($run['string'], $run['box'], $ctm, $source, $blend);
            } else {
                $this->drawTextIn($run['string'], $run['box'], $ctm, is_int($source) ? $source : 0x00000000, $blend);
            }
        } elseif ($run['kind'] === 'outline') {
            $ctm = $this->currentTransform()->multiply(new Matrix(1.0, 0.0, 0.0, 1.0, $x, $y));
            $this->fillWith($run['path'], $ctm, $source, FillRule::NON_ZERO, $blend);
        }
    }

    /**
     * The image as a rectangle painted with it, flipped within the rectangle so its first row is at
     * the top: Rasterizer's Core Graphics draw puts an image's first row at its bounds' highest y.
     */
    protected function drawImageNative(
        mixed $image,
        Rect $from,
        Rect $onto,
        float $opacity,
        ImageFilter $filter,
        BlendMode $blend,
    ): void {
        /** @var CGImage $image */
        $api = $this->api();
        $draw_img = $image;

        if (
            $from->x != 0.0
            || $from->y != 0.0
            || (int) $from->width !== $image->getWidth()
            || (int) $from->height !== $image->getHeight()
        ) {
            $draw_img = $api->cropImage($image, $from->x, $from->y, $from->width, $from->height);

            if (is_null($draw_img)) {
                return;
            }
        }

        if ($opacity < 1.0) {
            $draw_img = $api->withOpacity($draw_img, $opacity);

            if (is_null($draw_img)) {
                return;
            }
        }

        $w = (float) max(1, $draw_img->getWidth());
        $h = (float) max(1, $draw_img->getHeight());
        $placed = new Matrix($onto->width / $w, 0.0, 0.0, -$onto->height / $h, $onto->x, $onto->y + $onto->height);

        $this->emit(
            $api->rectPath(0.0, 0.0, $w, $h),
            $this->currentTransform()->multiply($placed),
            $api->imagePaint($draw_img),
            0.0,
            false,
            StrokeCap::BUTT,
            StrokeJoin::MITER,
            $blend,
        );
    }

    /**
     * The source over the mask's rectangle, kept where the mask is: a colour, or the source drawn by
     * Rasterizer (a gradient) or Core Graphics (a pattern) over the rectangle, with the mask applied
     * by `CGContext::clipToMask()` under the current transform.
     */
    protected function drawMask(mixed $mask, float $x, float $y, mixed $source, BlendMode $blend): void
    {
        /** @var CGImage $mask */
        $api = $this->api();
        $geometry = $this->geometry();
        $transform = $this->currentTransform();
        $mw = (float) $mask->getWidth();
        $mh = (float) $mask->getHeight();

        if ($source instanceof ImagePattern) {
            $rect = $this->rectangle($x, $y, $mw, $mh);
            $content = $this->patternOver(
                $source,
                ['kind' => 'fill', 'path' => $rect->cgPath($api), 'even_odd' => false],
                $transform,
            );
        } elseif ($source instanceof RAPaint) {
            $target = $api->newTarget($geometry->height);
            $api->addDraw(
                $target->scene,
                $api->rectPath($x, $y, $mw, $mh),
                $transform,
                $source,
                0.0,
                false,
                StrokeCap::BUTT,
                StrokeJoin::MITER,
                $api->noClip(),
                null,
                false,
                BlendMode::NORMAL,
            );
            $content = $api->renderTarget($geometry->width, $geometry->height, $target);
        } else {
            $content = $source;
        }

        if (is_null($content)) {
            return;
        }

        $placed = $transform->multiply(new Matrix(1.0, 0.0, 0.0, 1.0, $x, $y));
        $this->emitFrameImage($api->maskedImage($geometry->width, $geometry->height, $mask, $placed, $content), $blend);
    }

    protected function drawSave(): void
    {
        $this->pushDrawingState();
        $this->recordSecondTargetSave();
    }

    protected function drawRestore(): void
    {
        $this->restoreSecondTargetsForSave();
        $this->popDrawingState();
    }

    protected function drawTransform(Matrix $matrix): void
    {
        $this->concatDrawingTransform($matrix);
    }

    protected function drawClipRect(float $x, float $y, float $width, float $height): void
    {
        $this->pushDrawingClipRect($x, $y, $width, $height);
    }

    /**
     * Rasterizer takes one clip path per draw. When one is already in force, what follows is drawn
     * into a second target that is composited through it at the matching restore.
     */
    protected function drawClipPath(mixed $path, FillRule $rule): void
    {
        $paths = $this->currentClipPaths();

        if (!empty($paths)) {
            $outer = $paths[count($paths) - 1];
            $this->pushPathClipTarget($this->frameRect(), $outer, $outer['rule']);
        }

        $this->pushDrawingClipPath($path, $rule);
    }

    protected function drawBeginLayer(float $opacity, BlendMode $blend): void
    {
        $this->pushLayerDrawingState($opacity, $blend);
        $this->pushLayerTarget($this->frameRect(), $opacity, $blend);
    }

    /**
     * Composites the clip-path targets opened inside the layer and left open, then the layer.
     */
    protected function drawEndLayer(): void
    {
        while (!empty($this->second_targets) && $this->second_targets[count($this->second_targets) - 1]['kind'] === SecondTargetKind::PATH_CLIP) {
            $entry = array_pop($this->second_targets);
            $this->compositeSecondTarget(
                $entry['target'],
                $entry['bounds'],
                $entry['opacity'],
                $entry['blend'],
                $entry['clip_path'],
                $entry['clip_rule'],
            );
            $this->closeSecondTarget($entry['target']);
        }

        $this->popLayerTarget();
        $this->popLayerDrawingState();
    }

    protected function openSecondTarget(Rect $bounds): mixed
    {
        return $this->api()->newTarget($this->geometry()->height);
    }

    /**
     * Composites the target over everything drawn so far in the target below it (the frame when
     * there is none), through the clip path it was opened for, and makes that the parent's only
     * content. What the target holds was clipped by the clip rectangles as it was drawn.
     *
     * @param array{path: RasterizerPath, rule: FillRule, transform: Matrix}|null $clip_path
     */
    protected function compositeSecondTarget(
        mixed $target,
        Rect $bounds,
        float $opacity,
        BlendMode $blend,
        mixed $clip_path,
        ?FillRule $clip_rule,
    ): void {
        /** @var RasterizerTarget $target */
        $api = $this->api();
        $geometry = $this->geometry();
        $parent = $this->activeTarget();
        $layer = $api->renderTarget($geometry->width, $geometry->height, $target);
        $backdrop = $api->renderTarget($geometry->width, $geometry->height, $parent);

        if (is_null($layer) || is_null($backdrop)) {
            return;
        }

        $clip = is_null($clip_path) ? null : [
            'path' => $clip_path['path']->cgPath($api),
            'transform' => $clip_path['transform'],
            'even_odd' => $clip_rule === FillRule::EVEN_ODD,
        ];
        $composited = $api->composite($geometry->width, $geometry->height, $backdrop, $layer, $opacity, $blend, $clip);

        if (is_null($composited)) {
            return;
        }

        $fresh = $api->newTarget($geometry->height);
        $parent->list = $fresh->list;
        $parent->scene = $fresh->scene;
        $api->addDraw(
            $parent->scene,
            $api->rectPath(0.0, 0.0, (float) $geometry->width, (float) $geometry->height),
            $api->flip($geometry->height),
            $api->imagePaint($composited),
            0.0,
            false,
            StrokeCap::BUTT,
            StrokeJoin::MITER,
            $api->noClip(),
            null,
            false,
            BlendMode::NORMAL,
        );
    }

    protected function closeSecondTarget(mixed $target): void
    {
        // A target's Objective-C objects are released with it.
    }

    private function activeTarget(): RasterizerTarget
    {
        return $this->activeSecondTarget() ?? $this->root;
    }

    private function frameRect(): Rect
    {
        $geometry = $this->geometry();

        return new Rect(0.0, 0.0, (float) $geometry->width, (float) $geometry->height);
    }

    private function rectangle(float $x, float $y, float $width, float $height): RasterizerPath
    {
        $path = $this->api()->newPath();
        $path->moveTo($x, $y);
        $path->lineTo($x + $width, $y);
        $path->lineTo($x + $width, $y + $height);
        $path->lineTo($x, $y + $height);
        $path->close();

        return $path;
    }

    /**
     * @param bool $is_rectangle whether the path is a rectangle in its own space
     */
    private function fillWith(RasterizerPath $path, Matrix $ctm, mixed $source, FillRule $rule, BlendMode $blend, bool $is_rectangle = false): void
    {
        if ($source instanceof ImagePattern) {
            $shape = ['kind' => 'fill', 'path' => $path->cgPath($this->api()), 'even_odd' => $rule === FillRule::EVEN_ODD];
            $this->emitFrameImage($this->patternOver($source, $shape, $ctm), $blend);

            return;
        }

        $this->emit($path->path, $ctm, $this->toPaint($source), 0.0, $rule === FillRule::EVEN_ODD, StrokeCap::BUTT, StrokeJoin::MITER, $blend, $is_rectangle);
    }

    /**
     * Adds a draw to the active target under the current clips, or nothing when they leave nothing.
     *
     * @param bool $cuts_cleanly whether the path is a rectangle in its own space with a paint that
     *                           is the same wherever the rectangle is cut: a colour, a gradient, or
     *                           an image the size of the frame
     */
    private function emit(
        RAPath $path,
        Matrix $ctm,
        RAPaint $paint,
        float $width,
        bool $even_odd,
        StrokeCap $cap,
        StrokeJoin $join,
        BlendMode $blend,
        bool $cuts_cleanly = false,
    ): void {
        $clips = $this->clips();

        if (is_null($clips)) {
            return;
        }

        [$clip_rect, $clip_path, $clip_even_odd] = $clips;
        $this->api()->addDraw(
            $this->activeTarget()->scene,
            $path,
            $ctm,
            $paint,
            $width,
            $even_odd,
            $cap,
            $join,
            $clip_rect,
            $clip_path,
            $clip_even_odd,
            $blend,
        );

        // Rasterizer knows a path's bounds once the path is in a draw. Turned, sheared or behind a clip
        // path, a rectangle has slanted edges too.
        if ($this->drawsInParts() && !($cuts_cleanly && is_null($clip_path) && $ctm->xy == 0.0 && $ctm->yx == 0.0)) {
            $this->keepUncut($this->api()->boundsOf($path, $ctm, $width));
        }
    }

    /**
     * The text added to the active target in a colour under the current clips, or nothing when they
     * leave nothing.
     *
     * @param array{0: float, 1: float} $box the box the text is laid out in
     */
    private function drawTextIn(NSAttributedString $string, array $box, Matrix $ctm, int $argb, BlendMode $blend): void
    {
        $clips = $this->clips();

        if (is_null($clips)) {
            return;
        }

        [$clip_rect, $clip_path, $clip_even_odd] = $clips;
        $api = $this->api();
        $scene = $this->activeTarget()->scene;
        [$first, $count] = $api->addText($scene, $string, $box, $ctm, $clip_rect);
        $this->keepUncut($api->paintDraws($scene, $first, $count, $api->solidPaint($argb), $blend, $clip_path, $clip_even_odd, $this->drawsInParts()));
    }

    /**
     * Whether the draw being added goes into a picture of a part of the frame: the frame has changed
     * rectangles, and the draw goes into the frame itself. A layer and a clip path's target are
     * drawn whole, as pictures of the frame's size.
     */
    private function drawsInParts(): bool
    {
        return !empty($this->frame_changed_pixels) && $this->activeTarget() === $this->root;
    }

    /**
     * Keeps the bounds of a draw that no part of the frame may cut, as much of them as the clip
     * rectangles and the frame leave.
     *
     * @param Rect|null $bounds in the frame's pixels; null for a draw that draws nothing
     */
    private function keepUncut(?Rect $bounds): void
    {
        if (is_null($bounds) || !$this->drawsInParts()) {
            return;
        }

        $clip = $this->currentClipBounds($this->geometry());
        $x0 = max($bounds->x, $clip->x);
        $y0 = max($bounds->y, $clip->y);
        $x1 = min($bounds->x + $bounds->width, $clip->x + $clip->width);
        $y1 = min($bounds->y + $bounds->height, $clip->y + $clip->height);

        if ($x1 > $x0 && $y1 > $y0) {
            $this->frame_uncut[] = new Rect($x0, $y0, $x1 - $x0, $y1 - $y0);
        }
    }

    /**
     * The gradient or pattern over the clip, kept where the text's glyphs are: the glyphs are drawn
     * white alone into a frame-sized image, which masks the source as drawMask() masks one.
     *
     * @param array{0: float, 1: float} $box the box the text is laid out in
     */
    private function drawTextThroughMask(NSAttributedString $string, array $box, Matrix $ctm, RAPaint|ImagePattern $source, BlendMode $blend): void
    {
        $api = $this->api();
        $geometry = $this->geometry();
        $glyphs = $api->newTarget($geometry->height);
        [$first, $count] = $api->addText($glyphs->scene, $string, $box, $ctm, $api->noClip());
        $api->paintDraws($glyphs->scene, $first, $count, $api->solidPaint(0xFFFFFFFF), BlendMode::NORMAL, null, false);
        $mask = $api->renderTarget($geometry->width, $geometry->height, $glyphs);
        $content = $this->sourceOverClip($source);

        if (!is_null($mask) && !is_null($content)) {
            $this->emitFrameImage($api->maskedImage($geometry->width, $geometry->height, $mask, Matrix::identity(), $content), $blend);
        }
    }

    /**
     * A gradient or pattern drawn over the clip in user space, as a frame-sized image.
     */
    private function sourceOverClip(RAPaint|ImagePattern $source): ?CGImage
    {
        if ($source instanceof ImagePattern) {
            return $this->patternOver($source, ['kind' => 'cover'], $this->currentTransform());
        }

        $cover = $this->coverPath();

        if (is_null($cover)) {
            return null;
        }

        $api = $this->api();
        $geometry = $this->geometry();
        $target = $api->newTarget($geometry->height);
        $api->addDraw(
            $target->scene,
            $cover,
            $this->currentTransform(),
            $source,
            0.0,
            false,
            StrokeCap::BUTT,
            StrokeJoin::MITER,
            $api->noClip(),
            null,
            false,
            BlendMode::NORMAL,
        );

        return $api->renderTarget($geometry->width, $geometry->height, $target);
    }

    /**
     * A frame-sized image drawn upright over the frame: a frame rectangle under the flip, so the
     * image's first row lands at the top.
     */
    private function emitFrameImage(?CGImage $image, BlendMode $blend): void
    {
        if (is_null($image)) {
            return;
        }

        $api = $this->api();
        $geometry = $this->geometry();
        $this->emit(
            $api->rectPath(0.0, 0.0, (float) $geometry->width, (float) $geometry->height),
            $api->flip($geometry->height),
            $api->imagePaint($image),
            0.0,
            false,
            StrokeCap::BUTT,
            StrokeJoin::MITER,
            $blend,
            true,
        );
    }

    /**
     * The clip rectangle (or `CGRectNull`), the innermost clip path in pixels, and its rule; null
     * when the clips leave nothing to draw.
     *
     * @return array{0: NSRect, 1: ?RAPath, 2: bool}|null
     */
    private function clips(): ?array
    {
        $bounds = $this->trackedClipBounds();

        if ($bounds->width <= 0.0 || $bounds->height <= 0.0) {
            return null;
        }

        $api = $this->api();
        $clip_rect = $api->noClip();

        if (!empty($this->currentClipRects())) {
            $rects = $this->currentClipBounds($this->geometry());

            if ($rects->width <= 0.0 || $rects->height <= 0.0) {
                return null;
            }

            $clip_rect = new NSRect($rects->x, $rects->y, $rects->width, $rects->height);
        }

        $paths = $this->currentClipPaths();

        if (empty($paths)) {
            return [$clip_rect, null, false];
        }

        $innermost = $paths[count($paths) - 1];

        return [
            $clip_rect,
            $innermost['path']->mapped($innermost['transform'], $api),
            $innermost['rule'] === FillRule::EVEN_ODD,
        ];
    }

    /**
     * The pattern drawn by Core Graphics over the shape, as a frame-sized image. A REFLECT pattern
     * tiles the image mirrored four times; a PAD pattern extends its edges over the clip mapped
     * back into the pattern.
     *
     * @param array{kind: 'cover'}|array{kind: 'fill', path: \CGPath, even_odd: bool}|array{kind: 'stroke', path: \CGPath, stroke: Stroke} $shape
     */
    private function patternOver(ImagePattern $pattern, array $shape, Matrix $transform): ?CGImage
    {
        $api = $this->api();
        $image = $this->resolveImage($pattern->image);
        $inverse = $transform->multiply($pattern->matrix)->inverse();

        if (is_null($image) || is_null($inverse)) {
            return null;
        }

        $reflected = null;

        if ($pattern->spread === Spread::REFLECT) {
            if (!isset($this->reflected[$pattern->image])) {
                $tile = $api->reflectedTile($image);

                if (is_null($tile)) {
                    return null;
                }

                $this->reflected[$pattern->image] = $tile;
            }

            $reflected = $this->reflected[$pattern->image];
        }

        $geometry = $this->geometry();

        return $api->patternImage($geometry->width, $geometry->height, $transform, $shape, [
            'image' => $image,
            'width' => $pattern->image->width(),
            'height' => $pattern->image->height(),
            'matrix' => $pattern->matrix,
            'spread' => $pattern->spread,
            'filter' => $pattern->filter,
            'reflected' => $reflected,
            'pad' => $pattern->spread === Spread::PAD ? $this->mapRect($this->trackedClipBounds(), $inverse) : null,
        ]);
    }

    /**
     * The current clip bounds as a polygon in user space, for a fill that must cover the clip.
     */
    private function coverPath(): ?RAPath
    {
        $inverse = $this->currentTransform()->inverse();
        $bounds = $this->trackedClipBounds();

        if (is_null($inverse) || $bounds->width <= 0.0 || $bounds->height <= 0.0) {
            return null;
        }

        $x1 = $bounds->x + $bounds->width;
        $y1 = $bounds->y + $bounds->height;

        return $this->api()->polygonPath([
            $inverse->apply($bounds->x, $bounds->y),
            $inverse->apply($x1, $bounds->y),
            $inverse->apply($x1, $y1),
            $inverse->apply($bounds->x, $y1),
        ]);
    }

    private function toPaint(mixed $source): RAPaint
    {
        if ($source instanceof RAPaint) {
            return $source;
        }

        return $this->api()->solidPaint(is_int($source) ? $source : 0x00000000);
    }

    /**
     * @return list<array{offset: float, color: int}>
     */
    private function stops(LinearGradient|RadialGradient $gradient): array
    {
        return array_map(fn($s) => ['offset' => $s->offset, 'color' => $s->color], $gradient->stops);
    }
}
