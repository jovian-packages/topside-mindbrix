<?php

namespace Jovian\Graphics\Mindbrix\Painting;

use RAScene;
use RASceneList;

/**
 * A frame-sized Rasterizer drawing: the frame itself, a layer, or the second target a clip path
 * draws into. Draws go into the open scene; the list holds the scenes closed before it.
 */
final class RasterizerTarget
{
    public function __construct(
        public RASceneList $list,
        public RAScene $scene,
    ) {}
}
