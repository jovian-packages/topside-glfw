<?php

namespace Jovian\WindowStages\GLFW\Windowing;

use Surface\Windowing\Window;
use Surface\Drawing\PixelSurface;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\OutputsPixels;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\DrawingSurface;
use Surface\Contracts\Drawing\SurfaceBacking;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Windowing\WindowOptions;
use Jovian\WindowStages\GLFW\Windowing\Outputs\PixelOutput;
use Surface\Contracts\Windowing\StateMachines\StagedWindowState;

class GLFWWindow extends Window implements OutputsPixels
{
    protected ?\GLFWwindow $window = null;

    /**
     * How the window shows a pixel surface's frames, through the graphics API it was made for.
     */
    protected ?PixelOutput $pixels = null;

    public function stage(WindowOptions $options = new WindowOptions()): static
    {
        $surface = $this->drawingSurface();
        /** @var GLFWWindowBridge $bridge */
        $bridge = $this->bridge;
        $pixels = $surface instanceof PixelSurface;
        $output = $pixels ? $bridge->pixelOutput() : null;
        $refusal = $this->refusal($options)
            ?? (($pixels && !$output) ? "GLFW shows pixels through opengl or vulkan, and config names [{$bridge->pixelsApi()}]" : null)
            ?? $output?->unsuited()
            ?? $this->api()->unsuited($surface);

        if($refusal)
        {
            $this->bridge->logFailure("GLFW did not stage window [{$this->name}]: {$refusal}.");
        }
        else
        {
            $window = $this->api()->createWindow($options, $surface, $bridge->opengl(), $output);

            if($window)
            {
                $this->window = $window;
                $this->pixels = $output;
                $this->title = $options->title;
                $this->api()->onCloseRequested($window, fn() => $this->closeRequested());

                if(!$this->provisioned(new StagedWindowState($surface)))
                {
                    $this->discard();
                }
            }
            else
            {
                $this->bridge->logFailure("GLFW did not stage window [{$this->name}].", ['reason' => $this->api()->lastError()]);
            }
        }

        return $this;
    }

    public function close(): static
    {
        if($this->window)
        {
            $this->runBeforeClose();
            $this->discard();
            $this->unprovisioned();
        }

        return $this;
    }

    /**
     * Shows the changed rectangles through the window's graphics API. A rectangle's edges are widened to
     * the pixels they touch, and one outside the frame is left out. What the output could not show is
     * logged with its reason.
     */
    public function output(PixelMemory $pixels, Rect ...$changed): bool
    {
        $geometry = $this->drawingSurface()?->geometry();
        $results = false;

        if($this->window && $this->pixels && $geometry)
        {
            $rects = [];

            foreach($changed as $rect)
            {
                $left = max(0, (int) floor($rect->x));
                $top = max(0, (int) floor($rect->y));
                $right = min($geometry->width, (int) ceil($rect->x + $rect->width));
                $bottom = min($geometry->height, (int) ceil($rect->y + $rect->height));

                if(($right > $left) && ($bottom > $top))
                {
                    $rects[] = [$left, $top, $right, $bottom];
                }
            }

            $refusal = (($changed !== []) && ($rects === []))
                ? null
                : $this->pixels->output($this->window, $pixels, $geometry->width, $geometry->height, $rects);
            $results = is_null($refusal);

            if($refusal)
            {
                $this->logFailure("Window [{$this->name}] showed no frame: {$refusal}.");
            }
        }

        return $results;
    }

    /**
     * Has GLFW call the callables for the staged window's keys, typed characters, mouse buttons, cursor
     * and scrolling; null for each stops it.
     *
     * @return array{0: ?callable, 1: ?callable, 2: ?callable, 3: ?callable, 4: ?callable}|null the callables
     *         set before, in the same order; null when the window is not staged
     */
    public function listen(?callable $key, ?callable $char, ?callable $button, ?callable $cursor, ?callable $scroll): ?array
    {
        return $this->window ? $this->api()->listen($this->window, $key, $char, $button, $cursor, $scroll) : null;
    }

    /**
     * Where the cursor is over the staged window; null when it is not staged.
     *
     * @return array{0: float, 1: float}|null
     */
    public function cursor(): ?array
    {
        return $this->window ? $this->api()->cursor($this->window) : null;
    }

    protected function applyTitle(string $title): void
    {
        if($this->window)
        {
            $this->api()->setTitle($this->window, $title);
        }
    }

    protected function readFocused(): bool
    {
        return $this->window && $this->api()->hasFocus($this->window);
    }

    /**
     * The framebuffer's size in pixels; a pixel surface is told it is shown ARGB8888, which the window's
     * output uploads as it is.
     */
    protected function measure(): SurfaceGeometry
    {
        $geometry = $this->api()->measure($this->window);

        return ($this->drawingSurface() instanceof PixelSurface)
            ? new SurfaceGeometry($geometry->width, $geometry->height, $geometry->scale, PixelFormat::ARGB8888)
            : $geometry;
    }

    /**
     * GLFW lends no pixel memory, so every surface is given the window's handle alone.
     */
    protected function back(DrawingSurface $surface): ?SurfaceBacking
    {
        $handle = $this->api()->nativeHandle($this->window);

        return $handle ? new SurfaceBacking($handle) : null;
    }

    /**
     * Lets go of what the output made for the window, then closes the window.
     */
    private function discard(): void
    {
        $this->pixels?->release($this->window);
        $this->pixels = null;
        $this->api()->closeWindow($this->window);
        $this->window = null;
    }

    private function api(): GLFWWindowingAPI
    {
        /** @var GLFWWindowingAPI $api */
        $api = $this->bridge->api();

        return $api;
    }
}
