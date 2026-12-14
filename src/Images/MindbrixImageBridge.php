<?php

namespace Jovian\Graphics\Mindbrix\Images;

use Surface\Images\DecodedImage;
use Surface\Images\ImagesLibraryConnectionBridge;

class MindbrixImageBridge extends ImagesLibraryConnectionBridge
{
    public function bringOnline(): bool
    {
        /** @var MindbrixImagesAPI $api */
        $api = $this->api;

        if (!$api->available()) {
            $this->logFailure('Mindbrix image library is not available on this platform.');

            return false;
        }

        return $this->occupy(true);
    }

    public function takeOffline(): bool
    {
        if (!$this->occupied()) {
            return true;
        }

        if ($this->imagesLoaded()) {
            $this->logFailure('Mindbrix image library refused to go offline: an image still holds its pixels.');

            return false;
        }

        $this->occupy(false);

        return true;
    }

    protected function wireAPILibrary(): void
    {
        $this->api = new MindbrixImagesAPI();
    }

    protected function factoryImage(string $path): ?DecodedImage
    {
        return new MindbrixDecodedImage($path, $this);
    }
}
