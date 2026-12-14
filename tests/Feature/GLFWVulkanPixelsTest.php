<?php

use Psr\Log\AbstractLogger;
use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Drawing\PixelSurface;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Painting\PaintsMemory;
use Surface\Contracts\Windowing\WindowOptions;
use Surface\Contracts\Drawing\StateMachines\AttachmentStatus;
use Surface\Contracts\Windowing\StateMachines\ProvisioningStatus;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindowBridge;
use Jovian\WindowStages\GLFW\Windowing\Outputs\VulkanPixelOutput;

/*
 * One real window in the whole file, staged by its one test, which asserts everything on it.
 */

/**
 * An online bridge whose pixel surfaces show through Vulkan, over an application holding only config and
 * a logger that keeps what it is given.
 */
function vulkanPixelsBridge(): GLFWWindowBridge
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository(['window-stages' => ['libraries' => ['glfw' => ['pixels' => 'vulkan']]]]));
    $app->registerInstance('log', test()->log = new class extends AbstractLogger {
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = trim($message.' '.($context['reason'] ?? ''));
        }
    });

    $bridge = new GLFWWindowBridge($app);
    $bridge->bringOnline();

    return test()->bridge = $bridge;
}

/**
 * A painter's frame: memory of one colour held by ext-posi, at a pitch wider than its rows, and the
 * rectangles it repainted.
 */
function vulkanPainted(SurfaceGeometry $geometry, int $argb): PaintsMemory
{
    $pitch = ($geometry->width + 8) * 4;
    $address = posi_mem_alloc($pitch * $geometry->height);
    posi_mem_write($address, str_repeat(pack('V', $argb), intdiv($pitch * $geometry->height, 4)), 0);
    test()->buffers = [...test()->buffers, $address];

    return new class ($address, $pitch, $geometry) implements PaintsMemory {
        public array $changed = [];

        public function __construct(private int $address, private int $pitch, private SurfaceGeometry $geometry) {}

        public function memory(): ?PixelMemory
        {
            return new PixelMemory($this->address, $this->pitch);
        }

        public function geometry(): ?SurfaceGeometry
        {
            return $this->geometry;
        }

        public function formats(): array
        {
            return [PixelFormat::ARGB8888];
        }

        public function repainted(): array
        {
            return $this->changed;
        }
    };
}

/**
 * The BGRA bytes of the window's frame at ($x, $y), rows counted from the top as the painter's are,
 * copied out of the image the output keeps the frame in through a buffer the host can map.
 */
function vulkanShown(GLFWWindowBridge $bridge, int $x, int $y): string
{
    $output = (fn() => $this->pixels)->call($bridge->window('main'));
    [$device, $physical, $queue, $commands, $fence, $frame] = (fn() => [$this->device, $this->physical, $this->queue, $this->commands, $this->fence, $this->frame])->call($output);
    vkWaitForFences($device, 1, [$fence], true, PHP_INT_MAX);

    $info = new VkBufferCreateInfo();
    $info->size = 4;
    $info->usage = VK_BUFFER_USAGE_TRANSFER_DST_BIT;
    vkCreateBuffer($device, $info, 0, $buffer);
    vkGetBufferMemoryRequirements($device, $buffer, $requirements);
    vkGetPhysicalDeviceMemoryProperties($physical, $properties);
    $wanted = VK_MEMORY_PROPERTY_HOST_VISIBLE_BIT | VK_MEMORY_PROPERTY_HOST_COHERENT_BIT;
    $type = array_key_first(array_filter($properties->memoryTypes, fn($t, $i) => ($requirements->memoryTypeBits & (1 << $i)) && (($t->propertyFlags & $wanted) == $wanted), ARRAY_FILTER_USE_BOTH));
    $allocate = new VkMemoryAllocateInfo();
    $allocate->allocationSize = $requirements->size;
    $allocate->memoryTypeIndex = $type;
    vkAllocateMemory($device, $allocate, 0, $memory);
    vkBindBufferMemory($device, $buffer, $memory, 0);

    $copy = new VkBufferImageCopy();
    $copy->imageSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
    $copy->imageSubresource->layerCount = 1;
    [$copy->imageOffset->x, $copy->imageOffset->y] = [$x, $y];
    [$copy->imageExtent->width, $copy->imageExtent->height, $copy->imageExtent->depth] = [1, 1, 1];
    vkResetCommandBuffer($commands, 0);
    vkBeginCommandBuffer($commands, new VkCommandBufferBeginInfo());
    vkCmdCopyImageToBuffer($commands, $frame, VK_IMAGE_LAYOUT_GENERAL, $buffer, 1, [$copy]);
    vkEndCommandBuffer($commands);
    $submit = new VkSubmitInfo();
    $submit->commandBufferCount = 1;
    $submit->pCommandBuffers = [$commands];
    vkResetFences($device, 1, [$fence]);
    vkQueueSubmit($queue, 1, [$submit], $fence);
    vkWaitForFences($device, 1, [$fence], true, PHP_INT_MAX);
    vkMapMemory($device, $memory, 0, 4, 0, $mapped);
    $read = posi_mem_alloc(4);
    memcpy($read, $mapped, 4);
    $bytes = posi_mem_read($read, 4, 0);
    posi_mem_free($read);
    vkUnmapMemory($device, $memory);
    vkDestroyBuffer($device, $buffer, 0);
    vkFreeMemory($device, $memory, 0);

    return bin2hex($bytes);
}

beforeEach(function () {
    $this->buffers = [];
});

afterEach(function () {
    $this->bridge->window('main')->close();
    $this->bridge->takeOffline();

    foreach($this->buffers as $address)
    {
        posi_mem_free($address);
    }
});

it('shows a pixel surface through Vulkan: its format, whole and partial frames, title, focus, a close request, a new size and close()', function() {
    $bridge = vulkanPixelsBridge();
    $surface = new PixelSurface();
    $window = $bridge->window('main')->queueSurface($surface)->stage(new WindowOptions(width: 160, height: 120, title: 'pixels'));
    $bridge->commit();
    $native = (fn() => $this->window)->call($window);
    $geometry = $surface->geometry();

    expect($window->status())->toBe(ProvisioningStatus::STAGED, implode(' ', $this->log->records))
        ->and((fn() => $this->pixels)->call($window))->toBeInstanceOf(VulkanPixelOutput::class)
        ->and(glfwGetWindowAttrib($native, GLFW_CLIENT_API))->toBe(GLFW_NO_API)
        ->and($geometry->format)->toBe(PixelFormat::ARGB8888)
        ->and($surface->backing()->memory)->toBeNull();

    // The first frame is shown whole, then a second only in the rectangle it names, its edges widened to
    // the pixels they touch.
    $blue = vulkanPainted($geometry, 0xFF0000FF);

    expect($surface->present($blue))->toBeTrue(implode(' ', $this->log->records))
        ->and(vulkanShown($bridge, 0, 0))->toBe('ff0000ff')
        ->and(vulkanShown($bridge, $geometry->width - 1, $geometry->height - 1))->toBe('ff0000ff');

    $red = vulkanPainted($geometry, 0xFFFF0000);
    $red->changed = [new Rect(2.5, 3.0, 4.0, 5.0)];

    expect($surface->present($red))->toBeTrue(implode(' ', $this->log->records))
        ->and(vulkanShown($bridge, 2, 3))->toBe('0000ffff')
        ->and(vulkanShown($bridge, 6, 7))->toBe('0000ffff')
        ->and(vulkanShown($bridge, 7, 7))->toBe('ff0000ff')
        ->and(vulkanShown($bridge, 2, 8))->toBe('ff0000ff');

    // The title is set on the window GLFW made, focus is read from it, and GLFW's close request reaches
    // the window without GLFW's own close flag being left set.
    $window->setTitle('renamed');
    $requested = 0;
    $window->onCloseRequested(function() use (&$requested): void {
        $requested++;
    });
    $close = glfwSetWindowCloseCallback($native, null);
    glfwSetWindowCloseCallback($native, $close);
    $close($native);

    expect(glfwGetWindowTitle($native))->toBe('renamed')
        ->and($window->focused())->toBe(glfwGetWindowAttrib($native, GLFW_FOCUSED) == GLFW_TRUE)
        ->and($requested)->toBe(1)
        ->and(glfwWindowShouldClose($native))->toBe(GLFW_FALSE)
        ->and($window->status())->toBe(ProvisioningStatus::STAGED);

    // At a new size the frame and the swapchain are made again, and the first frame at that size is
    // shown whole whatever it names.
    // A window system may apply a new size later than it is asked for, as an X11 window manager does,
    // so the bridge commits until the surface has it.
    glfwSetWindowSize($native, 200, 150);

    for($waited = 0; ($waited < 40) && ($surface->geometry()->width == $geometry->width); $waited++)
    {
        usleep(50000);
        $bridge->commit();
    }

    $grown = $surface->geometry();
    $green = vulkanPainted($grown, 0xFF00FF00);
    $green->changed = [new Rect(0.0, 0.0, 1.0, 1.0)];

    expect([$grown->width, $grown->height])->not->toBe([$geometry->width, $geometry->height])
        ->and($surface->present($green))->toBeTrue(implode(' ', $this->log->records))
        ->and(vulkanShown($bridge, $grown->width - 1, $grown->height - 1))->toBe('00ff00ff');

    $window->close();

    expect($window->status())->toBe(ProvisioningStatus::UNPROVISIONED)
        ->and($surface->status())->toBe(AttachmentStatus::DETACHED)
        ->and((fn() => $this->pixels)->call($window))->toBeNull();
})->skip(! extension_loaded('posi') || ! extension_loaded('vulkan'), 'the test reads the frame back with ext-vulkan into memory it maps');
