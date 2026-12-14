<?php

namespace Jovian\WindowStages\GLFW\Windowing\Outputs;

use Surface\Contracts\Drawing\PixelMemory;

/**
 * Shows pixel memory through a Vulkan swapchain on the surface GLFW makes for the window. The frame lives
 * on the device twice: in a buffer laid out as the memory is, and in an image. Each frame, the rows the
 * changed rectangles cover are written into the buffer by vkCmdUpdateBuffer, which every device has and
 * which reads the memory as the command is recorded; the rectangles are copied from the buffer into the
 * image; the image is blitted into the swapchain image just acquired, and that image is presented.
 *
 * A present never waits for the display: mailbox is chosen, then immediate, and FIFO only where a surface
 * has neither, so the application's loop paces its frames as it does through OpenGL.
 */
class VulkanPixelOutput implements PixelOutput
{
    private ?\VkInstance $instance = null;

    private ?\VkSurfaceKHR $surface = null;

    private ?\VkPhysicalDevice $physical = null;

    private ?\VkDevice $device = null;

    private ?\VkQueue $queue = null;

    private int $family = 0;

    private ?\VkCommandPool $pool = null;

    private ?\VkCommandBuffer $commands = null;

    private ?\VkFence $fence = null;

    private ?\VkSemaphore $acquired = null;

    /** @var list<\VkSemaphore> one per swapchain image, signalled when its frame is ready to present */
    private array $rendered = [];

    private ?\VkSwapchainKHR $swapchain = null;

    /** @var list<\VkImage> */
    private array $images = [];

    private int $swapchainWidth = 0;

    private int $swapchainHeight = 0;

    private ?\VkBuffer $buffer = null;

    private ?\VkImage $frame = null;

    /** @var list<\VkDeviceMemory> */
    private array $memories = [];

    private bool $frameLaidOut = false;

    private int $width = 0;

    private int $height = 0;

    private int $pitch = 0;

    private bool $stale = false;

    /**
     * Whether the frame image lacks a frame it was handed, so the next one is written whole.
     */
    private bool $missed = true;

    /**
     * Whether the device took no commands, so everything is let go and made again for the next frame.
     */
    private bool $lost = false;

    public function unsuited(): ?string
    {
        return match(true) {
            !extension_loaded('vulkan') => 'ext-vulkan is not loaded',
            !glfwVulkanSupported() => 'GLFW found no Vulkan loader and driver',
            default => null,
        };
    }

    public function hint(): void
    {
        glfwWindowHint(GLFW_CLIENT_API, GLFW_NO_API);
    }

    public function output(\GLFWwindow $window, PixelMemory $pixels, int $width, int $height, array $rects): ?string
    {
        if($this->lost)
        {
            $this->release($window);
        }

        $whole = [[0, 0, $width, $height]];
        $refusal = $this->device ? null : $this->open($window);

        if(is_null($refusal) && (($width != $this->width) || ($height != $this->height) || ($pixels->pitch != $this->pitch)))
        {
            $refusal = $this->reallocate($width, $height, $pixels->pitch);
            $this->stale = true;
        }

        if(is_null($refusal) && ($this->stale || is_null($this->swapchain)))
        {
            $refusal = $this->rebuild($width, $height);
        }

        if(is_null($refusal))
        {
            $refusal = $this->show($pixels, ($this->missed || ($rects === [])) ? $whole : $rects);

            if($refusal && $this->stale && !$this->lost)
            {
                $refusal = $this->rebuild($width, $height) ?? $this->show($pixels, $whole);
            }
        }

        $this->missed = !is_null($refusal);

        return $refusal;
    }

    public function release(\GLFWwindow $window): void
    {
        if($this->device)
        {
            vkDeviceWaitIdle($this->device);
            $this->releaseFrame();
            $this->releaseSwapchain();
            vkDestroySemaphore($this->device, $this->acquired, 0);
            vkDestroyFence($this->device, $this->fence, 0);
            vkDestroyCommandPool($this->device, $this->pool, 0);
            vkDestroyDevice($this->device, 0);
        }

        if($this->instance)
        {
            vkDestroySurfaceKHR($this->instance, $this->surface, 0);
            vkDestroyInstance($this->instance, 0);
        }

        [$this->instance, $this->surface, $this->physical, $this->device, $this->queue] = [null, null, null, null, null];
        [$this->pool, $this->commands, $this->fence, $this->acquired] = [null, null, null, null];
        [$this->stale, $this->lost] = [false, false];
    }

    /**
     * Records the frame's commands, submits them once the swapchain image is acquired, and presents it.
     * A swapchain that is out of date is marked stale, for the output to make again; any other refusal
     * to acquire, and commands the queue does not take, mark the device lost.
     *
     * @param list<array{int, int, int, int}> $rects
     */
    private function show(PixelMemory $pixels, array $rects): ?string
    {
        vkWaitForFences($this->device, 1, [$this->fence], true, PHP_INT_MAX);
        $acquire = vkAcquireNextImageKHR($this->device, $this->swapchain, PHP_INT_MAX, $this->acquired, null, $index);

        if(!in_array($acquire, [VK_SUCCESS, VK_SUBOPTIMAL_KHR], true))
        {
            $this->stale = true;
            $this->lost = $acquire != VK_ERROR_OUT_OF_DATE_KHR;

            return "Vulkan acquired no swapchain image, VkResult {$acquire}";
        }

        vkResetFences($this->device, 1, [$this->fence]);
        vkResetCommandBuffer($this->commands, 0);
        $begin = new \VkCommandBufferBeginInfo();
        $begin->flags = VK_COMMAND_BUFFER_USAGE_ONE_TIME_SUBMIT_BIT;
        vkBeginCommandBuffer($this->commands, $begin);

        $this->recordUpload($pixels, $rects);
        $this->recordBlit($this->images[$index]);

        vkEndCommandBuffer($this->commands);
        $submit = new \VkSubmitInfo();
        $submit->waitSemaphoreCount = 1;
        $submit->pWaitSemaphores = [$this->acquired];
        $submit->pWaitDstStageMask = [VK_PIPELINE_STAGE_TRANSFER_BIT];
        $submit->commandBufferCount = 1;
        $submit->pCommandBuffers = [$this->commands];
        $submit->signalSemaphoreCount = 1;
        $submit->pSignalSemaphores = [$this->rendered[$index]];
        $submitted = vkQueueSubmit($this->queue, 1, [$submit], $this->fence);

        if($submitted != VK_SUCCESS)
        {
            $this->lost = true;

            return "Vulkan's queue took no commands, VkResult {$submitted}";
        }

        $present = new \VkPresentInfoKHR();
        $present->waitSemaphoreCount = 1;
        $present->pWaitSemaphores = [$this->rendered[$index]];
        $present->swapchainCount = 1;
        $present->pSwapchains = [$this->swapchain];
        $present->pImageIndices = [$index];
        $presented = vkQueuePresentKHR($this->queue, $present);
        $this->stale = ($acquire == VK_SUBOPTIMAL_KHR) || ($presented != VK_SUCCESS);

        return in_array($presented, [VK_SUCCESS, VK_SUBOPTIMAL_KHR], true) ? null : "Vulkan presented nothing, VkResult {$presented}";
    }

    /**
     * Writes the rows each rectangle covers into the buffer, in pieces of the 65536 bytes one
     * vkCmdUpdateBuffer may carry, then copies each rectangle from the buffer into the frame image.
     *
     * @param list<array{int, int, int, int}> $rects
     */
    private function recordUpload(PixelMemory $pixels, array $rects): void
    {
        $copies = [];

        foreach($rects as [$left, $top, $right, $bottom])
        {
            $end = $bottom * $this->pitch;

            for($offset = $top * $this->pitch; $offset < $end; $offset += 65536)
            {
                vkCmdUpdateBuffer($this->commands, $this->buffer, $offset, min(65536, $end - $offset), $pixels->address + $offset);
            }

            $copy = new \VkBufferImageCopy();
            $copy->bufferOffset = ($top * $this->pitch) + ($left * 4);
            $copy->bufferRowLength = intdiv($this->pitch, 4);
            $copy->imageSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
            $copy->imageSubresource->layerCount = 1;
            [$copy->imageOffset->x, $copy->imageOffset->y] = [$left, $top];
            [$copy->imageExtent->width, $copy->imageExtent->height, $copy->imageExtent->depth] = [$right - $left, $bottom - $top, 1];
            $copies[] = $copy;
        }

        $written = new \VkBufferMemoryBarrier();
        $written->srcAccessMask = VK_ACCESS_TRANSFER_WRITE_BIT;
        $written->dstAccessMask = VK_ACCESS_TRANSFER_READ_BIT;
        $written->srcQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $written->dstQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $written->buffer = $this->buffer;
        $written->size = VK_WHOLE_SIZE;
        $image = $this->barrier($this->frame, $this->frameLaidOut ? VK_IMAGE_LAYOUT_GENERAL : VK_IMAGE_LAYOUT_UNDEFINED, VK_IMAGE_LAYOUT_GENERAL, VK_ACCESS_TRANSFER_READ_BIT, VK_ACCESS_TRANSFER_WRITE_BIT);
        vkCmdPipelineBarrier($this->commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT, 0, 0, [], 1, [$written], 1, [$image]);
        vkCmdCopyBufferToImage($this->commands, $this->buffer, $this->frame, VK_IMAGE_LAYOUT_GENERAL, count($copies), $copies);
        $this->frameLaidOut = true;
    }

    /**
     * Blits the whole frame image into the swapchain image and readies that image to be presented.
     */
    private function recordBlit(\VkImage $target): void
    {
        $copied = $this->barrier($this->frame, VK_IMAGE_LAYOUT_GENERAL, VK_IMAGE_LAYOUT_GENERAL, VK_ACCESS_TRANSFER_WRITE_BIT, VK_ACCESS_TRANSFER_READ_BIT);
        $cleared = $this->barrier($target, VK_IMAGE_LAYOUT_UNDEFINED, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 0, VK_ACCESS_TRANSFER_WRITE_BIT);
        vkCmdPipelineBarrier($this->commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT, 0, 0, [], 0, [], 2, [$copied, $cleared]);

        $blit = new \VkImageBlit();
        $blit->srcSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $blit->srcSubresource->layerCount = 1;
        $blit->dstSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $blit->dstSubresource->layerCount = 1;
        $blit->srcOffsets = [$this->offset(0, 0, 0), $this->offset($this->width, $this->height, 1)];
        $blit->dstOffsets = [$this->offset(0, 0, 0), $this->offset($this->swapchainWidth, $this->swapchainHeight, 1)];
        vkCmdBlitImage($this->commands, $this->frame, VK_IMAGE_LAYOUT_GENERAL, $target, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 1, [$blit], VK_FILTER_NEAREST);

        $presentable = $this->barrier($target, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, VK_IMAGE_LAYOUT_PRESENT_SRC_KHR, VK_ACCESS_TRANSFER_WRITE_BIT, 0);
        vkCmdPipelineBarrier($this->commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_BOTTOM_OF_PIPE_BIT, 0, 0, [], 0, [], 1, [$presentable]);
    }

    /**
     * Makes the instance with the extensions GLFW needs, GLFW's surface on the window, and a device with
     * one queue that both transfers and presents to that surface. A GPU is chosen before a CPU device.
     */
    private function open(\GLFWwindow $window): ?string
    {
        $app = new \VkApplicationInfo();
        $app->pApplicationName = 'Venusian Topside';
        $app->apiVersion = VK_API_VERSION_1_1;
        $info = new \VkInstanceCreateInfo();
        $info->pApplicationInfo = $app;
        $extensions = glfwGetRequiredInstanceExtensions();

        if(in_array(VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME, $this->instanceExtensions(), true))
        {
            $extensions[] = VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME;
            $info->flags |= VK_INSTANCE_CREATE_ENUMERATE_PORTABILITY_BIT_KHR;
        }

        $info->ppEnabledExtensionNames = array_values(array_unique($extensions));
        $info->enabledExtensionCount = count($info->ppEnabledExtensionNames);
        $made = vkCreateInstance($info, 0, $instance);
        $refusal = ($made == VK_SUCCESS) ? null : "Vulkan made no instance, VkResult {$made}";

        if(is_null($refusal))
        {
            $this->instance = $instance;
            $made = glfwCreateWindowSurface($instance->pointer(), $window, 0, $surface);
            $refusal = (($made == VK_SUCCESS) && $surface) ? null : "GLFW made no Vulkan surface on the window, VkResult {$made}";
        }

        if(is_null($refusal))
        {
            $this->surface = \VkSurfaceKHR::fromPointer($surface);
            $refusal = match(true) {
                !$this->chooseDevice() => 'no Vulkan device presents to the window',
                !$this->makeDevice() => 'Vulkan made no device with a swapchain',
                default => null,
            };
        }

        if($refusal)
        {
            $this->release($window);
        }

        return $refusal;
    }

    private function chooseDevice(): bool
    {
        vkEnumeratePhysicalDevices($this->instance, $count, null);
        vkEnumeratePhysicalDevices($this->instance, $count, $devices);
        $chosen = [];

        foreach($devices ?? [] as $device)
        {
            vkGetPhysicalDeviceProperties($device, $properties);
            vkGetPhysicalDeviceQueueFamilyProperties($device, $familyCount, null);
            vkGetPhysicalDeviceQueueFamilyProperties($device, $familyCount, $list);

            foreach($list ?? [] as $family => $queue)
            {
                vkGetPhysicalDeviceSurfaceSupportKHR($device, $family, $this->surface, $presents);

                if($presents && ($queue->queueFlags & (VK_QUEUE_GRAPHICS_BIT | VK_QUEUE_TRANSFER_BIT)))
                {
                    $chosen[($properties->deviceType == VK_PHYSICAL_DEVICE_TYPE_CPU) ? 1 : 0] ??= [$device, $family];
                    break;
                }
            }
        }

        ksort($chosen);
        [$this->physical, $this->family] = reset($chosen) ?: [null, 0];

        return !is_null($this->physical);
    }

    private function makeDevice(): bool
    {
        $queue = new \VkDeviceQueueCreateInfo();
        $queue->queueFamilyIndex = $this->family;
        $queue->queueCount = 1;
        $queue->pQueuePriorities = [1.0];
        $info = new \VkDeviceCreateInfo();
        $info->queueCreateInfoCount = 1;
        $info->pQueueCreateInfos = [$queue];
        vkEnumerateDeviceExtensionProperties($this->physical, null, $count, null);
        vkEnumerateDeviceExtensionProperties($this->physical, null, $count, $available);
        $names = array_map(fn(\VkExtensionProperties $extension): string => $extension->extensionName, $available ?? []);
        $info->ppEnabledExtensionNames = in_array(VK_KHR_PORTABILITY_SUBSET_EXTENSION_NAME, $names, true)
            ? [VK_KHR_SWAPCHAIN_EXTENSION_NAME, VK_KHR_PORTABILITY_SUBSET_EXTENSION_NAME]
            : [VK_KHR_SWAPCHAIN_EXTENSION_NAME];
        $info->enabledExtensionCount = count($info->ppEnabledExtensionNames);
        $results = vkCreateDevice($this->physical, $info, 0, $device) == VK_SUCCESS;

        if($results)
        {
            $this->device = $device;
            vkGetDeviceQueue($device, $this->family, 0, $handed);
            $this->queue = $handed;
            $pool = new \VkCommandPoolCreateInfo();
            $pool->flags = VK_COMMAND_POOL_CREATE_RESET_COMMAND_BUFFER_BIT;
            $pool->queueFamilyIndex = $this->family;
            $fence = new \VkFenceCreateInfo();
            $fence->flags = VK_FENCE_CREATE_SIGNALED_BIT;
            $results = (vkCreateCommandPool($device, $pool, 0, $made) == VK_SUCCESS)
                && (vkCreateFence($device, $fence, 0, $signalled) == VK_SUCCESS)
                && (vkCreateSemaphore($device, new \VkSemaphoreCreateInfo(), 0, $semaphore) == VK_SUCCESS);
            [$this->pool, $this->fence, $this->acquired] = [$made ?? null, $signalled ?? null, $semaphore ?? null];
        }

        if($results)
        {
            $allocate = new \VkCommandBufferAllocateInfo();
            $allocate->commandPool = $this->pool;
            $allocate->level = VK_COMMAND_BUFFER_LEVEL_PRIMARY;
            $allocate->commandBufferCount = 1;
            $results = vkAllocateCommandBuffers($this->device, $allocate, $buffers) == VK_SUCCESS;
            $this->commands = $buffers[0] ?? null;
        }

        return $results;
    }

    /**
     * Makes the swapchain at the surface's size. Its format is a plain 8-bit one, BGRA before RGBA, so
     * the blit writes the frame's values unchanged.
     */
    private function rebuild(int $width, int $height): ?string
    {
        vkDeviceWaitIdle($this->device);
        vkGetPhysicalDeviceSurfaceCapabilitiesKHR($this->physical, $this->surface, $capabilities);
        vkGetPhysicalDeviceSurfaceFormatsKHR($this->physical, $this->surface, $count, null);
        vkGetPhysicalDeviceSurfaceFormatsKHR($this->physical, $this->surface, $count, $formats);
        vkGetPhysicalDeviceSurfacePresentModesKHR($this->physical, $this->surface, $count, null);
        vkGetPhysicalDeviceSurfacePresentModesKHR($this->physical, $this->surface, $count, $modes);
        $format = $this->format($formats ?? []);
        $extent = new \VkExtent2D();
        $fixed = $capabilities->currentExtent->width != 0xFFFFFFFF;
        $extent->width = $fixed ? $capabilities->currentExtent->width : max($capabilities->minImageExtent->width, min($capabilities->maxImageExtent->width, $width));
        $extent->height = $fixed ? $capabilities->currentExtent->height : max($capabilities->minImageExtent->height, min($capabilities->maxImageExtent->height, $height));
        $refusal = match(true) {
            is_null($format) => 'the window\'s Vulkan surface has no plain 8-bit BGRA or RGBA format',
            ($capabilities->supportedUsageFlags & VK_IMAGE_USAGE_TRANSFER_DST_BIT) == 0 => 'the window\'s Vulkan surface takes no blit',
            ($extent->width == 0) || ($extent->height == 0) => 'the window\'s Vulkan surface has no size',
            default => null,
        };

        if(is_null($refusal))
        {
            $info = new \VkSwapchainCreateInfoKHR();
            $info->surface = $this->surface;
            $info->minImageCount = ($capabilities->maxImageCount > 0) ? min($capabilities->minImageCount + 1, $capabilities->maxImageCount) : $capabilities->minImageCount + 1;
            $info->imageFormat = $format->format;
            $info->imageColorSpace = $format->colorSpace;
            $info->imageExtent = $extent;
            $info->imageArrayLayers = 1;
            $info->imageUsage = VK_IMAGE_USAGE_TRANSFER_DST_BIT;
            $info->preTransform = $capabilities->currentTransform;
            $info->compositeAlpha = $this->compositeAlpha($capabilities->supportedCompositeAlpha);
            $info->presentMode = $this->presentMode($modes ?? []);
            $info->clipped = true;
            $info->oldSwapchain = $this->swapchain;
            $made = vkCreateSwapchainKHR($this->device, $info, 0, $swapchain);
            $this->releaseSwapchain();

            if($made == VK_SUCCESS)
            {
                $this->swapchain = $swapchain;
                vkGetSwapchainImagesKHR($this->device, $swapchain, $count, null);
                vkGetSwapchainImagesKHR($this->device, $swapchain, $count, $images);
                $this->images = $images ?? [];
                [$this->swapchainWidth, $this->swapchainHeight] = [$extent->width, $extent->height];

                foreach($this->images as $image)
                {
                    vkCreateSemaphore($this->device, new \VkSemaphoreCreateInfo(), 0, $semaphore);
                    $this->rendered[] = $semaphore;
                }

                $this->stale = false;
            }
            else
            {
                $refusal = "Vulkan made no swapchain, VkResult {$made}";
            }
        }

        return $refusal;
    }

    /**
     * Makes the buffer and the image the frame lives in on the device, at its new size.
     */
    private function reallocate(int $width, int $height, int $pitch): ?string
    {
        vkDeviceWaitIdle($this->device);
        $this->releaseFrame();

        $buffer = new \VkBufferCreateInfo();
        $buffer->size = $pitch * $height;
        $buffer->usage = VK_BUFFER_USAGE_TRANSFER_DST_BIT | VK_BUFFER_USAGE_TRANSFER_SRC_BIT;
        $image = new \VkImageCreateInfo();
        $image->imageType = VK_IMAGE_TYPE_2D;
        $image->format = VK_FORMAT_B8G8R8A8_UNORM;
        [$image->extent->width, $image->extent->height, $image->extent->depth] = [$width, $height, 1];
        $image->mipLevels = 1;
        $image->arrayLayers = 1;
        $image->samples = VK_SAMPLE_COUNT_1_BIT;
        $image->tiling = VK_IMAGE_TILING_OPTIMAL;
        $image->usage = VK_IMAGE_USAGE_TRANSFER_DST_BIT | VK_IMAGE_USAGE_TRANSFER_SRC_BIT;
        $image->initialLayout = VK_IMAGE_LAYOUT_UNDEFINED;

        $results = (vkCreateBuffer($this->device, $buffer, 0, $made) == VK_SUCCESS)
            && (vkCreateImage($this->device, $image, 0, $frame) == VK_SUCCESS);
        [$this->buffer, $this->frame] = [$made ?? null, $frame ?? null];

        if($results)
        {
            vkGetBufferMemoryRequirements($this->device, $this->buffer, $forBuffer);
            vkGetImageMemoryRequirements($this->device, $this->frame, $forImage);
            $bufferMemory = $this->allocate($forBuffer);
            $imageMemory = $this->allocate($forImage);
            $results = $bufferMemory && $imageMemory
                && (vkBindBufferMemory($this->device, $this->buffer, $bufferMemory, 0) == VK_SUCCESS)
                && (vkBindImageMemory($this->device, $this->frame, $imageMemory, 0) == VK_SUCCESS);
        }

        if($results)
        {
            [$this->width, $this->height, $this->pitch, $this->frameLaidOut] = [$width, $height, $pitch, false];
        }
        else
        {
            $this->releaseFrame();
        }

        return $results ? null : "Vulkan's device has no room for a {$width} x {$height} frame";
    }

    private function allocate(\VkMemoryRequirements $requirements): ?\VkDeviceMemory
    {
        vkGetPhysicalDeviceMemoryProperties($this->physical, $properties);
        $memory = null;

        foreach([VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT, 0] as $wanted)
        {
            foreach($properties->memoryTypes as $index => $type)
            {
                if(is_null($memory) && ($index < $properties->memoryTypeCount) && ($requirements->memoryTypeBits & (1 << $index)) && (($type->propertyFlags & $wanted) == $wanted))
                {
                    $info = new \VkMemoryAllocateInfo();
                    $info->allocationSize = $requirements->size;
                    $info->memoryTypeIndex = $index;

                    if(vkAllocateMemory($this->device, $info, 0, $allocated) == VK_SUCCESS)
                    {
                        $memory = $allocated;
                        $this->memories[] = $allocated;
                    }
                }
            }
        }

        return $memory;
    }

    private function releaseFrame(): void
    {
        if($this->device)
        {
            vkDestroyImage($this->device, $this->frame, 0);
            vkDestroyBuffer($this->device, $this->buffer, 0);

            foreach($this->memories as $memory)
            {
                vkFreeMemory($this->device, $memory, 0);
            }
        }

        [$this->frame, $this->buffer, $this->memories, $this->width, $this->height, $this->pitch] = [null, null, [], 0, 0, 0];
        $this->missed = true;
    }

    private function releaseSwapchain(): void
    {
        if($this->device)
        {
            foreach($this->rendered as $semaphore)
            {
                vkDestroySemaphore($this->device, $semaphore, 0);
            }

            vkDestroySwapchainKHR($this->device, $this->swapchain, 0);
        }

        [$this->rendered, $this->images, $this->swapchain, $this->swapchainWidth, $this->swapchainHeight] = [[], [], null, 0, 0];
    }

    /**
     * @param list<\VkSurfaceFormatKHR> $formats
     */
    private function format(array $formats): ?\VkSurfaceFormatKHR
    {
        $chosen = null;

        foreach([VK_FORMAT_B8G8R8A8_UNORM, VK_FORMAT_R8G8B8A8_UNORM] as $wanted)
        {
            foreach($formats as $format)
            {
                $chosen ??= ($format->format == $wanted) ? $format : null;
            }
        }

        return $chosen;
    }

    /**
     * The mode that never holds a present for the display, where the surface has one; FIFO, which every
     * surface has, otherwise.
     *
     * @param list<int> $modes
     */
    private function presentMode(array $modes): int
    {
        return array_values(array_intersect([VK_PRESENT_MODE_MAILBOX_KHR, VK_PRESENT_MODE_IMMEDIATE_KHR], $modes))[0] ?? VK_PRESENT_MODE_FIFO_KHR;
    }

    private function compositeAlpha(int $supported): int
    {
        $chosen = VK_COMPOSITE_ALPHA_OPAQUE_BIT_KHR;

        foreach([VK_COMPOSITE_ALPHA_OPAQUE_BIT_KHR, VK_COMPOSITE_ALPHA_INHERIT_BIT_KHR, VK_COMPOSITE_ALPHA_PRE_MULTIPLIED_BIT_KHR, VK_COMPOSITE_ALPHA_POST_MULTIPLIED_BIT_KHR] as $bit)
        {
            if($supported & $bit)
            {
                $chosen = $bit;
                break;
            }
        }

        return $chosen;
    }

    private function barrier(\VkImage $image, int $old, int $new, int $srcAccess, int $dstAccess): \VkImageMemoryBarrier
    {
        $barrier = new \VkImageMemoryBarrier();
        $barrier->srcAccessMask = $srcAccess;
        $barrier->dstAccessMask = $dstAccess;
        $barrier->oldLayout = $old;
        $barrier->newLayout = $new;
        $barrier->srcQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->dstQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->image = $image;
        $barrier->subresourceRange->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $barrier->subresourceRange->levelCount = 1;
        $barrier->subresourceRange->layerCount = 1;

        return $barrier;
    }

    private function offset(int $x, int $y, int $z): \VkOffset3D
    {
        $offset = new \VkOffset3D();
        [$offset->x, $offset->y, $offset->z] = [$x, $y, $z];

        return $offset;
    }

    /**
     * @return list<string>
     */
    private function instanceExtensions(): array
    {
        vkEnumerateInstanceExtensionProperties(null, $count, null);
        vkEnumerateInstanceExtensionProperties(null, $count, $available);

        return array_map(fn(\VkExtensionProperties $extension): string => $extension->extensionName, $available ?? []);
    }
}
