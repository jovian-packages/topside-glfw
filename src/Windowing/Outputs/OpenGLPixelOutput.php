<?php

namespace Jovian\WindowStages\GLFW\Windowing\Outputs;

use Surface\Contracts\Drawing\PixelMemory;

/**
 * Shows pixel memory through the OpenGL context GLFW makes with the window. The frame lives in a texture:
 * each changed rectangle is uploaded into it from the memory's address, the texture is blitted to the
 * window's back buffer upside down, since OpenGL's rows run bottom-up, and the buffers are swapped.
 *
 * The context is the dialect ext-opengl binds: desktop OpenGL through CGL on macOS, where the texture
 * takes BGRA as GL_BGRA, and OpenGL ES 3.0 through EGL on Linux, where it takes BGRA as GL_BGRA_EXT
 * from GL_EXT_texture_format_BGRA8888.
 */
class OpenGLPixelOutput implements PixelOutput
{
    private int $texture = 0;

    private int $framebuffer = 0;

    private int $width = 0;

    private int $height = 0;

    /**
     * @param array{major?: int, minor?: int, profile?: string, forward_compatible?: bool} $context the
     *        desktop context config asks for; empty asks for the 3.2 core context, since GLFW's default
     *        on macOS is OpenGL 2.1, which has no framebuffer blit
     */
    public function __construct(private readonly array $context = []) {}

    public function unsuited(): ?string
    {
        return extension_loaded('opengl') ? null : 'ext-opengl is not loaded';
    }

    public function hint(): void
    {
        if($this->embedded())
        {
            glfwWindowHint(GLFW_CLIENT_API, GLFW_OPENGL_ES_API);
            glfwWindowHint(GLFW_CONTEXT_CREATION_API, GLFW_EGL_CONTEXT_API);
            glfwWindowHint(GLFW_CONTEXT_VERSION_MAJOR, 3);
            glfwWindowHint(GLFW_CONTEXT_VERSION_MINOR, 0);

            return;
        }

        $context = ($this->context === [])
            ? ['major' => 3, 'minor' => 2, 'profile' => 'core', 'forward_compatible' => true]
            : $this->context;

        glfwWindowHint(GLFW_CLIENT_API, GLFW_OPENGL_API);

        if(isset($context['major']))
        {
            glfwWindowHint(GLFW_CONTEXT_VERSION_MAJOR, (int) $context['major']);
            glfwWindowHint(GLFW_CONTEXT_VERSION_MINOR, (int) ($context['minor'] ?? 0));
        }

        if(isset($context['profile']))
        {
            glfwWindowHint(GLFW_OPENGL_PROFILE, $context['profile'] == 'core' ? GLFW_OPENGL_CORE_PROFILE : GLFW_OPENGL_COMPAT_PROFILE);
        }

        if(isset($context['forward_compatible']))
        {
            glfwWindowHint(GLFW_OPENGL_FORWARD_COMPAT, $context['forward_compatible'] ? GLFW_TRUE : GLFW_FALSE);
        }
    }

    public function output(\GLFWwindow $window, PixelMemory $pixels, int $width, int $height, array $rects): ?string
    {
        glfwMakeContextCurrent($window);

        if($this->embedded() && !glfwExtensionSupported('GL_EXT_texture_format_BGRA8888'))
        {
            return 'its OpenGL ES takes no BGRA texture, lacking GL_EXT_texture_format_BGRA8888';
        }

        if(($width != $this->width) || ($height != $this->height))
        {
            $this->reallocate($width, $height);
            $rects = [];
        }

        glPixelStorei(GL_UNPACK_ALIGNMENT, 4);
        glPixelStorei(GL_UNPACK_ROW_LENGTH, intdiv($pixels->pitch, 4));
        glBindTexture(GL_TEXTURE_2D, $this->texture);

        foreach(($rects === []) ? [[0, 0, $width, $height]] : $rects as [$left, $top, $right, $bottom])
        {
            glTexSubImage2D(GL_TEXTURE_2D, 0, $left, $top, $right - $left, $bottom - $top, $this->bgra(), GL_UNSIGNED_BYTE, $pixels->address + ($top * $pixels->pitch) + ($left * 4));
        }

        glPixelStorei(GL_UNPACK_ROW_LENGTH, 0);
        glBindFramebuffer(GL_READ_FRAMEBUFFER, $this->framebuffer);
        glBindFramebuffer(GL_DRAW_FRAMEBUFFER, 0);
        glBlitFramebuffer(0, 0, $width, $height, 0, $height, $width, 0, GL_COLOR_BUFFER_BIT, GL_NEAREST);
        glBindFramebuffer(GL_READ_FRAMEBUFFER, 0);
        $error = glGetError();
        glfwSwapBuffers($window);

        return ($error == GL_NO_ERROR) ? null : sprintf('OpenGL answered error 0x%04X', $error);
    }

    public function release(\GLFWwindow $window): void
    {
        if($this->texture)
        {
            glfwMakeContextCurrent($window);
            glDeleteFramebuffers(1, [$this->framebuffer]);
            glDeleteTextures(1, [$this->texture]);
            glfwMakeContextCurrent(null);
        }

        [$this->texture, $this->framebuffer, $this->width, $this->height] = [0, 0, 0, 0];
    }

    /**
     * Makes the texture the frame lives in at its new size, and the framebuffer the blit reads it through.
     * The swap interval is 0, so a swap never holds the application's loop for the display.
     */
    private function reallocate(int $width, int $height): void
    {
        if($this->texture == 0)
        {
            glfwSwapInterval(0);
            glGenTextures(1, $textures);
            glGenFramebuffers(1, $framebuffers);
            [$this->texture, $this->framebuffer] = [$textures[0], $framebuffers[0]];
        }

        glBindTexture(GL_TEXTURE_2D, $this->texture);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, GL_NEAREST);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, GL_NEAREST);
        glTexImage2D(GL_TEXTURE_2D, 0, $this->embedded() ? GL_BGRA_EXT : GL_RGBA8, $width, $height, 0, $this->bgra(), GL_UNSIGNED_BYTE, null);
        glBindFramebuffer(GL_READ_FRAMEBUFFER, $this->framebuffer);
        glFramebufferTexture2D(GL_READ_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $this->texture, 0);
        glBindFramebuffer(GL_READ_FRAMEBUFFER, 0);
        [$this->width, $this->height] = [$width, $height];
    }

    /**
     * Whether ext-opengl binds OpenGL ES through EGL, as it does on Linux, rather than desktop OpenGL.
     */
    private function embedded(): bool
    {
        return function_exists('eglGetCurrentContext');
    }

    /**
     * The format the frame's BGRA bytes are uploaded as, in the dialect's own name.
     */
    private function bgra(): int
    {
        return $this->embedded() ? GL_BGRA_EXT : GL_BGRA;
    }
}
