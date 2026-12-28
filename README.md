# jovian/topside-mindbrix

Draw [Venusian Topside](https://github.com/VenusianPHP/topside) command buffers on macOS with [mindbrix/Rasterizer](https://github.com/mindbrix/Rasterizer): on a canvas with the graphics card, or into pixel memory. The package also decodes images and sets text through Core Text.

## Requirements

- macOS 14 or later with a Metal GPU, and PHP `~8.4.27 || ^8.5.12`, NTS or ZTS.
- [ext-mindbrix](https://github.com/php-io-extensions/mindbrix) and [ext-appkit](https://github.com/php-io-extensions/appkit), both `^0.12.0`. Rasterizer is compiled into ext-mindbrix.
- [jovian/topside-appkit](https://github.com/jovian-packages/topside-appkit) `^0.12.0`, which Composer installs. Its Core Text driver opens the application's fonts.

## Install

```bash
pie install php-io-extensions/appkit
pie install php-io-extensions/mindbrix
composer require jovian/topside-mindbrix:^0.12.0
```

Venusian discovers [MindbrixServiceProvider](src/Providers/MindbrixServiceProvider.php) through Composer.

## Config

| Setting | Effect |
|---|---|
| `DEFAULT_PAINTING_ENGINE=mindbrix` | Paint with Rasterizer, and set text as it lays text out. |
| `DEFAULT_IMAGES_ENGINE=mindbrix` | Decode images with this package. |

## Behaviour

- **On a surface.** Prepared on a surface (`prepareOn()`, a `ShaderSurface` in a canvas), the painter places Rasterizer's own view in the Cocoa view the surface hands over, and Rasterizer's Metal renderer draws each frame there. This is the renderer the library is built around. It takes a `COCOA_VIEW` handle, which a topside-appkit canvas gives, and refuses a layer or a pixel surface.
- **Whole frames on a surface.** Rasterizer keeps no picture. It draws all of the list it is shown, so on a surface a frame is the whole picture: draw everything in every frame. Changed rectangles are not read there, and `repainted()` answers the whole frame.
- **In memory.** Prepared with `prepare()`, frames are drawn by Rasterizer's Core Graphics path into ARGB8888 memory. Use it where pixels are needed: a pixel surface, a painting process, a test.
- **Changed rectangles in memory.** Rasterizer's Core Graphics path costs by the pixels of the picture it is asked for. A frame submitted with changed rectangles is drawn as small pictures of those parts, rectangles that lie together as one, so repainting two rows of a large canvas costs what two rows cost. No part cuts a shape with slanted or curved edges, since Core Graphics smooths such an edge by the whole shape: a part grows to hold all of it. What is painted in a part matches the whole frame to within one level a channel, and exactly for rectangles.
- **Execution.** Painting runs inline or in a painting process. It never runs on a painting thread, because Rasterizer's view belongs to the main thread.
- **Fallbacks.** Rasterizer has no ADD blend mode, so ADD draws as NORMAL. Its radial gradients have no focal point, so they are drawn centred. Both are logged.

## Testing

The suite draws offscreen and opens no window. Load `ext-posi` 0.12 as well. `tests/Feature/MindbrixOnWindowTest.php` opens one window for the surface path: run that file alone.

```bash
composer install
php -d memory_limit=128M vendor/bin/pest --ci
```

## License

MIT, see [LICENSE](LICENSE).
