<?php

namespace Jovian\Graphics\Mindbrix\Providers;

use ReflectionException;
use Surface\Fonts\TextSettingManager;
use Voyager\Contracts\Core\FrameworkCore;
use Voyager\NutsAndBolts\ServiceProvider;
use Jovian\Graphics\Mindbrix\Fonts\MindbrixText;
use Jovian\Graphics\Mindbrix\Images\MindbrixImageBridge;
use Jovian\Graphics\Mindbrix\Painting\MindbrixPaintingBridge;

class MindbrixServiceProvider extends ServiceProvider
{
    /**
     * @throws ReflectionException
     */
    public function register(): void
    {
        $this->mergeConfigs();
        $this->registerSingletons();
        $this->registerTextSetter();
    }

    public function boot(): void
    {
        $this->publishConfigs();
    }

    protected function configs(): array
    {
        $dir = dirname(__DIR__, 2).'/config';

        return ['painting.libraries.mindbrix' => "{$dir}/mindbrix.php"];
    }

    protected function mergeConfigs(): void
    {
        foreach ($this->configs() as $key => $path) {
            $this->mergeConfigFrom($path, $key);
        }
    }

    protected function publishConfigs(): void
    {
        $published = [];
        foreach ($this->configs() as $key => $path) {
            $published[$path] = $this->app->configPath("{$key}.php");
        }

        $this->publishes($published, 'surface-config');
    }

    /**
     * @throws ReflectionException
     */
    protected function registerSingletons(): void
    {
        $this->app->registerSingleton(
            'painting-bridge:mindbrix',
            fn(FrameworkCore $app) => new MindbrixPaintingBridge($app),
        );

        $this->app->registerSingleton(
            'image-bridge:mindbrix',
            fn(FrameworkCore $app) => new MindbrixImageBridge($app),
        );
    }

    /**
     * Adds the text setting driver for Mindbrix to topside's manager under the painting bridge's name,
     * so an app that paints with Mindbrix sets its text as Rasterizer lays it out.
     */
    protected function registerTextSetter(): void
    {
        $this->callAfterResolving(
            TextSettingManager::class,
            fn(TextSettingManager $setters) => $setters->extend(
                'mindbrix',
                fn(FrameworkCore $app) => new MindbrixText($app),
            ),
        );
    }
}
