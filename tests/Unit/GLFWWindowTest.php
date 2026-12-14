<?php

use Psr\Log\AbstractLogger;
use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Contracts\Windowing\WindowOptions;
use Surface\Contracts\Windowing\MixedFunctionWindow;
use Surface\Contracts\Windowing\StateMachines\ProvisioningStatus;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindow;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindowBridge;

/*
 * One real window in the whole file: one test stages it and asserts everything on it. The other tests
 * hand out windows without making one, or are refused before one is made.
 */

/**
 * An online bridge over an application holding only config and a logger that keeps what it is given.
 */
function onlineGLFWBridge(): GLFWWindowBridge
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository([]));
    $app->registerInstance('log', new class extends AbstractLogger {
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
        }
    });

    $bridge = new GLFWWindowBridge($app);
    $bridge->bringOnline();

    return test()->bridge = $bridge;
}

/**
 * The library's own window behind one of the package's windows.
 */
function glfwNative(GLFWWindow $window): mixed
{
    return (fn() => $this->window)->call($window);
}

afterEach(function () {
    $this->bridge->window('main')->close();
    $this->bridge->takeOffline();
});

it('hands out an unprovisioned window that can only be staged', function() {
    $window = onlineGLFWBridge()->window('main');

    expect($window)->toBeInstanceOf(GLFWWindow::class)
        ->and($window)->not->toBeInstanceOf(MixedFunctionWindow::class)
        ->and($window->name)->toBe('main')
        ->and($window->status())->toBe(ProvisioningStatus::UNPROVISIONED);
});

it('hands out the same window for the same name', function() {
    $bridge = onlineGLFWBridge();

    expect($bridge->window('main'))->toBe($bridge->window('main'))
        ->and($bridge->window('main'))->not->toBe($bridge->window('second'));
});

it('stages one window, keeps it as it is while staged, and closes it', function() {
    $bridge = onlineGLFWBridge();
    $window = $bridge->window('main');

    expect($window->stage(new WindowOptions(title: 'staged by test', width: 320, height: 240)))->toBe($window)
        ->and($window->status())->toBe(ProvisioningStatus::STAGED);

    $native = glfwNative($window);
    glfwGetWindowSize($native, $width, $height);

    expect(glfwGetWindowTitle($native))->toBe('staged by test')
        ->and([$width, $height])->toBe([320, 240])
        ->and((bool) glfwGetWindowAttrib($native, GLFW_DECORATED))->toBeTrue()
        ->and((bool) glfwGetWindowAttrib($native, GLFW_RESIZABLE))->toBeTrue();

    expect($window->stage()->status())->toBe(ProvisioningStatus::STAGED)
        ->and(glfwNative($window))->toBe($native)
        ->and($bridge->takeOffline())->toBeFalse()
        ->and($bridge->online())->toBeTrue()
        ->and($bridge->commit())->toBeTrue()
        ->and($bridge->commit(0.05))->toBeTrue();

    expect($window->close())->toBe($window)
        ->and($window->status())->toBe(ProvisioningStatus::UNPROVISIONED)
        ->and(glfwNative($window))->toBeNull()
        ->and($bridge->commit())->toBeTrue()
        ->and($bridge->takeOffline())->toBeTrue();
});

it('refuses a size that is not positive', function() {
    $window = onlineGLFWBridge()->window('main');

    expect($window->stage(new WindowOptions(width: 0))->status())->toBe(ProvisioningStatus::UNPROVISIONED)
        ->and($window->stage(new WindowOptions(height: -1))->status())->toBe(ProvisioningStatus::UNPROVISIONED)
        ->and(glfwNative($window))->toBeNull();
});

it('refuses to stage a window while the library is offline', function() {
    $bridge = onlineGLFWBridge();
    $bridge->takeOffline();

    expect($bridge->window('main')->stage()->status())->toBe(ProvisioningStatus::UNPROVISIONED)
        ->and(glfwNative($bridge->window('main')))->toBeNull();
});
