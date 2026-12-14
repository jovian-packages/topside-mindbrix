<?php

namespace Jovian\Graphics\Mindbrix\Images;

use CGBitmapContext;
use Surface\Images\DecodedImage;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Images\StateMachines\ImageLoaded;

/**
 * An image file read through ext-appkit, which Rasterizer has no call for, and drawn once into a
 * bitmap context. The context owns the pixels, and Core Graphics frees them when the last reference
 * to it goes.
 */
class MindbrixDecodedImage extends DecodedImage
{
    protected ?CGBitmapContext $native = null;

    protected function decode(): ?ImageLoaded
    {
        $results = null;
        /** @var MindbrixImagesAPI $api */
        $api = $this->bridge->api();
        $rendered = $api->render($this->path);

        if (!is_null($rendered)) {
            $this->native = $rendered['context'];
            $results = new ImageLoaded(
                $rendered['width'],
                $rendered['height'],
                new PixelMemory($api->address($this->native), $rendered['width'] * 4),
            );
        }

        return $results;
    }

    protected function free(): void
    {
        $this->native = null;
    }
}
