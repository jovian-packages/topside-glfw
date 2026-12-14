<?php

namespace Jovian\WindowStages\GLFW\Windowing;

use Jovian\WindowStages\GLFW\Actions\macOS\RemoveDockIcon;
use Voyager\Contracts\IOPools\LoopResource;
use Jovian\WindowStages\GLFW\Windowing\Outputs\PixelOutput;
use Jovian\WindowStages\GLFW\Windowing\Outputs\OpenGLPixelOutput;
use Jovian\WindowStages\GLFW\Windowing\Outputs\VulkanPixelOutput;
use Surface\Windowing\WindowingLibraryConnectionBridge;

class GLFWWindowBridge extends WindowingLibraryConnectionBridge
{
    public function bringOnline(): bool
    {
        $results = false;

        if($this->occupied())
        {
            $results = true;
        }
        else
        {
            $this->api->useLibdecor((bool) ($this->app->get('config')['window-stages.libraries.glfw.libdecor'] ?? false));
            $results = $this->occupy($this->api->init());

            if(!$results)
            {
                $this->logFailure('GLFW did not come online.', ['reason' => $this->api->lastError()]);
            }
        }

        return $results;
    }

    public function takeOffline(): bool
    {
        $results = false;

        if($this->windowsProvisioned())
        {
            $this->logFailure('GLFW did not go offline: it still has a window staged.');
        }
        elseif($this->terminate())
        {
            $this->occupy(false);
            $results = true;
            RemoveDockIcon::run();
        }
        else
        {
            $this->logFailure('GLFW did not go offline.', ['reason' => $this->api->lastError()]);
        }

        return $results;
    }

    public function getEngine(): string
    {
        return 'glfw';
    }

    /**
     * The OpenGL context a stage asks GLFW for when its surface names opengl; empty leaves GLFW's defaults.
     *
     * @return array{major?: int, minor?: int, profile?: string, forward_compatible?: bool}
     */
    public function opengl(): array
    {
        return $this->app->get('config')['window-stages.libraries.glfw.opengl'] ?? [];
    }

    /**
     * The output a window staged for a pixel surface shows its frames through, by the graphics API
     * window-stages.libraries.glfw.pixels names: opengl, the default, or vulkan. Null for any other name.
     */
    public function pixelOutput(): ?PixelOutput
    {
        return match($this->pixelsApi()) {
            'opengl' => new OpenGLPixelOutput($this->opengl()),
            'vulkan' => new VulkanPixelOutput(),
            default => null,
        };
    }

    public function pixelsApi(): string
    {
        return (string) ($this->app->get('config')['window-stages.libraries.glfw.pixels'] ?? 'opengl');
    }

    protected function factoryWindow(string $name): GLFWWindow
    {
        return new GLFWWindow($name, $this);
    }

    /**
     * A sleeper when the loop gives its descriptor and this PHP can run a second thread to watch it for
     * GLFW; otherwise the polled resource every library can have.
     */
    protected function makeResource(?int $descriptor): LoopResource
    {
        return $this->threadWokenResource($descriptor, 'GLFW', static function(): void {
            glfwPostEmptyEvent();
        });
    }

    /**
     * Ends the thread that wakes GLFW before GLFW itself is stopped, so it does not call into GLFW as it goes.
     */
    protected function terminate(): bool
    {
        $this->releaseSleeper();

        return $this->api->terminate();
    }

    protected function commitLibrary(float $wait): void
    {
        $this->api->processEvents($wait);
    }

    protected function wireAPILibrary(): void
    {
        $this->api = new GLFWWindowingAPI();
    }
}
