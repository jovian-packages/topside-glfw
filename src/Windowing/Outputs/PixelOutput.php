<?php

namespace Jovian\WindowStages\GLFW\Windowing\Outputs;

use Surface\Contracts\Drawing\PixelMemory;

/**
 * How a GLFW window shows pixel memory. GLFW has no call that takes pixels, so a window staged for a pixel
 * surface shows them through the graphics API it was made for.
 */
interface PixelOutput
{
    /**
     * Whether this output can be made for the window GLFW is about to make; the reason it cannot otherwise.
     */
    public function unsuited(): ?string;

    /**
     * Sets GLFW's hints for the window this output shows on. GLFW's hints are already at their defaults.
     */
    public function hint(): void;

    /**
     * Shows the changed rectangles of a $width x $height ARGB8888 frame, each as [left, top, right, bottom]
     * in whole pixels, every one inside the frame; empty shows the whole frame. Answers once the memory is
     * no longer read: null when the frame is shown, the reason it is not otherwise.
     *
     * @param list<array{int, int, int, int}> $rects
     */
    public function output(\GLFWwindow $window, PixelMemory $pixels, int $width, int $height, array $rects): ?string;

    /**
     * Lets go of everything made for the window, while the window is still there.
     */
    public function release(\GLFWwindow $window): void;
}
