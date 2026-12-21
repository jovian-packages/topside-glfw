---
type: Runbook
title: Testing
description: Verify GLFW lifecycle, loop resources, input and surface presentation in separate PHP processes.
tags: [testing, pest, glfw]
status: draft
generated: { by: codex, at: 2026-12-21T18:16:33+00:00 }
---

# Setup

Use a graphical session with GLFW 3.4. Load mbstring and the 0.12 series of glfw, posi, opengl and vulkan. The standalone loop needs epoll on Linux or kqueue on macOS for its descriptor. Load parallel on ZTS to exercise thread wakeups. The five sleeper tests skip on NTS.

Start in the package root. Use a fresh workbench for each PHP version. Keep the published Composer constraints intact.

```bash
workbench="$(mktemp -d)"
cp -R composer.json src config tests "$workbench/"
cd "$workbench"
composer update --prefer-stable --no-interaction --no-progress
composer check-platform-reqs
```

# Window-free checks

These files initialize the real library and exercise the event loop without staging a window.

```bash
php -d memory_limit=128M vendor/bin/pest --ci tests/Unit/GLFWWindowingAPITest.php tests/Unit/GLFWWindowBridgeTest.php tests/Unit/GLFWLoopResourceTest.php
```

# Window checks

Get Angel's go-ahead before opening windows on the Mac. Run each file alone, once. Each stages one real window. The OpenGL and Vulkan tests read back full and partial frames, resize the window and check detachment. Use a Vulkan driver that supports window presentation.

```bash
for file in tests/Unit/GLFWWindowTest.php tests/Unit/GLFWBorderlessWindowTest.php tests/Feature/*Test.php; do
    php -d memory_limit=128M vendor/bin/pest --ci --fail-on-skipped "$file" || break
done
```

Discard the temporary copy after testing.

# CI

[tests.yml](../../.github/workflows/tests.yml) runs PHP 8.4, 8.5 and 8.6 on Ubuntu 24.04. It builds GLFW 3.4, installs the Vulkan headers required by the extension and checks all five native modules before Composer. Each test file runs under Xvfb with Mesa. The OpenGL repository is named `open-gl` and its module is `opengl`.

Each job checks for an exact successful default-branch push on pushes to main. An inconclusive lookup runs fresh tests. Manual runs and pull requests run the full suite. Branch-only push triggers exclude tags.
