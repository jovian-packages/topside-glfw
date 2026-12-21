---
type: Guide
title: Bringing GLFW online
description: bringOnline() and takeOffline() on GLFWWindowBridge — what online means for GLFW, the process-wide mark, the Dock icon on macOS, what is logged.
tags: [glfw, online, offline, dock, logging]
status: draft
generated: { by: claude-fable/5.2, at: 2026-12-09T22:25:00Z }
sources:
  - id: bridge
    resource: src/Windowing/GLFWWindowBridge.php
    title: GLFWWindowBridge
  - id: api
    resource: src/Windowing/GLFWWindowingAPI.php
    title: GLFWWindowingAPI
  - id: tests
    resource: tests/Unit/GLFWWindowBridgeTest.php
    title: bridge tests
  - id: dock
    resource: src/Actions/macOS/RemoveDockIcon.php
    title: RemoveDockIcon
---

# Online

`bringOnline()`:[^bridge]

1. Already online in this process → `true`, nothing called.
2. `init()` → `glfwInit()`.[^api] It takes no arguments, and answers success again on a running library.
3. `true` when it did; otherwise `false` and a warning carrying GLFW's error description.

GLFW has no call that says whether it is running. `isInitialized()` clears the error, calls `glfwGetPlatform()`, and reads whether the error left behind is `GLFW_NOT_INITIALIZED`.

# Offline

`takeOffline()` refuses while a window is staged. Otherwise it releases the sleeper and calls `terminate()`.[^bridge] `terminate()` → `glfwTerminate()`, which also closes every window GLFW still has; `true` → online mark cleared, `RemoveDockIcon` runs. A second `glfwTerminate()` does nothing.

`glfwInit()` works again after `glfwTerminate()`: online → offline → online works.[^tests]

# One mark for the process

GLFW is started once for the whole process. Whether it is online is kept by `WindowingLibraryConnectionBridge`, once per bridge class: `occupied()` reads it, `occupy()` writes it. Two `GLFWWindowBridge` objects give the same answer, and the second one's `bringOnline()` calls nothing.[^tests]

# Dock icon on macOS

`glfwInit()` makes the process a Dock application on macOS; `glfwTerminate()` leaves the icon. `takeOffline()` removes it through `RemoveDockIcon`.[^dock] The next `glfwInit()` brings it back with no call from the package (watched through `lsappinfo`, Darwin 24.4).

`RemoveDockIcon::run()` acts only when `device_os_family()` is `mac` and the appkit extension is loaded: it sets the shared `NSApplication` to the `PROHIBITED` activation policy and answers whether it reads back. Anywhere else it does nothing and answers `false`. The package does not require ext-appkit.[^dock]

# Logged

`logFailure()` on the base class: a `warning` through `app('log')`, when the application has one.[^bridge]

| Call | When it answers `false` | Context |
|---|---|---|
| `bringOnline()` | `glfwInit()` failed | `reason` |
| `takeOffline()` | A window is still staged | none |
| `takeOffline()` | GLFW still running after `terminate()` | `reason` |

# Related

* [overview](overview.md)

[^bridge]: GLFWWindowBridge
[^api]: GLFWWindowingAPI
[^tests]: bridge tests
[^dock]: RemoveDockIcon
