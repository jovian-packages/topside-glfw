# jovian/topside-glfw

Stage [Venusian Topside](https://github.com/VenusianPHP/topside) windows on Linux and macOS. GLFW connects a window to a drawing surface, delivers keyboard and pointer events, and reads game controllers. It can also present a painter's pixel frames through OpenGL or Vulkan.

## Requirements

- PHP `~8.4.27 || ^8.5.12` (including 8.6), mbstring and [ext-glfw](https://github.com/php-io-extensions/glfw) `^0.12.0`.
- A graphical session using X11, Wayland or Cocoa.
- For pixel output, install [ext-opengl](https://github.com/php-io-extensions/open-gl) or [ext-vulkan](https://github.com/php-io-extensions/vulkan) 0.12 and the corresponding graphics driver.

## Install

Match the native package to your PHP version and thread mode. These examples use PHP 8.4 NTS with OpenGL pixel output.

| Platform | Command |
|---|---|
| macOS with [Homebrew](https://github.com/php-io-extensions/homebrew-tap) | `brew install php-io-extensions/tap/php8.4-glfw php-io-extensions/tap/php8.4-opengl` |
| Debian or Ubuntu with the [APT repository](https://github.com/php-io-extensions/apt) configured | `sudo apt install php8.4-glfw php8.4-opengl` |

Check the CLI modules and install the 0.12 driver in your Topside application when available.

```bash
php --ri glfw
php --ri opengl
composer require jovian/topside-glfw:^0.12.0
```

## Use

Venusian discovers [GLFWServiceProvider](src/Providers/GLFWServiceProvider.php) through Composer. For Topside's staged shell, select GLFW in the application's environment.

```dotenv
WINDOW_STAGES_DEFAULT_LIBRARY=glfw
GLFW_PIXELS_API=opengl
```

The shell manages its primary window. For a window you manage yourself, resolve the bridge from the bootstrapped application and queue the surface before staging. This example assumes the bridge is already online.

```php
use Surface\Contracts\Windowing\WindowOptions;
use Surface\Contracts\Windowing\StateMachines\ProvisioningStatus;
use Surface\Drawing\PixelSurface;

$bridge = $app['window-bridge:glfw'];
$surface = new PixelSurface();
$window = $bridge->window('preview')->queueSurface($surface);
$window->stage(new WindowOptions(title: 'Preview', width: 640, height: 480));

if ($window->status() !== ProvisioningStatus::STAGED) {
    throw new RuntimeException('GLFW could not stage the preview.');
}
```

Present a completed ARGB8888 frame with `$surface->present($painter)`. A shader painter can instead use a `ShaderSurface` naming `opengl` or `vulkan` to obtain the native window handle. Closing the window detaches its surface. Close every staged window before taking the bridge offline.

## Config

[config/glfw.php](config/glfw.php) merges into `window-stages.libraries.glfw`.

| Setting | Behaviour |
|---|---|
| `pixels` | `GLFW_PIXELS_API` selects `opengl` by default or `vulkan` for swapchain presentation. |
| `opengl` | Desktop context settings for OpenGL shader surfaces include `major`, `minor`, `profile` and `forward_compatible`. |
| `libdecor` | Defaults to false on Wayland to avoid loading the GTK 3 decoration plugin alongside GTK 4. |

The `glfw` input driver handles keys, text and pointer events for watched GLFW windows. Enable text entry only while the application accepts typed characters. Gamepads are available while GLFW is online.

The bridge polls by default. A descriptor-backed loop with ZTS PHP and `ext-parallel` can wake GLFW from a waiting thread. On macOS, optional `ext-appkit` removes the Dock icon when the bridge goes offline.

## Testing

The [testing runbook](.okf/runbooks/testing.md) covers the native dependencies and individual window tests. [CI](.github/workflows/tests.yml) runs PHP 8.4, 8.5 and 8.6 on Ubuntu 24.04 with Xvfb and Mesa software rendering.

See [SECURITY.md](SECURITY.md) for private reporting and [LICENSE](LICENSE) for the MIT license.
