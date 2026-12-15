<?php

namespace Jovian\WindowStages\GLFW\Input;

use Surface\Contracts\Input\Key;
use Surface\Contracts\Input\Modifiers;
use Surface\Contracts\Input\GamepadAxis;
use Surface\Contracts\Input\PointerSink;
use Surface\Contracts\Input\KeyboardSink;
use Surface\Contracts\Input\GamepadButton;
use Surface\Contracts\Input\PointerButton;
use Surface\Contracts\Input\ReadsGamepads;
use Surface\Contracts\Input\GamepadSnapshot;
use Surface\Contracts\Input\WatchesPointers;
use Surface\Contracts\Input\WatchesKeyboards;
use Surface\Contracts\Windowing\NativeWindow;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindow;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindowBridge;

/**
 * GLFW's input driver. Keys, typed characters and the mouse come through a staged window's callbacks,
 * which GLFW calls from inside the bridge's event processing; game controllers are read as state while
 * GLFW is online, since that processing is also what notices one plugged in.
 */
class GLFWInput implements WatchesKeyboards, WatchesPointers, ReadsGamepads
{
    /**
     * @var array<int, array{window: GLFWWindow, keyboard: ?KeyboardSink, pointer: ?PointerSink, text: bool, placed: bool, before: ?array}>
     *      by window object id; placed once GLFW's cursor callback has said where the cursor is, and
     *      before the callbacks the window had when it was first watched, put back when it no longer is
     */
    protected array $watched = [];

    protected bool $connected = false;

    public function __construct(
        protected GLFWWindowBridge $bridge,
    ) {}

    public function watchKeyboard(?NativeWindow $window, KeyboardSink $sink): bool
    {
        return $this->watch($window, 'keys', 'keyboard', $sink);
    }

    public function unwatchKeyboard(?NativeWindow $window): void
    {
        $this->unwatch($window, 'keyboard');
    }

    /**
     * GLFW always reports typed characters, so text entry is this driver's own: characters reach the
     * sink only while it is on.
     */
    public function textEntry(?NativeWindow $window, bool $on): bool
    {
        $id = is_null($window) ? 0 : spl_object_id($window);
        $watched = isset($this->watched[$id]['keyboard']);

        if($watched)
        {
            $this->watched[$id]['text'] = $on;
        }

        return $watched;
    }

    public function watchPointer(?NativeWindow $window, PointerSink $sink): bool
    {
        return $this->watch($window, 'mouse', 'pointer', $sink);
    }

    public function unwatchPointer(?NativeWindow $window): void
    {
        $this->unwatch($window, 'pointer');
    }

    /**
     * Refused while GLFW is offline: GLFW notices a controller come and go only while its events are
     * processed, which the bridge does once it is online.
     */
    public function connect(): bool
    {
        $this->connected = $this->bridge->online();

        if(!$this->connected)
        {
            $this->bridge->logFailure('GLFW did not read game controllers: it is not online.');
        }

        return $this->connected;
    }

    public function disconnect(): void
    {
        $this->connected = false;
    }

    /**
     * Each joystick GLFW has a gamepad mapping for. A trigger's -1 to 1 is turned into 0 to 1.
     */
    public function snapshots(): array
    {
        $results = [];

        if($this->connected && $this->bridge->online())
        {
            for($jid = GLFW_JOYSTICK_1; $jid <= GLFW_JOYSTICK_LAST; $jid++)
            {
                $state = null;

                if(glfwJoystickIsGamepad($jid) && glfwGetGamepadState($jid, $state))
                {
                    $results[] = $this->snapshot($jid, $state);
                }
            }
        }

        return $results;
    }

    /**
     * Keeps the sink and has GLFW call this driver for the window, with every callback the window's
     * watched devices need.
     */
    protected function watch(?NativeWindow $window, string $device, string $kind, object $sink): bool
    {
        $results = ($window instanceof GLFWWindow) && ($window->bridge() === $this->bridge);
        $id = $results ? spl_object_id($window) : 0;

        if($results)
        {
            $first = !isset($this->watched[$id]);
            $this->watched[$id] ??= ['window' => $window, 'keyboard' => null, 'pointer' => null, 'text' => false, 'placed' => false, 'before' => null];
            $this->watched[$id][$kind] = $sink;
            $before = $this->listen($id);
            $results = !is_null($before);

            if($results && $first)
            {
                $this->watched[$id]['before'] = $before;
            }
            elseif(!$results && $first)
            {
                unset($this->watched[$id]);
            }
            elseif(!$results)
            {
                $this->watched[$id][$kind] = null;
            }
        }

        if(!$results)
        {
            $this->bridge->logFailure(is_null($window)
                ? "GLFW did not watch the machine's {$device}: GLFW reports them only for its own windows."
                : "GLFW did not watch the {$device} of window [{$window->name()}]: it is not a staged GLFW window.");
        }

        return $results;
    }

    protected function unwatch(?NativeWindow $window, string $kind): void
    {
        $id = is_null($window) ? 0 : spl_object_id($window);

        if(isset($this->watched[$id]))
        {
            $this->watched[$id][$kind] = null;

            if($kind == 'keyboard')
            {
                $this->watched[$id]['text'] = false;
            }

            if(is_null($this->watched[$id]['keyboard']) && is_null($this->watched[$id]['pointer']))
            {
                // The window's callbacks go back to what they were before it was watched.
                $this->watched[$id]['window']->listen(...($this->watched[$id]['before'] ?? [null, null, null, null, null]));
                unset($this->watched[$id]);
            }
            else
            {
                $this->listen($id);
            }
        }
    }

    /**
     * Sets the window's callbacks to what its watched devices need, and clears the others.
     *
     * @return array<int, ?callable>|null the callbacks set before; null when the window is not staged
     */
    protected function listen(int $id): ?array
    {
        $watched = $this->watched[$id];
        $keys = !is_null($watched['keyboard']);
        $mouse = !is_null($watched['pointer']);

        return $watched['window']->listen(
            $keys ? fn(\GLFWwindow $window, int $key, int $scancode, int $action, int $mods) => $this->key($id, $scancode, $action, $mods) : null,
            $keys ? fn(\GLFWwindow $window, int $codepoint) => $this->char($id, $codepoint) : null,
            $mouse ? fn(\GLFWwindow $window, int $button, int $action, int $mods) => $this->button($id, $button, $action) : null,
            $mouse ? fn(\GLFWwindow $window, float $x, float $y) => $this->cursor($id, $x, $y) : null,
            $mouse ? fn(\GLFWwindow $window, float $x, float $y) => $this->watched[$id]['pointer']?->scrolled($x, $y, false) : null,
        );
    }

    /**
     * GLFW's scancode is the platform's key code: macOS's on Cocoa, the X key code on X11, and the
     * kernel's code on Wayland. GLFW reports a press of a key already held as GLFW_REPEAT, the presses
     * its Wayland repeat timer makes included.
     */
    protected function key(int $id, int $scancode, int $action, int $mods): void
    {
        $key = match(glfwGetPlatform()) {
            GLFW_PLATFORM_COCOA => Key::fromDarwin($scancode),
            GLFW_PLATFORM_X11 => Key::fromLinux($scancode - 8),
            GLFW_PLATFORM_WAYLAND => Key::fromLinux($scancode),
            default => null,
        };

        if($key)
        {
            ($this->watched[$id]['keyboard'] ?? null)?->key(
                $key,
                $action != GLFW_RELEASE,
                new Modifiers(
                    ($mods & GLFW_MOD_SHIFT) != 0,
                    ($mods & GLFW_MOD_CONTROL) != 0,
                    ($mods & GLFW_MOD_ALT) != 0,
                    ($mods & GLFW_MOD_SUPER) != 0,
                ),
                $action == GLFW_REPEAT ? true : null,
            );
        }
    }

    protected function char(int $id, int $codepoint): void
    {
        // GLFW passes any codepoint a platform composes; one that is no character, such as a lone
        // surrogate, has no UTF-8 and is nothing.
        $text = ($this->watched[$id]['text'] ?? false) ? mb_chr($codepoint, 'UTF-8') : false;

        if(is_string($text))
        {
            $this->watched[$id]['keyboard']?->text($text);
        }
    }

    protected function button(int $id, int $button, int $action): void
    {
        $pointerButton = match($button) {
            GLFW_MOUSE_BUTTON_LEFT => PointerButton::LEFT,
            GLFW_MOUSE_BUTTON_RIGHT => PointerButton::RIGHT,
            GLFW_MOUSE_BUTTON_MIDDLE => PointerButton::MIDDLE,
            GLFW_MOUSE_BUTTON_4 => PointerButton::BACK,
            GLFW_MOUSE_BUTTON_5 => PointerButton::FORWARD,
            default => null,
        };

        $pointer = $this->watched[$id]['pointer'] ?? null;

        // GLFW's button callback carries no position: the press is where its cursor callback last put
        // the pointer, which is where it was when the press happened. Before that callback has said
        // anything, GLFW is asked where the cursor is now.
        $at = ($pointer && !$this->watched[$id]['placed']) ? $this->watched[$id]['window']->cursor() : null;

        if($at)
        {
            $pointer->moved($at[0], $at[1]);
        }

        if($pointerButton)
        {
            $pointer?->button($pointerButton, $action == GLFW_PRESS);
        }
    }

    protected function cursor(int $id, float $x, float $y): void
    {
        if(isset($this->watched[$id]))
        {
            $this->watched[$id]['placed'] = true;
            $this->watched[$id]['pointer']?->moved($x, $y);
        }
    }

    protected function snapshot(int $jid, \GLFWgamepadstate $state): GamepadSnapshot
    {
        $buttons = [];
        foreach([
            GLFW_GAMEPAD_BUTTON_A => GamepadButton::SOUTH,
            GLFW_GAMEPAD_BUTTON_B => GamepadButton::EAST,
            GLFW_GAMEPAD_BUTTON_X => GamepadButton::WEST,
            GLFW_GAMEPAD_BUTTON_Y => GamepadButton::NORTH,
            GLFW_GAMEPAD_BUTTON_BACK => GamepadButton::BACK,
            GLFW_GAMEPAD_BUTTON_GUIDE => GamepadButton::GUIDE,
            GLFW_GAMEPAD_BUTTON_START => GamepadButton::START,
            GLFW_GAMEPAD_BUTTON_LEFT_THUMB => GamepadButton::LEFT_STICK,
            GLFW_GAMEPAD_BUTTON_RIGHT_THUMB => GamepadButton::RIGHT_STICK,
            GLFW_GAMEPAD_BUTTON_LEFT_BUMPER => GamepadButton::LEFT_SHOULDER,
            GLFW_GAMEPAD_BUTTON_RIGHT_BUMPER => GamepadButton::RIGHT_SHOULDER,
            GLFW_GAMEPAD_BUTTON_DPAD_UP => GamepadButton::DPAD_UP,
            GLFW_GAMEPAD_BUTTON_DPAD_DOWN => GamepadButton::DPAD_DOWN,
            GLFW_GAMEPAD_BUTTON_DPAD_LEFT => GamepadButton::DPAD_LEFT,
            GLFW_GAMEPAD_BUTTON_DPAD_RIGHT => GamepadButton::DPAD_RIGHT,
        ] as $glfw => $button)
        {
            $buttons[$button->value] = ($state->buttons[$glfw] ?? GLFW_RELEASE) == GLFW_PRESS;
        }

        $axes = [];
        foreach([
            GLFW_GAMEPAD_AXIS_LEFT_X => GamepadAxis::LEFT_X,
            GLFW_GAMEPAD_AXIS_LEFT_Y => GamepadAxis::LEFT_Y,
            GLFW_GAMEPAD_AXIS_RIGHT_X => GamepadAxis::RIGHT_X,
            GLFW_GAMEPAD_AXIS_RIGHT_Y => GamepadAxis::RIGHT_Y,
        ] as $glfw => $axis)
        {
            $axes[$axis->value] = (float) ($state->axes[$glfw] ?? 0.0);
        }

        foreach([GLFW_GAMEPAD_AXIS_LEFT_TRIGGER => GamepadAxis::LEFT_TRIGGER, GLFW_GAMEPAD_AXIS_RIGHT_TRIGGER => GamepadAxis::RIGHT_TRIGGER] as $glfw => $axis)
        {
            $axes[$axis->value] = (((float) ($state->axes[$glfw] ?? -1.0)) + 1.0) / 2.0;
        }

        return new GamepadSnapshot("glfw-{$jid}", glfwGetGamepadName($jid) ?? "glfw-{$jid}", $buttons, $axes);
    }
}
