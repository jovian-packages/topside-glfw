<?php

use Psr\Log\AbstractLogger;
use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Contracts\Windowing\WindowOptions;
use Surface\Contracts\Windowing\StateMachines\ProvisioningStatus;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindowBridge;

/*
 * One real window in the whole file, staged with neither borders nor edges to drag.
 */

afterEach(function () {
    $this->bridge->window('main')->close();
    $this->bridge->takeOffline();
});

it('stages a window that is neither bordered nor resizable', function() {
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository([]));
    $app->registerInstance('log', new class extends AbstractLogger {
        public function log($level, string|Stringable $message, array $context = []): void {}
    });

    $this->bridge = new GLFWWindowBridge($app);
    $this->bridge->bringOnline();

    $window = $this->bridge->window('main')->stage(new WindowOptions(bordered: false, resizable: false));
    $native = (fn() => $this->window)->call($window);

    expect($window->status())->toBe(ProvisioningStatus::STAGED)
        ->and((bool) glfwGetWindowAttrib($native, GLFW_DECORATED))->toBeFalse()
        ->and((bool) glfwGetWindowAttrib($native, GLFW_RESIZABLE))->toBeFalse()
        ->and($window->close()->status())->toBe(ProvisioningStatus::UNPROVISIONED);
});
