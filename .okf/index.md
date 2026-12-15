---
okf_version: "0.2"
---

# jovian/topside-glfw

GLFW for `venusian/topside` 0.11: a window stager. This phase: the library is started and terminated through one bridge; no window is opened yet.

Read this index first, open only concepts task needs. Every concept `status: draft` until human verifies.

# Concepts

* [Package](overview.md) - GLFW connection for venusian/topside 0.11 — identity, requires, classes, container binding, logging.
* [Connecting](connecting.md) - bringOnline() and takeOffline(): what online means for GLFW, the process-wide mark, the Dock icon on macOS, what is logged.

* [Input](input.md) - GLFW's input driver: keys, text and the mouse through a window's callbacks, game controllers while online.

# Runbooks

* [Testing](runbooks/testing.md) - the unit suite against the real library, a throwaway composer file with path repositories, Pest on ZTS.

# Log

* [log.md](log.md)
