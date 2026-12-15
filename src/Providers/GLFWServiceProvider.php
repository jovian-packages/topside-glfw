<?php

namespace Jovian\WindowStages\GLFW\Providers;

use ReflectionException;
use Surface\Input\InputManager;
use Jovian\WindowStages\GLFW\Input\GLFWInput;
use Voyager\Contracts\Core\FrameworkCore;
use Voyager\NutsAndBolts\ServiceProvider;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindowBridge;

class GLFWServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigs();
        $this->registerSingletons();
        $this->registerInput();
    }

    public function boot(): void
    {
        $this->publishConfigs();
    }

    protected function configs(): array
    {
        $dir = dirname(__DIR__, 2) . '/config';

        return array_map(fn($path) => "{$dir}/{$path}.php", ['window-stages.libraries.glfw' => 'glfw']);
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
        $this->app->registerSingleton(GLFWWindowBridge::class, fn(FrameworkCore $app) => new GLFWWindowBridge($app));
        $this->app->alias(GLFWWindowBridge::class, 'window-bridge:glfw');
    }

    /**
     * Adds GLFW's input driver to topside's manager, for the keys and mouse of GLFW's windows and for
     * game controllers.
     */
    protected function registerInput(): void
    {
        $this->callAfterResolving(
            InputManager::class,
            fn(InputManager $drivers) => $drivers->extend(
                'glfw',
                fn(FrameworkCore $app) => new GLFWInput($app->make(GLFWWindowBridge::class)),
            ),
        );
    }
}
