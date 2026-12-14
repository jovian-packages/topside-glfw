<?php

use Psr\Log\AbstractLogger;
use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Drawing\PixelSurface;
use Surface\Drawing\ShaderSurface;
use Surface\Contracts\Drawing\NativeHandleKind;
use Surface\Contracts\Windowing\WindowOptions;
use Surface\Contracts\Drawing\StateMachines\AttachmentStatus;
use Surface\Contracts\Windowing\StateMachines\ProvisioningStatus;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindowBridge;

/*
 * One real window in the whole file: the first test stages it and asserts everything on it. The other
 * tests are refusals, which open none.
 */

/**
 * An online bridge over an application holding only config and a logger that keeps what it is given.
 */
function surfaceGLFWBridge(array $glfw = []): GLFWWindowBridge
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository(['window-stages' => ['libraries' => ['glfw' => $glfw]]]));
    $app->registerInstance('log', test()->log = new class extends AbstractLogger {
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = trim($message.' '.($context['reason'] ?? ''));
        }
    });

    $bridge = new GLFWWindowBridge($app);
    $bridge->bringOnline();

    return test()->bridge = $bridge;
}

/**
 * The kind of handle the window system GLFW is running on gives.
 */
function glfwHandleKind(): NativeHandleKind
{
    return match(glfwGetPlatform()) {
        GLFW_PLATFORM_COCOA => NativeHandleKind::COCOA_WINDOW,
        GLFW_PLATFORM_WAYLAND => NativeHandleKind::WAYLAND_SURFACE,
        default => NativeHandleKind::X11_WINDOW,
    };
}

afterEach(function () {
    $this->bridge->window('main')->close();
    $this->bridge->takeOffline();
});

it('makes the OpenGL context with the window a shader surface names, gives it the handle, and detaches it at close()', function() {
    $bridge = surfaceGLFWBridge();
    $surface = new ShaderSurface('opengl');
    $window = $bridge->window('main')->queueSurface($surface)->stage(new WindowOptions(width: 320, height: 240));
    $bridge->commit();

    $native = (fn() => $this->window)->call($window);
    $geometry = $surface->geometry();

    expect($window->status())->toBe(ProvisioningStatus::STAGED, implode(' ', $this->log->records))
        ->and($surface->status())->toBe(AttachmentStatus::ATTACHED)
        ->and($surface->host())->toBe($window)
        ->and($window->drawable())->toBeTrue()
        ->and(glfwGetWindowAttrib($native, GLFW_CLIENT_API))->toBe(GLFW_OPENGL_API)
        ->and([$geometry->width, $geometry->height])->toBe([(int) round(320 * $geometry->scale), (int) round(240 * $geometry->scale)])
        ->and($geometry->format)->toBeNull()
        ->and($surface->backing()->handle->kind)->toBe(glfwHandleKind())
        ->and($surface->backing()->handle->address)->not->toBe(0)
        ->and($surface->backing()->memory)->toBeNull();

    $attached = $surface->generation();
    $window->close();

    expect($window->status())->toBe(ProvisioningStatus::UNPROVISIONED)
        ->and($surface->status())->toBe(AttachmentStatus::DETACHED)
        ->and($surface->generation())->toBeGreaterThan($attached)
        ->and($window->drawingSurface())->toBe($surface)
        ->and((fn() => $this->window)->call($window))->toBeNull();
});

it('refuses a graphics API it has no creation switch for, before making a window, and keeps the surface queued', function() {
    $bridge = surfaceGLFWBridge();
    $surface = new ShaderSurface('metal');
    $window = $bridge->window('main')->queueSurface($surface)->stage();

    expect($window->status())->toBe(ProvisioningStatus::UNPROVISIONED)
        ->and((fn() => $this->window)->call($window))->toBeNull()
        ->and($surface->status())->toBe(AttachmentStatus::DETACHED)
        ->and($window->drawingSurface())->toBe($surface)
        ->and(implode(' ', $this->log->records))->toContain('GLFW has no creation switch for [metal]');
});

it('refuses a pixel surface when config names a graphics API it shows no pixels through, before making a window', function() {
    $bridge = surfaceGLFWBridge(['pixels' => 'metal']);
    $surface = new PixelSurface();
    $window = $bridge->window('main')->queueSurface($surface)->stage();

    expect($window->status())->toBe(ProvisioningStatus::UNPROVISIONED)
        ->and((fn() => $this->window)->call($window))->toBeNull()
        ->and($surface->status())->toBe(AttachmentStatus::DETACHED)
        ->and($window->drawingSurface())->toBe($surface)
        ->and(implode(' ', $this->log->records))->toContain('GLFW shows pixels through opengl or vulkan, and config names [metal]');
});

it('refuses a size that is not positive, before making a window, and keeps the surface queued', function() {
    $bridge = surfaceGLFWBridge();
    $surface = new PixelSurface();
    $window = $bridge->window('main')->queueSurface($surface)->stage(new WindowOptions(height: 0));

    expect($window->status())->toBe(ProvisioningStatus::UNPROVISIONED)
        ->and((fn() => $this->window)->call($window))->toBeNull()
        ->and($window->drawingSurface())->toBe($surface);
});
