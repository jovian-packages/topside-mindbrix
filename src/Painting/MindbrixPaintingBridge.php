<?php

namespace Jovian\Graphics\Mindbrix\Painting;

use Surface\Fonts\FontsServiceProvider;
use Jovian\Graphics\Mindbrix\Providers\MindbrixServiceProvider;
use Surface\Painting\PaintingLibraryConnectionBridge;
use Jovian\UIToolkits\Appkit\Providers\AppkitServiceProvider;
use Surface\Contracts\Painting\Painter as PainterContract;

class MindbrixPaintingBridge extends PaintingLibraryConnectionBridge
{
    public function bringOnline(): bool
    {
        /** @var MindbrixPaintingAPI $api */
        $api = $this->api;

        if (!$api->available()) {
            $this->logFailure('Mindbrix painting library is not available on this platform.');

            return false;
        }

        if ($this->occupied()) {
            return true;
        }

        return $this->occupy(true);
    }

    public function takeOffline(): bool
    {
        if (!$this->occupied()) {
            return true;
        }

        if ($this->paintersPrepared()) {
            $this->logFailure('Mindbrix painting library refused to go offline: a painter still holds a target.');

            return false;
        }

        $this->occupy(false);

        return true;
    }

    public function leavesMainThread(): bool
    {
        return false;
    }

    /**
     * A Mindbrix painter opens the font of each run it draws through Core Text's font loading
     * driver, which the AppKit package's provider adds to the Fonts component's manager; this
     * package's provider adds Mindbrix's text setting driver, which opens the app's fonts as the
     * bridge comes online.
     */
    public static function paintingSideProviders(): array
    {
        return [FontsServiceProvider::class, AppkitServiceProvider::class, MindbrixServiceProvider::class];
    }

    protected function wireAPILibrary(): void
    {
        $this->api = new MindbrixPaintingAPI();
    }

    protected function factoryPainter(string $name): ?PainterContract
    {
        return new MindbrixPainter($name, $this);
    }
}
