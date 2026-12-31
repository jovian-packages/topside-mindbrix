<?php

namespace Jovian\Graphics\Mindbrix\Painting;

use CTFont;
use NSRect;
use RADraw;
use RAPath;
use CGPath;
use CFRange;
use CGImage;
use RAPaint;
use RAScene;
use CTFramesetter;
use NSTextAlignment;
use NSMutableParagraphStyle;
use NSAttributedString;
use Surface\Fonts\FontLoading;
use Surface\Contracts\Toolkits\UI\TextAlign;
use Surface\Contracts\Drawing\Commands\FontSource;
use CGContext;
use CGLineCap;
use RACapStyle;
use CGLineJoin;
use RABlendMode;
use RAJoinStyle;
use NSView;
use NSObject;
use RASceneList;
use CATransaction;
use CGBlendMode;
use CGColorSpace;
use ObjCDelegate;
use CGDataProvider;
use RasterizerView;
use CGBitmapContext;
use CGAffineTransform;
use CGInterpolationQuality;
use Surface\Painting\PaintingAPI;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Matrix;
use Surface\Contracts\Drawing\Commands\Spread;
use Surface\Contracts\Drawing\Commands\Stroke;
use Surface\Contracts\Drawing\Commands\FillRule;
use Surface\Contracts\Drawing\Commands\PathVerb;
use Surface\Contracts\Drawing\Commands\BlendMode;
use Surface\Contracts\Drawing\Commands\StrokeCap;
use Surface\Contracts\Drawing\Commands\StrokeJoin;
use Surface\Contracts\Drawing\Commands\ImageFilter;

/**
 * Holds every ext-mindbrix and ext-appkit call for MindbrixPainter.
 *
 * The two extensions know nothing of each other: ext-mindbrix takes Core Graphics structs as their
 * fields and Apple objects by address, so this class unpacks appkit's rects and transforms into
 * floats and hands over `pointer()`, holding the appkit object for the length of the call.
 *
 * Every image this class makes is in the frame's pixels, and reads the right way up when Core
 * Graphics draws it into a rectangle of its own size with no transform: Rasterizer's list output, a
 * pattern, a masked source and a composite alike. All are the size of the frame but the output of
 * renderPart(), which is the size of the part it was asked for.
 */
class MindbrixPaintingAPI extends PaintingAPI
{
    private ?CGColorSpace $srgb = null;

    /** The one view every list is drawn with, kept from one drawing to the next. */
    private ?RasterizerView $view = null;

    public function available(): bool
    {
        return PHP_OS_FAMILY === 'Darwin'
            && extension_loaded('mindbrix')
            && extension_loaded('appkit');
    }

    public function colorSpace(): CGColorSpace
    {
        if (is_null($this->srgb)) {
            $this->srgb = CGColorSpace::createWithName(kCGColorSpaceSRGB);
        }

        return $this->srgb;
    }

    /**
     * The frame's pixels, y down, to Core Graphics' own space for a frame of this height, y up. It is
     * also the scene list's transform, so Rasterizer draws in the frame's pixels.
     */
    public function flip(int $height): Matrix
    {
        return new Matrix(1.0, 0.0, 0.0, -1.0, 0.0, (float) $height);
    }

    /**
     * Rasterizer's own clip for "no clip" (`CGRectNull`): an empty rectangle is also read as no clip,
     * so an empty intersection is never passed.
     */
    public function noClip(): NSRect
    {
        return new NSRect(INF, INF, 0.0, 0.0);
    }

    public function createBitmapContext(int $address, int $width, int $height, int $pitch): ?CGBitmapContext
    {
        $info = kCGImageAlphaPremultipliedFirst | kCGBitmapByteOrder32Little;

        return CGBitmapContext::create($address, $width, $height, 8, $pitch, $this->colorSpace(), $info);
    }

    /**
     * The view Rasterizer draws a list with, at a size in pixels. Making a view costs as much as
     * drawing a small picture, so one is kept and given its size for each drawing. A view's layer is
     * drawn once: `setUseCG:` gives the view a fresh one of its size, marked to be drawn.
     */
    public function viewOf(int $width, int $height): RasterizerView
    {
        $frame = [0.0, 0.0, (float) $width, (float) $height];
        $this->view ??= RasterizerView::initWithFrame(...$frame);
        $this->asView($this->view)->setFrame(new NSRect(...$frame));
        $this->view->setUseCG(true);
        $this->asView($this->view)->layer()->setContentsScale(1.0);

        return $this->view;
    }

    /**
     * The Rasterizer view as appkit's NSView, for the calls Rasterizer leaves to AppKit. The view's
     * own object keeps holding it.
     */
    public function asView(RasterizerView $view): NSView
    {
        return NSView::fromPointer($view->pointer());
    }

    public function newTarget(int $height): RasterizerTarget
    {
        $list = RASceneList::init();
        $list->setClearColor(RAPaint::initWithGrayAlpha(0.0, 0.0));
        $list->setUseClips(true);
        $list->setCtm(...$this->transformFields($this->flip($height)));

        return new RasterizerTarget($list, RAScene::init());
    }

    /**
     * Closes the target's open scene into its list and renders the part of the list inside a
     * rectangle of the frame's pixels, as an image of that rectangle's size. The list's transform is
     * left as the part's: the frame's pixels, y down, to the part's own space, y up, with its lower
     * left corner at the origin. For the whole frame that is flip().
     *
     * @param Rect $part in whole pixels
     */
    public function renderPart(RasterizerTarget $target, Rect $part): ?CGImage
    {
        $target->list->setCtm(...$this->transformFields(
            new Matrix(1.0, 0.0, 0.0, -1.0, 0.0 - $part->x, $part->y + $part->height),
        ));

        return $this->renderTarget((int) $part->width, (int) $part->height, $target);
    }

    /**
     * Closes the target's open scene into its list, for Rasterizer's view on a surface to show. The
     * list's transform is left as the view's: the frame's pixels, y down, to the view's points, y up.
     * Rasterizer multiplies by the view's pixels per point itself.
     */
    public function listOf(RasterizerTarget $target, int $height, float $scale): RASceneList
    {
        $this->close($target);
        $target->list->setCtm(1.0 / $scale, 0.0, 0.0, -1.0 / $scale, 0.0, $height / $scale);

        return $target->list;
    }

    private function close(RasterizerTarget $target): void
    {
        if ($target->scene->count() > 0) {
            $target->list->addScene($target->scene);
            $target->scene = RAScene::init();
        }
    }

    /**
     * Closes the target's open scene into its list and renders the list.
     */
    public function renderTarget(int $width, int $height, RasterizerTarget $target): ?CGImage
    {
        $this->close($target);

        $list = $target->list;
        $delegate = new ObjCDelegate('RASceneListDelegate');
        $delegate->on('shouldRedrawAtTime:scale:width:height:', static fn(): bool => true);
        $delegate->on('getListAtTime:scale:width:height:', static fn(): NSObject => NSObject::fromPointer($list->pointer()));

        // Core Animation holds every layer a transaction touched until it is committed. A run loop commits
        // the one it opens by itself; a painting process has no run loop, so each drawing commits its own.
        CATransaction::begin();

        try {
            $view = $this->viewOf($width, $height);
            $view->setListDelegate($delegate->pointer());
            $ns_view = $this->asView($view);
            $ns_view->setNeedsDisplay(true);
            $ns_view->displayIfNeeded();
            $contents = $ns_view->layer()->contents();
            $view->setListDelegate(0);

            // The view is kept, and is not to keep a picture of the frame's size with it.
            $ns_view->layer()->setContents(null);
        } finally {
            CATransaction::commit();
        }

        return $contents instanceof CGImage ? $contents : null;
    }

    public function newPath(): RasterizerPath
    {
        return new RasterizerPath(RAPath::init());
    }

    public function rectPath(float $x, float $y, float $w, float $h): RAPath
    {
        return RAPath::initWithRect($x, $y, $w, $h);
    }

    /**
     * A closed polygon through the points.
     *
     * @param list<array{0: float, 1: float}> $points
     */
    public function polygonPath(array $points): RAPath
    {
        $path = RAPath::init();
        $path->moveToY($points[0][0], $points[0][1]);

        foreach (array_slice($points, 1) as [$x, $y]) {
            $path->lineToY($x, $y);
        }

        $path->close();

        return $path;
    }

    /**
     * @param list<PathVerb> $verbs
     * @param list<float> $points
     */
    public function mappedPath(array $verbs, array $points, Matrix $matrix): RAPath
    {
        $path = RAPath::init();
        $i = 0;

        foreach ($verbs as $verb) {
            if ($verb === PathVerb::MOVE) {
                [$x, $y] = $matrix->apply($points[$i], $points[$i + 1]);
                $path->moveToY($x, $y);
                $i += 2;
            } elseif ($verb === PathVerb::LINE) {
                [$x, $y] = $matrix->apply($points[$i], $points[$i + 1]);
                $path->lineToY($x, $y);
                $i += 2;
            } elseif ($verb === PathVerb::CUBIC) {
                [$x1, $y1] = $matrix->apply($points[$i], $points[$i + 1]);
                [$x2, $y2] = $matrix->apply($points[$i + 2], $points[$i + 3]);
                [$x, $y] = $matrix->apply($points[$i + 4], $points[$i + 5]);
                $path->cubicToY1X2Y2X3Y3($x1, $y1, $x2, $y2, $x, $y);
                $i += 6;
            } else {
                $path->close();
            }
        }

        return $path;
    }

    /**
     * @param list<PathVerb> $verbs
     * @param list<float> $points
     */
    public function cgPath(array $verbs, array $points): CGPath
    {
        $path = CGPath::createMutable();
        $i = 0;

        foreach ($verbs as $verb) {
            if ($verb === PathVerb::MOVE) {
                $path->moveToPoint(null, $points[$i], $points[$i + 1]);
                $i += 2;
            } elseif ($verb === PathVerb::LINE) {
                $path->addLineToPoint(null, $points[$i], $points[$i + 1]);
                $i += 2;
            } elseif ($verb === PathVerb::CUBIC) {
                $path->addCurveToPoint(
                    null,
                    $points[$i],
                    $points[$i + 1],
                    $points[$i + 2],
                    $points[$i + 3],
                    $points[$i + 4],
                    $points[$i + 5],
                );
                $i += 6;
            } else {
                $path->closeSubpath();
            }
        }

        return $path;
    }

    public function solidPaint(int $argb): RAPaint
    {
        return RAPaint::initWithRedGreenBlueAlpha(
            (($argb >> 16) & 0xFF) / 255.0,
            (($argb >> 8) & 0xFF) / 255.0,
            ($argb & 0xFF) / 255.0,
            (($argb >> 24) & 0xFF) / 255.0,
        );
    }

    /**
     * @param list<array{offset: float, color: int}> $stops
     */
    public function linearGradientPaint(float $x0, float $y0, float $x1, float $y1, array $stops): RAPaint
    {
        [$colors, $locations] = $this->stops($stops);

        return RAPaint::initLinearLocationsStartEnd($colors, $locations, $x0, $y0, $x1, $y1);
    }

    /**
     * @param list<array{offset: float, color: int}> $stops
     */
    public function radialGradientPaint(float $cx, float $cy, float $radius, array $stops): RAPaint
    {
        [$colors, $locations] = $this->stops($stops);

        return RAPaint::initRadialLocationsCenterRadius($colors, $locations, $cx, $cy, $radius);
    }

    public function createCGImageFromAddress(int $address, int $width, int $height, int $pitch): ?CGImage
    {
        $provider = CGDataProvider::createDirect($address, $pitch * $height);

        if (is_null($provider)) {
            return null;
        }

        $info = kCGImageAlphaPremultipliedFirst | kCGBitmapByteOrder32Little;

        return CGImage::create(
            $width,
            $height,
            8,
            32,
            $pitch,
            $this->colorSpace(),
            $info,
            $provider,
            null,
            true,
            kCGRenderingIntentDefault,
        );
    }

    public function cropImage(CGImage $image, float $x, float $y, float $w, float $h): ?CGImage
    {
        return CGImage::createWithImageInRect($image, new NSRect($x, $y, $w, $h));
    }

    /**
     * Rasterizer copies the image's pixels, so the image only has to live for the call.
     */
    public function imagePaint(CGImage $image): RAPaint
    {
        return RAPaint::initWithCGImage($image->pointer());
    }

    /**
     * A matrix as the six fields of a CGAffineTransform, in a, b, c, d, tx, ty order.
     *
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}
     */
    public function transformFields(Matrix $matrix): array
    {
        return [$matrix->xx, $matrix->yx, $matrix->xy, $matrix->yy, $matrix->x0, $matrix->y0];
    }

    public function makeTransform(Matrix $matrix): CGAffineTransform
    {
        return new CGAffineTransform(...$this->transformFields($matrix));
    }

    public function blendMode(BlendMode $blend): RABlendMode
    {
        return match ($blend) {
            BlendMode::MULTIPLY => RABlendMode::MULTIPLY,
            BlendMode::SCREEN => RABlendMode::SCREEN,
            BlendMode::OVERLAY => RABlendMode::OVERLAY,
            BlendMode::DARKEN => RABlendMode::DARKEN,
            BlendMode::LIGHTEN => RABlendMode::LIGHTEN,
            BlendMode::COLOR_DODGE => RABlendMode::COLOR_DODGE,
            BlendMode::COLOR_BURN => RABlendMode::COLOR_BURN,
            BlendMode::HARD_LIGHT => RABlendMode::HARD_LIGHT,
            BlendMode::SOFT_LIGHT => RABlendMode::SOFT_LIGHT,
            BlendMode::DIFFERENCE => RABlendMode::DIFFERENCE,
            BlendMode::EXCLUSION => RABlendMode::EXCLUSION,
            default => RABlendMode::NORMAL,
        };
    }

    public function addDraw(
        RAScene $scene,
        RAPath $path,
        Matrix $ctm,
        RAPaint $paint,
        float $width,
        bool $even_odd,
        StrokeCap $cap,
        StrokeJoin $join,
        NSRect $clip,
        ?RAPath $clip_path,
        bool $clip_even_odd,
        BlendMode $blend,
    ): void {
        $draw = RADraw::initWithPathCtmColor($path, ...[...$this->transformFields($ctm), $paint]);
        $draw->setWidth($width);
        $draw->setEvenOdd($even_odd);
        $draw->setCapStyle(match ($cap) {
            StrokeCap::BUTT => RACapStyle::BUTT,
            StrokeCap::ROUND => RACapStyle::ROUND,
            StrokeCap::SQUARE => RACapStyle::SQUARE,
        });
        $draw->setJoinStyle(match ($join) {
            StrokeJoin::MITER => RAJoinStyle::MITER,
            StrokeJoin::ROUND => RAJoinStyle::ROUND,
            StrokeJoin::BEVEL => RAJoinStyle::BEVEL,
        });
        $draw->setClip($clip->x, $clip->y, $clip->width, $clip->height);
        $draw->setClipPath($clip_path);
        $draw->setClipEvenOdd($clip_even_odd);
        $draw->setBlendMode($this->blendMode($blend));
        $scene->addDraw($draw);
    }

    /**
     * The rectangle Rasterizer lays a run's text out in, at the origin with y up: wide enough that a
     * run's one line never wraps, tall enough that it is always set.
     *
     * @return array{0: float, 1: float}
     */
    public function textBox(): array
    {
        return [16384.0, 16384.0];
    }

    /**
     * The UTF-8 $text in the face $font names at $size, as the attributed string Rasterizer lays out,
     * the box it is laid out in and the first line's baseline origin in that box as Core Text sets it
     * there (Rasterizer sets it in the same box, so its glyphs land at the same origin); null when the
     * face does not open in Core Text's font loading driver or Core Text sets no line.
     *
     * A paragraph, with $paragraph its width and alignment, is laid out in a box that wide, so Core
     * Text breaks it into lines there and sets each across the box as its paragraph style says; its
     * origin across is the box's left edge, where each line's alignment is measured from.
     *
     * @param array{0: float, 1: TextAlign}|null $paragraph
     * @return array{string: NSAttributedString, box: array{0: float, 1: float}, origin: array{0: float, 1: float}}|null
     */
    public function textLayout(string $text, FontSource $font, float $size, ?array $paragraph = null): ?array
    {
        $results = null;
        $loaded = FontLoading::driver('coretext')?->load($font);
        $ct_font = is_null($loaded) ? null : CTFont::createWithFontDescriptor($loaded->native(), $size, null);

        if (!is_null($ct_font)) {
            $attributes = [NSFontAttributeName => $ct_font];
            [$width, $height] = $this->textBox();

            if (!is_null($paragraph)) {
                $style = NSMutableParagraphStyle::init();
                $style->setAlignment(match ($paragraph[1]) {
                    TextAlign::LEFT => NSTextAlignment::LEFT,
                    TextAlign::CENTER => NSTextAlignment::CENTER,
                    TextAlign::RIGHT => NSTextAlignment::RIGHT,
                });
                $attributes[NSParagraphStyleAttributeName] = $style;
                $width = $paragraph[0];
            }

            $string = NSAttributedString::initWithStringAttributes($text, $attributes);
            $box = CGPath::createMutable();
            $box->moveToPoint(null, 0.0, 0.0);
            $box->addLineToPoint(null, $width, 0.0);
            $box->addLineToPoint(null, $width, $height);
            $box->addLineToPoint(null, 0.0, $height);
            $box->closeSubpath();
            $frame = CTFramesetter::createWithAttributedString($string)?->createFrame(new CFRange(0, 0), $box, null);
            $origins = [];
            $frame?->getLineOrigins(new CFRange(0, 1), $origins);

            if (!empty($origins)) {
                $results = [
                    'string' => $string,
                    'box' => [$width, $height],
                    'origin' => [is_null($paragraph) ? $origins[0]->x : 0.0, $origins[0]->y],
                ];
            }
        }

        return $results;
    }

    /**
     * Adds the text laid out in $box to the scene, a draw for each glyph under $ctm (the text box to
     * the frame's pixels) inside $clip, and answers the first draw it added and how many.
     *
     * @param array{0: float, 1: float} $box
     * @return array{0: int, 1: int}
     */
    public function addText(RAScene $scene, NSAttributedString $string, array $box, Matrix $ctm, NSRect $clip): array
    {
        $first = $scene->count();
        [$width, $height] = $box;
        $scene->addTextInRectCtmClip(
            $string->pointer(),
            ...[0.0, 0.0, $width, $height, ...$this->transformFields($ctm), $clip->x, $clip->y, $clip->width, $clip->height],
        );

        return [$first, $scene->count() - $first];
    }

    /**
     * Gives the scene's draws from $first, $count of them, the paint, blend mode and clip path:
     * Rasterizer takes a run's colour only from its attributed string, and gives its glyphs normal
     * blending and no clip path.
     *
     * @param bool $measure whether the bounds of those draws are wanted
     * @return Rect|null the bounds of all of them in the frame's pixels, when they were wanted and
     *                   the draws draw anything
     */
    public function paintDraws(
        RAScene $scene,
        int $first,
        int $count,
        RAPaint $paint,
        BlendMode $blend,
        ?RAPath $clip_path,
        bool $clip_even_odd,
        bool $measure = false,
    ): ?Rect {
        $mode = $this->blendMode($blend);
        [$x0, $y0, $x1, $y1] = [INF, INF, -INF, -INF];
        $scene->updateDrawsInRangeUsingBlock(
            $first,
            $count,
            static function (int $index, RADraw $draw) use ($paint, $mode, $clip_path, $clip_even_odd, $measure, &$x0, &$y0, &$x1, &$y1): bool {
                $draw->setColor($paint);
                $draw->setBlendMode($mode);
                $draw->setClipPath($clip_path);
                $draw->setClipEvenOdd($clip_even_odd);

                if ($measure) {
                    // There is a draw for every letter, so the corners are taken through its transform
                    // here, with nothing made for each.
                    [$x, $y, $w, $h] = $draw->path()->bounds();

                    if (is_finite($w) && is_finite($h)) {
                        [$a, $b, $c, $d, $tx, $ty] = $draw->ctm();
                        $ax = $a * $x + $tx;
                        $bx = $a * ($x + $w) + $tx;
                        $cx = $c * $y;
                        $dx = $c * ($y + $h);
                        $ay = $d * $y + $ty;
                        $by = $d * ($y + $h) + $ty;
                        $cy = $b * $x;
                        $dy = $b * ($x + $w);
                        $x0 = min($x0, min($ax, $bx) + min($cx, $dx));
                        $x1 = max($x1, max($ax, $bx) + max($cx, $dx));
                        $y0 = min($y0, min($ay, $by) + min($cy, $dy));
                        $y1 = max($y1, max($ay, $by) + max($cy, $dy));
                    }
                }

                return true;
            },
        );

        return $x1 > $x0 && $y1 > $y0 ? new Rect($x0, $y0, $x1 - $x0, $y1 - $y0) : null;
    }

    /**
     * The bounds of a path under a transform to the frame's pixels, with what a stroke adds around
     * it. Rasterizer works a path's bounds out when the path is put in a draw, so this is asked of a
     * path that is in one. Null for a path that holds nothing.
     *
     * @param float $width as a draw's: 0 fills, above 0 strokes that wide in the path's own space,
     *                     below 0 that wide in pixels
     */
    public function boundsOf(RAPath $path, Matrix $ctm, float $width): ?Rect
    {
        [$x, $y, $w, $h] = $path->bounds();

        if (!is_finite($x) || !is_finite($y) || !is_finite($w) || !is_finite($h)) {
            return null;
        }

        $xs = [];
        $ys = [];

        foreach ([[$x, $y], [$x + $w, $y], [$x, $y + $h], [$x + $w, $y + $h]] as [$px, $py]) {
            $xs[] = $ctm->xx * $px + $ctm->xy * $py + $ctm->x0;
            $ys[] = $ctm->yx * $px + $ctm->yy * $py + $ctm->y0;
        }

        // A stroke reaches half its width beyond the path, and a mitred corner up to ten times that.
        $scale = max(abs($ctm->xx) + abs($ctm->xy), abs($ctm->yx) + abs($ctm->yy));
        $spread = $width == 0.0 ? 0.0 : 5.0 * ($width > 0.0 ? $width * $scale : 0.0 - $width) + 1.0;

        return new Rect(
            min($xs) - $spread,
            min($ys) - $spread,
            max($xs) - min($xs) + 2.0 * $spread,
            max($ys) - min($ys) + 2.0 * $spread,
        );
    }

    /**
     * Copies the image of a part of the frame into the target memory where the part is, only inside
     * the changed rectangles when there are any. What a part holds outside them was not drawn.
     *
     * @param Rect $part the part the image is of, in whole pixels, y down
     * @param int $height the frame's
     * @param list<Rect> $changed_pixels
     */
    public function drawCGImageIntoContext(
        CGBitmapContext $ctx,
        CGImage $image,
        Rect $part,
        int $height,
        array $changed_pixels,
    ): void {
        $ctx->saveGState();

        if (!empty($changed_pixels)) {
            $rects = [];

            foreach ($changed_pixels as $rect) {
                $cg_y = (float) $height - $rect->y - $rect->height;
                $rects[] = new NSRect($rect->x, $cg_y, $rect->width, $rect->height);
            }

            $ctx->clipToRects($rects, count($rects));
        }

        $ctx->setBlendMode(CGBlendMode::COPY);
        $ctx->drawImage(new NSRect($part->x, (float) $height - $part->y - $part->height, $part->width, $part->height), $image);
        $ctx->flush();
        $ctx->restoreGState();
    }

    /**
     * An image at the given opacity, through Core Graphics with exact premultiplied alpha.
     */
    public function withOpacity(CGImage $image, float $opacity): ?CGImage
    {
        $w = $image->getWidth();
        $h = $image->getHeight();
        $ctx = $this->createBitmapContext(0, $w, $h, $w * 4);

        if (is_null($ctx)) {
            return null;
        }

        $full = new NSRect(0.0, 0.0, (float) $w, (float) $h);
        $ctx->clearRect($full);
        $ctx->setAlpha($opacity);
        $ctx->drawImage($full, $image);
        $ctx->flush();

        return $ctx->createImage();
    }

    /**
     * The layer drawn over the backdrop with its opacity and blend mode, kept inside the clip path
     * when there is one (in user space under its transform, which includes the frame's base).
     *
     * @param array{path: CGPath, transform: Matrix, even_odd: bool}|null $clip
     */
    public function composite(
        int $width,
        int $height,
        CGImage $backdrop,
        CGImage $layer,
        float $opacity,
        BlendMode $blend,
        ?array $clip,
    ): ?CGImage {
        $ctx = $this->createBitmapContext(0, $width, $height, $width * 4);

        if (is_null($ctx)) {
            return null;
        }

        $full = new NSRect(0.0, 0.0, (float) $width, (float) $height);
        $ctx->clearRect($full);
        $ctx->setBlendMode(CGBlendMode::COPY);
        $ctx->drawImage($full, $backdrop);
        $ctx->saveGState();

        if (!is_null($clip)) {
            $to_user = $this->flip($height)->multiply($clip['transform']);
            $ctx->concatCTM($this->makeTransform($to_user));
            $ctx->addPath($clip['path']);
            $clip['even_odd'] ? $ctx->eoClip() : $ctx->clip();
            $back = $to_user->inverse();

            if (!is_null($back)) {
                $ctx->concatCTM($this->makeTransform($back));
            }
        }

        $ctx->setBlendMode($this->cgBlendMode($blend));
        $ctx->setAlpha($opacity);
        $ctx->drawImage($full, $layer);
        $ctx->restoreGState();
        $ctx->flush();

        return $ctx->createImage();
    }

    /**
     * The source kept where the mask is: the mask image is placed by $placed (its pixels to the
     * frame's pixels, y down), and the source is a colour or a frame-sized image.
     */
    public function maskedImage(
        int $width,
        int $height,
        CGImage $mask,
        Matrix $placed,
        int|CGImage $source,
    ): ?CGImage {
        $ctx = $this->createBitmapContext(0, $width, $height, $width * 4);

        if (is_null($ctx)) {
            return null;
        }

        $full = new NSRect(0.0, 0.0, (float) $width, (float) $height);
        $mw = (float) $mask->getWidth();
        $mh = (float) $mask->getHeight();
        $ctx->clearRect($full);
        $ctx->saveGState();

        // The mask's first row at the top of its rectangle: Core Graphics puts it at the rectangle's
        // highest y, so the rectangle is flipped within itself.
        $to_mask = $this->flip($height)->multiply($placed)->multiply(new Matrix(1.0, 0.0, 0.0, -1.0, 0.0, $mh));
        $ctx->concatCTM($this->makeTransform($to_mask));
        $ctx->clipToMask(new NSRect(0.0, 0.0, $mw, $mh), $mask);
        $back = $to_mask->inverse();

        if (!is_null($back)) {
            $ctx->concatCTM($this->makeTransform($back));
        }

        if (is_int($source)) {
            $this->setFillColor($ctx, $source);
            $ctx->fillRect($full);
        } else {
            $ctx->drawImage($full, $source);
        }

        $ctx->restoreGState();
        $ctx->flush();

        return $ctx->createImage();
    }

    /**
     * A pattern drawn over the frame through Core Graphics, inside the shape: the whole frame, a
     * fill of a path, or a stroke of one. $transform maps user space to the frame's pixels.
     *
     * @param array{kind: 'cover'}|array{kind: 'fill', path: CGPath, even_odd: bool}|array{kind: 'stroke', path: CGPath, stroke: Stroke} $shape
     * @param array{image: CGImage, width: int, height: int, matrix: Matrix, spread: Spread, filter: ImageFilter, reflected: ?CGImage, pad: ?Rect} $pattern
     */
    public function patternImage(int $width, int $height, Matrix $transform, array $shape, array $pattern): ?CGImage
    {
        $ctx = $this->createBitmapContext(0, $width, $height, $width * 4);

        if (is_null($ctx)) {
            return null;
        }

        $ctx->clearRect(new NSRect(0.0, 0.0, (float) $width, (float) $height));
        $ctx->saveGState();
        $ctx->concatCTM($this->makeTransform($this->flip($height)->multiply($transform)));

        if ($shape['kind'] === 'fill') {
            $ctx->addPath($shape['path']);
            $shape['even_odd'] ? $ctx->eoClip() : $ctx->clip();
        } elseif ($shape['kind'] === 'stroke') {
            $this->setStrokeOptions($ctx, $shape['stroke']);
            $ctx->addPath($shape['path']);
            $ctx->replacePathWithStrokedPath();
            $ctx->clip();
        }

        $ctx->setInterpolationQuality(
            $pattern['filter'] === ImageFilter::NEAREST ? CGInterpolationQuality::NONE : CGInterpolationQuality::HIGH,
        );
        $ctx->concatCTM($this->makeTransform($pattern['matrix']));
        $iw = (float) $pattern['width'];
        $ih = (float) $pattern['height'];

        if ($pattern['spread'] === Spread::REPEAT) {
            $this->drawTiledUpright($ctx, $pattern['image'], $iw, $ih);
        } elseif ($pattern['spread'] === Spread::REFLECT && !is_null($pattern['reflected'])) {
            $this->drawTiledUpright($ctx, $pattern['reflected'], 2.0 * $iw, 2.0 * $ih);
        } else {
            $this->drawPadded($ctx, $pattern['image'], $iw, $ih, $pattern['pad']);
        }

        $ctx->restoreGState();
        $ctx->flush();

        return $ctx->createImage();
    }

    /**
     * The image four times in a tile twice its size, mirrored across each axis: a REFLECT pattern is
     * this tile repeated.
     */
    public function reflectedTile(CGImage $image): ?CGImage
    {
        $iw = $image->getWidth();
        $ih = $image->getHeight();
        $ctx = $this->createBitmapContext(0, 2 * $iw, 2 * $ih, 2 * $iw * 4);

        if (is_null($ctx)) {
            return null;
        }

        $w = (float) $iw;
        $h = (float) $ih;
        $ctx->clearRect(new NSRect(0.0, 0.0, 2.0 * $w, 2.0 * $h));
        $ctx->setInterpolationQuality(CGInterpolationQuality::NONE);
        $quarters = [
            new Matrix(1.0, 0.0, 0.0, 1.0, 0.0, 0.0),
            new Matrix(-1.0, 0.0, 0.0, 1.0, 2.0 * $w, 0.0),
            new Matrix(1.0, 0.0, 0.0, -1.0, 0.0, 2.0 * $h),
            new Matrix(-1.0, 0.0, 0.0, -1.0, 2.0 * $w, 2.0 * $h),
        ];

        foreach ($quarters as $mirror) {
            $ctx->saveGState();
            $ctx->concatCTM($this->makeTransform($this->flip(2 * $ih)->multiply($mirror)));
            $this->drawUpright($ctx, $image, new Rect(0.0, 0.0, $w, $h));
            $ctx->restoreGState();
        }

        $ctx->flush();

        return $ctx->createImage();
    }

    /**
     * Draws an image into a rectangle of a y-down space with its first row at the rectangle's top.
     */
    private function drawUpright(CGContext $ctx, CGImage $image, Rect $rect): void
    {
        $ctx->saveGState();
        $ctx->translateCTM(0.0, $rect->y * 2.0 + $rect->height);
        $ctx->scaleCTM(1.0, -1.0);
        $ctx->drawImage(new NSRect($rect->x, $rect->y, $rect->width, $rect->height), $image);
        $ctx->restoreGState();
    }

    /**
     * Tiles an image over the clip of a y-down space, each tile's first row at its top.
     */
    private function drawTiledUpright(CGContext $ctx, CGImage $image, float $w, float $h): void
    {
        $ctx->saveGState();
        $ctx->concatCTM(new CGAffineTransform(1.0, 0.0, 0.0, -1.0, 0.0, $h));
        $ctx->drawTiledImage(new NSRect(0.0, 0.0, $w, $h), $image);
        $ctx->restoreGState();
    }

    /**
     * The image once at the origin, with its edge rows, edge columns and corner pixels stretched out
     * to the edges of $pad, the box the pattern must cover in its own pixels.
     */
    private function drawPadded(CGContext $ctx, CGImage $image, float $iw, float $ih, ?Rect $pad): void
    {
        $this->drawUpright($ctx, $image, new Rect(0.0, 0.0, $iw, $ih));

        if (is_null($pad)) {
            return;
        }

        $left = min(0.0, floor($pad->x));
        $top = min(0.0, floor($pad->y));
        $right = max($iw, ceil($pad->x + $pad->width));
        $bottom = max($ih, ceil($pad->y + $pad->height));

        // [source x, y, w, h in the image] => [destination x, y, w, h in pattern space]
        $pieces = [
            [[0.0, 0.0, 1.0, $ih], [$left, 0.0, -$left, $ih]],
            [[$iw - 1.0, 0.0, 1.0, $ih], [$iw, 0.0, $right - $iw, $ih]],
            [[0.0, 0.0, $iw, 1.0], [0.0, $top, $iw, -$top]],
            [[0.0, $ih - 1.0, $iw, 1.0], [0.0, $ih, $iw, $bottom - $ih]],
            [[0.0, 0.0, 1.0, 1.0], [$left, $top, -$left, -$top]],
            [[$iw - 1.0, 0.0, 1.0, 1.0], [$iw, $top, $right - $iw, -$top]],
            [[0.0, $ih - 1.0, 1.0, 1.0], [$left, $ih, -$left, $bottom - $ih]],
            [[$iw - 1.0, $ih - 1.0, 1.0, 1.0], [$iw, $ih, $right - $iw, $bottom - $ih]],
        ];

        foreach ($pieces as [$from, $onto]) {
            if ($onto[2] <= 0.0 || $onto[3] <= 0.0) {
                continue;
            }

            $piece = $this->cropImage($image, ...$from);

            if (!is_null($piece)) {
                $this->drawUpright($ctx, $piece, new Rect(...$onto));
            }
        }
    }

    private function setStrokeOptions(CGContext $ctx, Stroke $stroke): void
    {
        $ctx->setLineWidth($stroke->width);
        $ctx->setLineCap(match ($stroke->cap) {
            StrokeCap::BUTT => CGLineCap::BUTT,
            StrokeCap::ROUND => CGLineCap::ROUND,
            StrokeCap::SQUARE => CGLineCap::SQUARE,
        });
        $ctx->setLineJoin(match ($stroke->join) {
            StrokeJoin::MITER => CGLineJoin::MITER,
            StrokeJoin::ROUND => CGLineJoin::ROUND,
            StrokeJoin::BEVEL => CGLineJoin::BEVEL,
        });
        $ctx->setMiterLimit($stroke->miter_limit);
        $ctx->setLineDash($stroke->dash_offset, $stroke->dashes, count($stroke->dashes));
    }

    private function setFillColor(CGContext $ctx, int $argb): void
    {
        $ctx->setRGBFillColor(
            (($argb >> 16) & 0xFF) / 255.0,
            (($argb >> 8) & 0xFF) / 255.0,
            ($argb & 0xFF) / 255.0,
            (($argb >> 24) & 0xFF) / 255.0,
        );
    }

    private function cgBlendMode(BlendMode $blend): CGBlendMode
    {
        return match ($blend) {
            BlendMode::MULTIPLY => CGBlendMode::MULTIPLY,
            BlendMode::SCREEN => CGBlendMode::SCREEN,
            BlendMode::OVERLAY => CGBlendMode::OVERLAY,
            BlendMode::DARKEN => CGBlendMode::DARKEN,
            BlendMode::LIGHTEN => CGBlendMode::LIGHTEN,
            BlendMode::COLOR_DODGE => CGBlendMode::COLOR_DODGE,
            BlendMode::COLOR_BURN => CGBlendMode::COLOR_BURN,
            BlendMode::HARD_LIGHT => CGBlendMode::HARD_LIGHT,
            BlendMode::SOFT_LIGHT => CGBlendMode::SOFT_LIGHT,
            BlendMode::DIFFERENCE => CGBlendMode::DIFFERENCE,
            BlendMode::EXCLUSION => CGBlendMode::EXCLUSION,
            default => CGBlendMode::NORMAL,
        };
    }

    /**
     * @param list<array{offset: float, color: int}> $stops
     * @return array{0: list<RAPaint>, 1: list<float>}
     */
    private function stops(array $stops): array
    {
        $colors = [];
        $locations = [];

        foreach ($stops as $stop) {
            $colors[] = $this->solidPaint($stop['color']);
            $locations[] = $stop['offset'];
        }

        return [$colors, $locations];
    }
}
