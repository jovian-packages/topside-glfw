# Agent guidance — jovian/topside-glfw

1. Start with [the knowledge index](.okf/index.md). Check Topside's Windowing, Drawing and Input contracts before changing the provider or bridge.
2. Preserve the single bridge registered under `window-bridge:glfw`. Input must use that same bridge. Keep dependencies on native extensions and Surface and Voyager components. Keep sibling Jovian packages out of runtime, tests and CI.
3. Queue surfaces before staging. Preserve attachment, resize, partial presentation, close requests and detachment across both pixel backends. Keep native handles within their owning process. Stop the wake thread before terminating GLFW.
4. Use [the test runbook](.okf/runbooks/testing.md). Work in a disposable copy and run window-bearing files separately. Get Angel's go-ahead before opening windows on the Mac. Keep tests independent of the attached controllers, monitor scale and machine speed.
5. Preserve the three Ubuntu jobs and workspace release checks. Verify native modules before Composer. Keep OpenGL and Vulkan readback active under Xvfb. Only the thread-specific loop tests may skip on NTS.
6. Update the README and relevant notes when configuration or behaviour changes. Review SECURITY.md when input handling or native ownership changes.
