# Security Policy

## Supported versions

Venusian is pre-1.0. No 0.x release receives security fixes or advisories. Fixes land in the
next release line. Security support starts with 1.0.

| Version | Security fixes |
|---------|----------------|
| < 1.0   | No             |

## Reporting a vulnerability

Please don't open a public issue for a security problem.

Use **Report a vulnerability** on this repository's **Security** tab to report it privately. If that isn't available, email **info@projectsaturnstudios.com**.

Include what you found, the affected version, and steps to reproduce. Reports are read and
weighed for the release line in development. Before 1.0 there is no response-time commitment.

## Security model

- **Window input.** The driver installs callbacks on watched GLFW windows. Typed characters, key events and pointer positions can contain sensitive information. Limit text entry to the intended window and avoid recording raw input in logs. Controller discovery is independent of keyboard focus.
- **Native handles.** A surface exposes process-local window and display handles. Use them only while attached. Discard stale handles when the window closes or its surface changes.
- **Pixel output.** OpenGL and Vulkan read from the caller's pixel memory. Check dimensions, pitch and buffer lifetime before presenting a frame. Never accept raw memory addresses from remote input.
- **Reproduction.** Include the PHP and extension versions, thread mode, window system, selected graphics API and driver. Substitute synthetic frames and input events for real user data.
