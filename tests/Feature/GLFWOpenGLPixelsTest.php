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
use Jovian\WindowStages\GLFW\Windowing\Outputs\OpenGLPixelOutput;

/*
 * One real window in the whole file, staged by its one test, which asserts everything on it.
 */

/**
 * An online bridge whose pixel surfaces show through OpenGL, over an application holding only config and
 * a logger that keeps what it is given.
 */
function openGLPixelsBridge(): GLFWWindowBridge
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository(['window-stages' => ['libraries' => ['glfw' => ['pixels' => 'opengl']]]]));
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
function openGLPainted(SurfaceGeometry $geometry, int $argb): PaintsMemory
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
 * The BGRA bytes of the window's frame at ($x, $y), rows counted from the top as the painter's are, read
 * from the texture the output keeps the frame in as RGBA, which desktop OpenGL and OpenGL ES both read.
 */
function openGLShown(GLFWWindowBridge $bridge, int $x, int $y): string
{
    $window = $bridge->window('main');
    $framebuffer = (fn() => $this->framebuffer)->call((fn() => $this->pixels)->call($window));
    glfwMakeContextCurrent((fn() => $this->window)->call($window));
    glBindFramebuffer(GL_READ_FRAMEBUFFER, $framebuffer);
    $read = posi_mem_alloc(4);
    glReadPixels($x, $y, 1, 1, GL_RGBA, GL_UNSIGNED_BYTE, $read);
    glBindFramebuffer(GL_READ_FRAMEBUFFER, 0);
    $bytes = posi_mem_read($read, 4, 0);
    posi_mem_free($read);

    return bin2hex($bytes[2].$bytes[1].$bytes[0].$bytes[3]);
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

it('shows a pixel surface through OpenGL: its format, whole and partial frames, title, focus, a close request, a new size and close()', function() {
    $bridge = openGLPixelsBridge();
    $surface = new PixelSurface();
    $window = $bridge->window('main')->queueSurface($surface)->stage(new WindowOptions(width: 160, height: 120, title: 'pixels'));
    $bridge->commit();
    $native = (fn() => $this->window)->call($window);
    $geometry = $surface->geometry();

    expect($window->status())->toBe(ProvisioningStatus::STAGED, implode(' ', $this->log->records))
        ->and((fn() => $this->pixels)->call($window))->toBeInstanceOf(OpenGLPixelOutput::class)
        ->and(glfwGetWindowAttrib($native, GLFW_CLIENT_API))->toBe(function_exists('eglGetCurrentContext') ? GLFW_OPENGL_ES_API : GLFW_OPENGL_API)
        ->and($geometry->format)->toBe(PixelFormat::ARGB8888)
        ->and($surface->backing()->memory)->toBeNull();

    // The first frame is shown whole, then a second only in the rectangle it names, its edges widened to
    // the pixels they touch.
    $blue = openGLPainted($geometry, 0xFF0000FF);

    expect($surface->present($blue))->toBeTrue(implode(' ', $this->log->records))
        ->and(openGLShown($bridge, 0, 0))->toBe('ff0000ff')
        ->and(openGLShown($bridge, $geometry->width - 1, $geometry->height - 1))->toBe('ff0000ff');

    $red = openGLPainted($geometry, 0xFFFF0000);
    $red->changed = [new Rect(2.5, 3.0, 4.0, 5.0)];

    expect($surface->present($red))->toBeTrue(implode(' ', $this->log->records))
        ->and(openGLShown($bridge, 2, 3))->toBe('0000ffff')
        ->and(openGLShown($bridge, 6, 7))->toBe('0000ffff')
        ->and(openGLShown($bridge, 7, 7))->toBe('ff0000ff')
        ->and(openGLShown($bridge, 2, 8))->toBe('ff0000ff');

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

    // At a new size the texture is made again, and the first frame at that size is shown whole whatever
    // it names.
    // A window system may apply a new size later than it is asked for, as an X11 window manager does,
    // so the bridge commits until the surface has it.
    glfwSetWindowSize($native, 200, 150);

    for($waited = 0; ($waited < 40) && ($surface->geometry()->width == $geometry->width); $waited++)
    {
        usleep(50000);
        $bridge->commit();
    }

    $grown = $surface->geometry();
    $green = openGLPainted($grown, 0xFF00FF00);
    $green->changed = [new Rect(0.0, 0.0, 1.0, 1.0)];

    expect([$grown->width, $grown->height])->not->toBe([$geometry->width, $geometry->height])
        ->and($surface->present($green))->toBeTrue(implode(' ', $this->log->records))
        ->and(openGLShown($bridge, $grown->width - 1, $grown->height - 1))->toBe('00ff00ff');

    $window->close();

    expect($window->status())->toBe(ProvisioningStatus::UNPROVISIONED)
        ->and($surface->status())->toBe(AttachmentStatus::DETACHED)
        ->and((fn() => $this->pixels)->call($window))->toBeNull();
})->skip(! extension_loaded('posi') || ! extension_loaded('opengl'), 'the test reads the frame back with ext-opengl into memory from ext-posi');
