---
type: Runbook
title: Testing
description: The unit suite against the real GLFW library, installed through a throwaway composer file beside local topside and framework copies.
tags: [testing, pest, glfw]
status: draft
generated: { by: claude-opus/5.5, at: 2026-12-10T22:30:00Z }
sources:
  - id: tests
    resource: tests/Unit/GLFWWindowBridgeTest.php
    title: bridge tests
  - id: api-tests
    resource: tests/Unit/GLFWWindowingAPITest.php
    title: API tests
  - id: composer
    resource: composer.json
    title: Package manifest
---

# Rule

No fake library: the suite calls GLFW through `ext-glfw`, in a session that can show windows. Each test terminates GLFW afterwards, so the next one starts with it stopped.[^tests]

The bridge is built with a bare `Voyager\Core\RenderedInstance` holding a config `Repository` and a logger that keeps what it is given, so a test reads back the warning a failed call logged.

# Run

`composer.json` keeps no path repository. While topside's `Surface\Windowing` classes are unreleased:

* Write `composer.run.json`: `composer.json` with the `venusian*` and `ext-*` constraints set to `*`, plus path repositories `../../venusian/topside` and `../../venusian/framework`.
* `COMPOSER=composer.run.json composer install` through the PHP that has `ext-glfw`.
* `zhp vendor/bin/pest tests/Unit` (10 passed on Homebrew PHP 8.4 ZTS, macOS, 2026-12-09).
* `tests/Unit/GLFWWindowTest.php` and `tests/Unit/GLFWBorderlessWindowTest.php` each open one real window in the whole file: the first stages a bordered, resizable window, the second stages one with neither borders nor edges to drag; every other test in them is refused before a window is made. Run each alone, once; on the Mac only with Angel's go-ahead. Both passed on x86_64 Ubuntu 24.04, X11, PHP 8.4 ZTS, 2026-12-10.
* `tests/Feature/GLFWDrawingSurfaceTest.php` opens one real window in the whole file: one test stages an `opengl` window and checks its client API, handle and size, then closes it; two refusals open none. Run it alone, once, on a Linux machine; on the Mac only with Angel's go-ahead (3 passed on x86_64 Ubuntu 24.04, X11, PHP 8.4 ZTS).
* After: delete `vendor/`, `composer.run.json` and its lock file.

# Related

* [overview](/overview.md) · [connecting](/connecting.md)

[^tests]: bridge tests
[^api-tests]: API tests
[^composer]: Package manifest
