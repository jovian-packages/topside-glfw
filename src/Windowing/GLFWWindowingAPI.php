<?php

namespace Jovian\WindowStages\GLFW\Windowing;

use Surface\Drawing\ShaderSurface;
use Surface\Windowing\WindowingAPI;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\DrawingSurface;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\NativeHandleKind;
use Surface\Contracts\Windowing\WindowOptions;
use Jovian\WindowStages\GLFW\Windowing\Outputs\PixelOutput;

class GLFWWindowingAPI extends WindowingAPI
{
    /**
     * Starts GLFW. GLFW answers true again when it is already running. Where ext-vulkan is loaded, GLFW is
     * first handed the loader ext-vulkan uses, so the surfaces it makes are for instances of that loader,
     * and it finds Vulkan where the loader is not on the dynamic linker's path.
     */
    public function init(): bool
    {
        if(extension_loaded('vulkan') && !$this->isInitialized())
        {
            glfwInitVulkanLoader(vkGetInstanceProcAddr(null, 'vkGetInstanceProcAddr'));
        }

        return (bool) glfwInit();
    }

    /**
     * Whether GLFW on Wayland draws a window's decorations through libdecor, before GLFW starts. Without it
     * GLFW asks the compositor to draw them, and draws its own where the compositor will not.
     */
    public function useLibdecor(bool $use): void
    {
        glfwInitHint(GLFW_WAYLAND_LIBDECOR, $use ? GLFW_WAYLAND_PREFER_LIBDECOR : GLFW_WAYLAND_DISABLE_LIBDECOR);
    }

    /**
     * Asks GLFW for something only a running library answers, and reads whether it refused.
     */
    public function isInitialized(): bool
    {
        glfwGetError();
        glfwGetPlatform();

        return glfwGetError() != GLFW_NOT_INITIALIZED;
    }

    /**
     * Stops GLFW, which also closes every window it still has.
     *
     * @return bool whether GLFW is left stopped
     */
    public function terminate(): bool
    {
        glfwTerminate();

        return !$this->isInitialized();
    }

    /**
     * Why GLFW cannot make a window to suit the surface, or null when it can. GLFW makes an OpenGL context
     * with a window, and a Vulkan surface on a window with no context where it finds a Vulkan loader.
     */
    public function unsuited(?DrawingSurface $surface): ?string
    {
        $api = ($surface instanceof ShaderSurface) ? $surface->api : null;

        return match(true) {
            is_null($api), $api == 'opengl' => null,
            $api == 'vulkan' => glfwVulkanSupported() ? null : 'GLFW found no Vulkan loader and driver',
            default => "GLFW has no creation switch for [{$api}]",
        };
    }

    /**
     * Makes a window, shown as it is made. GLFW keeps hints from one window to the next, so they are put
     * back to its defaults first. The window has no graphics context of its own unless the surface names
     * opengl, when GLFW makes the context with the window, or a pixel output asks for what it shows through.
     *
     * @param array{major?: int, minor?: int, profile?: string, forward_compatible?: bool} $opengl the
     *        context to ask for; what is left out is GLFW's default
     */
    public function createWindow(WindowOptions $options, ?DrawingSurface $surface = null, array $opengl = [], ?PixelOutput $output = null): ?\GLFWwindow
    {
        glfwDefaultWindowHints();
        glfwWindowHint(GLFW_DECORATED, $options->bordered ? GLFW_TRUE : GLFW_FALSE);
        glfwWindowHint(GLFW_RESIZABLE, $options->resizable ? GLFW_TRUE : GLFW_FALSE);

        if($output)
        {
            $output->hint();
        }
        elseif(($surface instanceof ShaderSurface) && ($surface->api == 'opengl'))
        {
            glfwWindowHint(GLFW_CLIENT_API, GLFW_OPENGL_API);

            if(isset($opengl['major']))
            {
                glfwWindowHint(GLFW_CONTEXT_VERSION_MAJOR, (int) $opengl['major']);
                glfwWindowHint(GLFW_CONTEXT_VERSION_MINOR, (int) ($opengl['minor'] ?? 0));
            }

            if(isset($opengl['profile']))
            {
                glfwWindowHint(GLFW_OPENGL_PROFILE, $opengl['profile'] == 'core' ? GLFW_OPENGL_CORE_PROFILE : GLFW_OPENGL_COMPAT_PROFILE);
            }

            if(isset($opengl['forward_compatible']))
            {
                glfwWindowHint(GLFW_OPENGL_FORWARD_COMPAT, $opengl['forward_compatible'] ? GLFW_TRUE : GLFW_FALSE);
            }
        }
        else
        {
            glfwWindowHint(GLFW_CLIENT_API, GLFW_NO_API);
        }

        return glfwCreateWindow($options->width, $options->height, $options->title);
    }

    /**
     * The window's framebuffer size in pixels and its pixels per point.
     */
    public function measure(\GLFWwindow $window): SurfaceGeometry
    {
        glfwGetFramebufferSize($window, $width, $height);
        glfwGetWindowContentScale($window, $scale, $vertical);

        return new SurfaceGeometry((int) $width, (int) $height, (float) $scale);
    }

    /**
     * The window's native handle on the window system GLFW is running on.
     */
    public function nativeHandle(\GLFWwindow $window): ?NativeHandle
    {
        [$kind, $address, $display] = match(glfwGetPlatform()) {
            GLFW_PLATFORM_COCOA => [NativeHandleKind::COCOA_WINDOW, glfwGetCocoaWindow($window), 0],
            GLFW_PLATFORM_X11 => [NativeHandleKind::X11_WINDOW, glfwGetX11Window($window), glfwGetX11Display()],
            GLFW_PLATFORM_WAYLAND => [NativeHandleKind::WAYLAND_SURFACE, glfwGetWaylandWindow($window), glfwGetWaylandDisplay()],
            default => [null, 0, 0],
        };

        return ($kind && ($address != 0)) ? new NativeHandle($kind, $address, $display) : null;
    }

    /**
     * Calls $callback when the user asks to close the window. GLFW's own close flag is left alone: the
     * window closes only when it is told to.
     */
    public function onCloseRequested(\GLFWwindow $window, \Closure $callback): void
    {
        glfwSetWindowCloseCallback($window, static function(\GLFWwindow $closing) use ($callback): void {
            glfwSetWindowShouldClose($closing, GLFW_FALSE);
            $callback();
        });
    }

    /**
     * Has GLFW call the callables for the window's keys, typed characters, mouse buttons, cursor and
     * scrolling; a null one stops that callback. GLFW calls each from inside its event processing.
     *
     * @return array{0: ?callable, 1: ?callable, 2: ?callable, 3: ?callable, 4: ?callable} the callables
     *         set before, in the same order
     */
    public function listen(\GLFWwindow $window, ?callable $key, ?callable $char, ?callable $button, ?callable $cursor, ?callable $scroll): array
    {
        return [
            glfwSetKeyCallback($window, $key),
            glfwSetCharCallback($window, $char),
            glfwSetMouseButtonCallback($window, $button),
            glfwSetCursorPosCallback($window, $cursor),
            glfwSetScrollCallback($window, $scroll),
        ];
    }

    /**
     * Where the cursor is, from the content area's upper-left corner, in GLFW's screen coordinates.
     *
     * @return array{0: float, 1: float}
     */
    public function cursor(\GLFWwindow $window): array
    {
        glfwGetCursorPos($window, $x, $y);

        return [(float) $x, (float) $y];
    }

    public function setTitle(\GLFWwindow $window, string $title): void
    {
        glfwSetWindowTitle($window, $title);
    }

    public function hasFocus(\GLFWwindow $window): bool
    {
        return glfwGetWindowAttrib($window, GLFW_FOCUSED) == GLFW_TRUE;
    }

    public function closeWindow(\GLFWwindow $window): void
    {
        glfwDestroyWindow($window);
    }

    /**
     * Handles the events GLFW has waiting, waiting up to $wait seconds for a first one.
     */
    public function processEvents(float $wait): void
    {
        if($wait > 0.0)
        {
            glfwWaitEventsTimeout($wait);
        }
        else
        {
            glfwPollEvents();
        }
    }

    /**
     * Why GLFW's last call failed, in GLFW's own words.
     */
    public function lastError(): string
    {
        glfwGetError($description);

        return (string) $description;
    }
}
