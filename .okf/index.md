---
okf_version: "0.2"
---

# jovian/topside-glfw

GLFW for `venusian/topside` 0.12: a window stager. One bridge stages native windows, connects shader or pixel surfaces and delivers input. Pixel output uses OpenGL or Vulkan.

Read this index first, open only concepts task needs. Every concept `status: draft` until human verifies.

# Concepts

* [Package](overview.md) - GLFW connection for venusian/topside 0.12 — identity, requires, classes, container binding, logging.
* [Connecting](connecting.md) - bringOnline() and takeOffline(): what online means for GLFW, the process-wide mark, the Dock icon on macOS, what is logged.

* [Input](input.md) - GLFW's input driver: keys, text and the mouse through a window's callbacks, game controllers while online.

# Runbooks

* [Testing](runbooks/testing.md) - native dependencies, the three Ubuntu jobs and isolated window tests.

# Log

* [log.md](log.md)
