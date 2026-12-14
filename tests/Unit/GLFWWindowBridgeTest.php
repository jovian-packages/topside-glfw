<?php

use Psr\Log\AbstractLogger;
use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindowBridge;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindowingAPI;

/**
 * An application holding only config and a logger that keeps what it is given.
 */
function glfwApp(array $config = []): RenderedInstance
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository($config));
    $app->registerInstance('log', new class extends AbstractLogger {
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
        }
    });

    return $app;
}

function glfwBridge(): GLFWWindowBridge
{
    return new GLFWWindowBridge(glfwApp());
}

function glfwRunning(): bool
{
    return new GLFWWindowingAPI()->isInitialized();
}

afterEach(function () {
    glfwBridge()->takeOffline();
});

it('brings the glfw library online with bringOnline()', function() {
    $bridge = glfwBridge();

    expect($bridge->bringOnline())->toBeTrue()
        ->and(glfwRunning())->toBeTrue();
});

it('takes the glfw library offline with takeOffline()', function() {
    $bridge = glfwBridge();
    $bridge->bringOnline();

    expect($bridge->takeOffline())->toBeTrue()
        ->and(glfwRunning())->toBeFalse();
});

it('returns true when calling bringOnline() when calling it a second time after the first bringOnline() returns true.', function() {
    $bridge = glfwBridge();

    expect($bridge->bringOnline())->toBeTrue()
        ->and($bridge->bringOnline())->toBeTrue();
});

it('returns true when calling takeOffline() when calling it a second time after the first takeOffline() returns true.', function() {
    $bridge = glfwBridge();
    $bridge->bringOnline();

    expect($bridge->takeOffline())->toBeTrue()
        ->and($bridge->takeOffline())->toBeTrue();
});

it('returns true when going online, coming offline then back online.', function() {
    $bridge = glfwBridge();

    expect($bridge->bringOnline())->toBeTrue()
        ->and($bridge->takeOffline())->toBeTrue()
        ->and($bridge->bringOnline())->toBeTrue()
        ->and(glfwRunning())->toBeTrue();
});

it('answers online from a second bridge once the first brought the library online', function() {
    $first = glfwBridge();
    $second = glfwBridge();
    $first->bringOnline();

    expect($second->bringOnline())->toBeTrue()
        ->and($second->takeOffline())->toBeTrue()
        ->and($first->takeOffline())->toBeTrue();
});
