<?php

use Psr\Log\AbstractLogger;
use Surface\Input\Input;
use Surface\Input\InputManager;
use Voyager\Config\Repository;
use Voyager\IOPools\EventLoop;
use Voyager\IOPools\LoopWaiter;
use Voyager\Core\RenderedInstance;
use Voyager\IOPools\ResourceRegistry;
use Surface\Contracts\Input\Key;
use Surface\Contracts\Input\Modifiers;
use Surface\Contracts\Input\PointerButton;
use Surface\Contracts\Input\Mail\KeyPressed;
use Surface\Contracts\Input\Mail\KeyReleased;
use Surface\Contracts\Input\Mail\TextEntered;
use Surface\Contracts\Input\Mail\PointerPressed;
use Surface\Contracts\Input\Mail\PointerScrolled;
use Surface\Contracts\Windowing\WindowOptions;
use Voyager\IOPools\Waiter\StreamSelectWaiterBackend;
use Voyager\IOPools\PromiseEngines\GuzzlePromiseEngine;
use Surface\Contracts\Windowing\StateMachines\ProvisioningStatus;
use Jovian\WindowStages\GLFW\Input\GLFWInput;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindowBridge;

/*
 * One real window in the whole file: the first test stages it and asserts everything on it. The other
 * tests open none.
 */

/**
 * A bridge over an application with config, a logger that keeps what it is given, an event loop that
 * keeps what is posted to it, and topside's input manager holding GLFW's driver.
 */
function inputGLFWBridge(array $input = []): GLFWWindowBridge
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository(['window-stages' => ['libraries' => ['glfw' => []]], 'input' => $input]));
    $app->registerInstance('log', test()->log = new class extends AbstractLogger {
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = (string) $message;
        }
    });

    $registry = new ResourceRegistry();
    $app->registerInstance('event-loop', test()->loop = new EventLoop(
        $registry,
        new LoopWaiter($registry, new StreamSelectWaiterBackend(), 5_000_000),
        new GuzzlePromiseEngine(),
    ));

    test()->posted = [];
    $bridge = test()->bridge = new GLFWWindowBridge($app);
    Input::make($app);
    $app->registerSingleton(InputManager::class, fn () => new InputManager($app));
    $app->make(InputManager::class)->extend('glfw', fn () => new GLFWInput($bridge));

    return $bridge;
}

/**
 * The mail of one class posted since the bridge was made, in order.
 *
 * @return list<object>
 */
function glfwMail(string $class): array
{
    test()->posted = [...test()->posted, ...test()->loop->registry->mail()];

    return array_values(array_filter(test()->posted, fn (object $mail): bool => $mail instanceof $class));
}

/**
 * The scancode GLFW gives the key in the place of the US layout's W on the platform it runs on.
 */
function glfwScancodeOfW(): int
{
    return match(glfwGetPlatform()) {
        GLFW_PLATFORM_COCOA => 13,
        GLFW_PLATFORM_X11 => 25,
        default => 17,
    };
}

afterEach(function () {
    Input::close();
    $this->bridge->window('main')->close();
    $this->bridge->takeOffline();
});

it('reads the keys, text and mouse of a staged GLFW window through the callbacks it sets', function () {
    $bridge = inputGLFWBridge();
    $bridge->bringOnline();
    $window = $bridge->window('main')->stage(new WindowOptions(width: 320, height: 240));
    $bridge->commit();
    $native = (fn () => $this->window)->call($window);

    expect($window->status())->toBe(ProvisioningStatus::STAGED, implode(' ', $this->log->records))
        ->and(Input::watch($window))->toBeTrue()
        ->and(Input::textEntry('main', true))->toBeTrue();

    if(glfwGetPlatform() == GLFW_PLATFORM_COCOA)
    {
        // On the Mac the events go into GLFW's own window, through AppKit, as a person's would.
        $nswindow = NSWindow::fromPointer(glfwGetCocoaWindow($native));
        $nswindow->makeKeyAndOrderFront(null);
        $application = NSApplication::sharedApplication();
        $number = $nswindow->windowNumber();

        $application->sendEvent(NSEvent::keyEventWithTypeLocationModifierFlagsTimestampWindowNumberContextCharactersCharactersIgnoringModifiersIsARepeatKeyCode(
            NSEventType::KEY_DOWN, new NSPoint(0, 0), NSEventModifierFlags::SHIFT, 0.0, $number, null, 'W', 'w', false, 13,
        ));
        $application->sendEvent(NSEvent::mouseEventWithTypeLocationModifierFlagsTimestampWindowNumberContextEventNumberClickCountPressure(
            NSEventType::LEFT_MOUSE_DOWN, new NSPoint(40.5, 20.0), 0, 0.0, $number, null, 0, 1, 1.0,
        ));
    }
    else
    {
        // GLFW makes no event of its own on Linux: the callbacks it holds for the window are called as
        // its event processing would, after asking it which they are.
        $key = glfwSetKeyCallback($native, null);
        $char = glfwSetCharCallback($native, null);
        $button = glfwSetMouseButtonCallback($native, null);
        $cursor = glfwSetCursorPosCallback($native, null);

        expect([$key, $char, $button, $cursor])->each->toBeCallable();

        $key($native, GLFW_KEY_W, glfwScancodeOfW(), GLFW_PRESS, GLFW_MOD_SHIFT);
        $char($native, ord('W'));
        $button($native, GLFW_MOUSE_BUTTON_LEFT, GLFW_PRESS, 0);

        glfwSetKeyCallback($native, $key);
        glfwSetCharCallback($native, $char);
        glfwSetMouseButtonCallback($native, $button);
        glfwSetCursorPosCallback($native, $cursor);
    }

    $bridge->commit();

    // A button carries no position in GLFW: the press is where GLFW says the cursor is.
    glfwGetCursorPos($native, $x, $y);

    expect(Input::keyboard('main')->held(Key::KEY_W))->toBeTrue()
        ->and(glfwMail(KeyPressed::class))->toEqual([new KeyPressed('main', Key::KEY_W, new Modifiers(shift: true), false)])
        ->and(glfwMail(TextEntered::class))->toEqual([new TextEntered('main', 'W')])
        ->and(glfwMail(PointerPressed::class))->toEqual([new PointerPressed('main', PointerButton::LEFT, (float) $x, (float) $y)]);

    $scroll = glfwSetScrollCallback($native, null);
    $scroll($native, 0.0, 1.0);
    glfwSetScrollCallback($native, $scroll);
    $key = glfwSetKeyCallback($native, null);
    $key($native, GLFW_KEY_W, glfwScancodeOfW(), GLFW_RELEASE, 0);
    glfwSetKeyCallback($native, $key);

    expect(glfwMail(PointerScrolled::class))->toEqual([new PointerScrolled('main', 0.0, 1.0, false)])
        ->and(glfwMail(KeyReleased::class))->toEqual([new KeyReleased('main', Key::KEY_W, new Modifiers())]);

    // With text entry off, characters typed reach nobody.
    expect(Input::textEntry('main', false))->toBeTrue();
    $char = glfwSetCharCallback($native, null);
    $char($native, ord('x'));
    glfwSetCharCallback($native, $char);

    expect(glfwMail(TextEntered::class))->toHaveCount(1);

    // Once no device is watched, the window's callbacks are what they were before: none.
    Input::unwatch($window);

    expect(glfwSetKeyCallback($native, null))->toBeNull()
        ->and(glfwSetCursorPosCallback($native, null))->toBeNull()
        ->and(Input::keyboard('main'))->toBeNull();
});

it('refuses to watch the machine\'s keys, which GLFW reports only for its own windows', function () {
    inputGLFWBridge(['keyboard' => ['default' => 'glfw']]);

    expect(Input::watchMachine())->toBeFalse()
        ->and($this->log->records)->toContain("GLFW did not watch the machine's keys: GLFW reports them only for its own windows.");
});

it('reads game controllers only while GLFW is online, and lists none with none plugged in', function () {
    $bridge = inputGLFWBridge();

    expect(Input::open('glfw'))->toBeFalse()
        ->and($this->log->records)->toContain('GLFW did not read game controllers: it is not online.');

    $bridge->bringOnline();

    expect(Input::open('glfw'))->toBeTrue();

    $turns = 0;
    $this->loop->until(function () use (&$turns): bool {
        return $turns++ >= 2;
    });

    expect(Input::gamepads())->toBe([]);
});
