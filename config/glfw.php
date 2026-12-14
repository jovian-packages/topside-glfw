<?php

return [
    /*
    |----------------------------------------------------------------------
    | OpenGL Context
    |----------------------------------------------------------------------
    |
    | The context GLFW makes with a stage whose surface names opengl. What
    | is left out is GLFW's default: 'major' and 'minor' for the version,
    | 'profile' as 'core' or 'compat', and 'forward_compatible' as a bool.
    | On macOS GLFW refuses versions 3.0 and 3.1, and the compat profile
    | at version 3 or above.
    |
    */
    'opengl' => [],

    /*
    |----------------------------------------------------------------------
    | Pixel Surfaces
    |----------------------------------------------------------------------
    |
    | GLFW has no call that takes pixels, so a stage whose surface is a
    | pixel surface shows its frames through a graphics API: 'opengl', in
    | the context above, or 'vulkan', in a swapchain on GLFW's surface.
    |
    */
    'pixels' => env('GLFW_PIXELS_API', 'opengl'),

    /*
    |----------------------------------------------------------------------
    | Wayland Decorations
    |----------------------------------------------------------------------
    |
    | Whether GLFW on Wayland draws a window's title bar through libdecor,
    | which is GLFW's own default. It is off here because libdecor's GTK
    | plugin loads GTK 3, and a PHP that also loads ext-gtk holds GTK 4:
    | the two cannot share a process, and glfwCreateWindow() never returns.
    |
    | Off, GLFW asks the compositor to draw the title bar. A compositor
    | that draws none, as GNOME's does not, leaves GLFW's own plain frame,
    | which has no title and no buttons. Turn it on for such a desktop when
    | the PHP that runs the application does not load ext-gtk.
    |
    */
    'libdecor' => false,
];
