# jovian/topside-mindbrix

Draw [Venusian Topside](https://github.com/VenusianPHP/topside) command buffers into pixel memory on macOS with [mindbrix/Rasterizer](https://github.com/mindbrix/Rasterizer). The package also decodes images and sets text through Core Text.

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

- **Targets.** Frames are drawn by Rasterizer's Core Graphics path into ARGB8888 memory.
- **Execution.** Painting runs inline or in a painting process. It never runs on a painting thread, because Rasterizer's view belongs to the main thread.
- **Fallbacks.** Rasterizer has no ADD blend mode, so ADD draws as NORMAL. Its radial gradients have no focal point, so they are drawn centred. Both are logged.

## Testing

The suite draws offscreen and opens no window. Load `ext-posi` 0.12 as well.

```bash
composer install
php -d memory_limit=128M vendor/bin/pest --ci
```

## License

MIT, see [LICENSE](LICENSE).
