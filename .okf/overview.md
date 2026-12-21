---
type: Package
title: jovian/topside-glfw
description: GLFW connection for venusian/topside 0.12 — identity, requires, classes, container binding, logging.
resource: composer.json
tags: [glfw, window-stage, package]
status: draft
generated: { by: claude-fable/5.2, at: 2026-12-09T22:25:00Z }
sources:
  - id: composer
    resource: composer.json
    title: Package manifest
  - id: bridge
    resource: src/Windowing/GLFWWindowBridge.php
    title: GLFWWindowBridge
  - id: api
    resource: src/Windowing/GLFWWindowingAPI.php
    title: GLFWWindowingAPI
  - id: provider
    resource: src/Providers/GLFWServiceProvider.php
    title: GLFWServiceProvider
---

# Identity

| Field | Value |
|---|---|
| Composer | `jovian/topside-glfw` **0.12.0**, alias `dev-main` → `0.12.x-dev` |
| PHP | `~8.4.27\|\|^8.5.12` |
| Namespace | `Jovian\WindowStages\GLFW\` → `src/` |
| Provider | `Providers\GLFWServiceProvider` (`extra.venusian.providers`) |
| Container | `GLFWWindowBridge` singleton, alias `window-bridge:glfw` |

# Requires

Split components only.[^composer]

| Package | Why |
|---|---|
| `ext-glfw` ^0.12.0 | the GLFW bindings every call in `GLFWWindowingAPI` goes to |
| `ext-mbstring` | typed Unicode characters |
| `venusian-surface/input` ^0.12.0 | the input driver manager |
| `venusian-surface/contracts` ^0.12.0 | a `venusian/topside` component: the windowing and drawing contracts, value objects and states |
| `venusian-surface/drawing` ^0.12.0 | a `venusian/topside` component: `PixelSurface`, `ShaderSurface` |
| `venusian-surface/windowing` ^0.12.0 | a `venusian/topside` component: the base classes the bridge, its API, its windows and any sleeper extend |
| `venusian-voyager/contracts` ^0.12.0 | a `venusian/framework` component: `FrameworkCore`, `LoopResource` |
| `venusian-voyager/nuts-and-bolts` ^0.12.0 | a `venusian/framework` component: `ServiceProvider`, `device_os_family()` |

The `venusian-surface/*` floor is 0.12.0: the components published before it hold other classes under the same names.

# Classes

| Class | Role |
|---|---|
| `Windowing\GLFWWindowBridge` | extends `Surface\Windowing\WindowingLibraryConnectionBridge`; `bringOnline()` / `takeOffline()` |
| `Windowing\GLFWWindowingAPI` | extends `Surface\Windowing\WindowingAPI`; wraps native window and event calls |
| `Providers\GLFWServiceProvider` | merges and publishes the config, binds the bridge |
| `Actions\macOS\RemoveDockIcon` | takes the process out of the Dock on a Mac with ext-appkit loaded |
| `Windowing\GLFWWindow` | a staged window; implements `OutputsPixels`, shows a pixel surface's frames through its `PixelOutput`, hears GLFW's close request, reads focus, sets the title |
| `Windowing\Outputs\PixelOutput` | how a window shows pixel memory through the graphics API it was made for; `output()` answers null, or why nothing was shown, which the window logs |
| `Windowing\Outputs\OpenGLPixelOutput` | a texture each changed rectangle is uploaded into from the memory's address, blitted flipped to the back buffer and swapped; desktop OpenGL 3.2 core on macOS (`GL_BGRA`), OpenGL ES 3.0 through EGL on Linux (`GL_BGRA_EXT`), the dialect ext-opengl binds |
| `Windowing\Outputs\VulkanPixelOutput` | a device buffer the changed rows are written into by `vkCmdUpdateBuffer`, copied into a frame image, blitted into the acquired swapchain image and presented; the present never waits for the display where the surface has mailbox or immediate; a frame it could not show is followed by one written whole |

`GLFWWindowingAPI`:[^api]

| Method | Does |
|---|---|
| `useLibdecor(bool)` | `glfwInitHint(GLFW_WAYLAND_LIBDECOR, ...)` before GLFW starts |
| `init()` | `glfwInit()`, after `glfwInitVulkanLoader()` with ext-vulkan's loader when ext-vulkan is loaded |
| `isInitialized()` | whether GLFW is running |
| `terminate()` | `glfwTerminate()`; `true` when GLFW is left stopped |
| `lastError()` | the description `glfwGetError()` gives |

# Container

`GLFWServiceProvider::register()` → `registerSingleton(GLFWWindowBridge::class, ...)`, `alias(GLFWWindowBridge::class, 'window-bridge:glfw')`.[^provider] `app('window-bridge:glfw')` → the bridge, built with the application.

# Config

`config/glfw.php`, merged under `window-stages.libraries.glfw`, publish tag `surface-config`:

| Key | Default | Does |
|---|---|---|
| `opengl` | `[]` | the desktop OpenGL context a shader surface naming `opengl` asks for |
| `pixels` | `env('GLFW_PIXELS_API', 'opengl')` | the graphics API a pixel surface's frames are shown through: `opengl` or `vulkan`; any other name is refused before a window is made |
| `libdecor` | `false` | whether GLFW on Wayland draws title bars through libdecor, GLFW's own default; off because libdecor's GTK 3 plugin deadlocks a PHP that loads ext-gtk's GTK 4. Off, the compositor draws them, and one that draws none leaves GLFW's plain frame with no title or buttons |

# Errors

The bridge throws nothing of its own: `bringOnline()` and `takeOffline()` answer `bool`.[^bridge] A `false` is logged as a warning through the application's `log` service; what each one carries: [connecting](connecting.md).

# Related

* [connecting](connecting.md) · [testing](runbooks/testing.md)

[^composer]: Package manifest
[^bridge]: GLFWWindowBridge
[^api]: GLFWWindowingAPI
[^provider]: GLFWServiceProvider
