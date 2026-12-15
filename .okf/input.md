---
type: Module
title: Input
description: GLFW's input driver for topside's Input component — keys, typed characters and the mouse through a staged window's callbacks, and game controllers read as state while GLFW is online.
resource: src/Input/GLFWInput.php
tags: [glfw, input, keyboard, mouse, gamepad]
status: draft
generated: { by: claude-code/claude-opus-5-5, at: 2026-12-14T23:45:00Z }
sources:
  - id: driver
    resource: src/Input/GLFWInput.php
    title: GLFWInput
  - id: window
    resource: src/Windowing/GLFWWindow.php
    title: GLFWWindow
  - id: test
    resource: tests/Feature/GLFWInputTest.php
    title: GLFWInputTest
---

# The driver

`GLFWInput` implements topside's `WatchesKeyboards`, `WatchesPointers` and `ReadsGamepads`. The provider adds it to `Surface\Input\InputManager` as `glfw`, made with the container's `GLFWWindowBridge`.[^driver]

# Keys, text and the mouse

`GLFWWindow::listen()` sets the window's key, character, mouse button, cursor position and scroll callbacks, which GLFW calls from inside the bridge's event processing. Only a staged GLFW window of the same bridge is watched; the machine's keyboard is refused.[^window][^driver]

- **Keys by scancode.** GLFW's scancode is the platform's key code: macOS's on Cocoa, the X key code on X11, the kernel's code on Wayland (GLFW 3.4 `cocoa_window.m:567`, `x11_window.c:1262`, `wl_window.c:1786,1804`). So the key is topside's `Key::fromDarwin()` or `Key::fromLinux()`, and GLFW's US-layout key tokens are not used. GLFW reports a press of a held key as `GLFW_REPEAT` (`input.c:287-296`), the presses its Wayland repeat timer makes included.
- **Text.** GLFW always reports typed characters, so text entry is the driver's own: a character reaches the sink only while it is on. A codepoint with no UTF-8, such as a lone surrogate, is nothing. The package requires ext-mbstring for `mb_chr()`.
- **Buttons.** GLFW's button callback carries no position. A press is where the cursor callback last put the pointer, which is where it was when the press happened; `glfwGetCursorPos()`, which reads the cursor now, is asked only before that callback has said anything.
- **The callbacks are the driver's while it watches.** Watching sets the five; when neither device of a window is watched any more, the callbacks the window had before are put back.
- Cursor positions are GLFW's screen coordinates from the content area's corner; a wheel is notches.

# Game controllers

Read only while the bridge is online: GLFW notices a controller come and go only while its events are processed. Each joystick with a gamepad mapping is read with `glfwGetGamepadState()`; a trigger's −1…1 becomes 0…1. Ids are `glfw-<jid>`. Taken offline, GLFW reads no controllers, so each would read as gone; the kernel stops Input before the shell takes GLFW offline.[^driver]

# Tested

`GLFWInputTest` opens one window. On the Mac it sends key and mouse `NSEvent`s into GLFW's own window through ext-appkit; on Linux it calls the callbacks GLFW holds for the window, after taking them back from GLFW. It reads the state and mail, scrolling, release, and text with entry off. A refusal and the controller path open none. 3 passed on the Mac, fnk (Wayland, after ext-glfw was rebuilt there) and gamingpc (X11), 2026-12-14.[^test]

[^driver]: GLFWInput
[^window]: GLFWWindow
[^test]: GLFWInputTest
