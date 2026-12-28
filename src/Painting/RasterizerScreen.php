<?php

namespace Jovian\Graphics\Mindbrix\Painting;

use NSRect;
use NSView;
use NSObject;
use RASceneList;
use ObjCDelegate;
use RasterizerView;

/**
 * Rasterizer's own view, in its Metal mode, placed in a host's view and showing the list it was last
 * given.
 *
 * The view draws as the library has it draw: its display link asks at each refresh of the display
 * whether a frame is due, and the view then asks for the list and has the GPU draw all of it. The
 * view also draws its list again by itself when its size changes.
 *
 * A list is due from when it is given until the view has asked for it. Rasterizer's layer draws
 * nothing, and asks for no list, at a refresh that finds two of its frames still with the GPU, as
 * happens while a window is new: the list is then still due at the next refresh.
 *
 * The view's layer is its own (`RasterizerLayer`), and AppKit keeps a view's layer only in that
 * view, so it is the view that goes into the host and not its layer.
 */
final class RasterizerScreen
{
    private RasterizerView $rasterizer;

    private NSView $view;

    private ObjCDelegate $delegate;

    private RASceneList $list;

    private bool $due = false;

    public function __construct(private NSView $host)
    {
        $bounds = $host->bounds();
        $this->rasterizer = RasterizerView::initWithFrame(0.0, 0.0, $bounds->width, $bounds->height);
        $this->view = NSView::fromPointer($this->rasterizer->pointer());
        $this->list = RASceneList::init();
        $shown = &$this->list;
        $due = &$this->due;
        $this->delegate = new ObjCDelegate('RASceneListDelegate');
        $this->delegate->on('shouldRedrawAtTime:scale:width:height:', static function () use (&$due): bool {
            return $due;
        });
        $this->delegate->on('getListAtTime:scale:width:height:', static function () use (&$shown, &$due): NSObject {
            $due = false;

            return NSObject::fromPointer($shown->pointer());
        });
        $this->rasterizer->setListDelegate($this->delegate->pointer());
        $host->addSubview($this->view);
    }

    public function isIn(int $host): bool
    {
        return $this->host->pointer() === $host;
    }

    /**
     * Gives the view the whole of its host, at the host's pixels per point.
     */
    public function fit(float $scale): void
    {
        $bounds = $this->host->bounds();
        $this->view->setFrame(new NSRect(0.0, 0.0, $bounds->width, $bounds->height));
        $this->view->layer()->setContentsScale($scale);
    }

    /**
     * Shows a list from the display's next refresh on. Its transform is to take it to the view's
     * points, y up.
     */
    public function show(RASceneList $list): void
    {
        $this->list = $list;
        $this->due = true;
    }

    /**
     * Takes the view out of its host. It asks for no list after that.
     */
    public function remove(): void
    {
        $this->rasterizer->setListDelegate(0);
        $this->view->removeFromSuperview();
    }
}
