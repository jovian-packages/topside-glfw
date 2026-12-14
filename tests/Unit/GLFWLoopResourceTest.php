<?php

use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Windowing\LibraryPoller;
use Surface\Windowing\ThreadWokenSleeper;
use Voyager\IOPools\Resources\WakeSource;
use Voyager\IOPools\Waiter\Wakes\Readable;
use Voyager\Workflows\Runtimes\LoopRuntime;
use Voyager\IOPools\WorkerPools\Thread\ThreadSupport;
use Voyager\Contracts\IOPools\LoopResources\Sleepable;
use Voyager\Contracts\IOPools\LoopResources\Tickable;
use Jovian\WindowStages\GLFW\Windowing\GLFWWindowBridge;

function glfwResourceBridge(): GLFWWindowBridge
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository([]));

    return test()->bridge = new GLFWWindowBridge($app);
}

function glfwLoopDescriptor(): int
{
    return LoopRuntime::standalone()->loop()->descriptor();
}

/**
 * Puts a resource on a real loop and has a child process write to a pipe the loop watches, 150ms in.
 * A two second loop timer is the only other thing that ends the loop's wait.
 *
 * @return float seconds until the loop heard the pipe
 */
function glfwHearsPipeAfter(object $resource): float
{
    $loop = LoopRuntime::standalone()->loop();

    $child = proc_open(['/bin/sh', '-c', 'sleep 0.15; printf x'], [1 => ['pipe', 'w']], $pipes);
    stream_set_blocking($pipes[1], false);

    $source = new class($pipes[1]) extends WakeSource {
        public ?float $woke = null;

        public function __construct(public mixed $stream) {}

        public function wakes(): array
        {
            return is_null($this->woke) ? [new Readable($this->stream)] : [];
        }

        public function woke(array $fired): void
        {
            $this->woke = microtime(true);
            fread($this->stream, 8);
        }
    };

    $loop->resource('library', $resource);
    $loop->resource('pipe', $source);
    $guard = $loop->at(2.0, function() {});
    $started = microtime(true);

    $loop->until(fn() => !is_null($source->woke));

    $loop->forget('pipe');
    $loop->forget('library');
    $guard->cancel();
    proc_close($child);

    return $source->woke - $started;
}

afterEach(function () {
    ThreadSupport::flush();

    if(isset($this->bridge))
    {
        $this->bridge->takeOffline();
        $this->bridge->forgetResource();
    }
});

it('makes a sleeper from factoryResource() when given a descriptor on a PHP that runs threads', function() {
    $resource = glfwResourceBridge()->factoryResource(glfwLoopDescriptor());

    expect(ThreadSupport::probe()->supported)->toBeTrue()
        ->and($resource)->toBeInstanceOf(ThreadWokenSleeper::class)
        ->and($resource)->toBeInstanceOf(Sleepable::class)
        ->and($resource->watching())->toBeFalse();
})->skip(fn() => !ThreadSupport::probe()->supported, 'this PHP cannot run a second thread');

it('makes a polled resource from factoryResource() when given no descriptor', function() {
    expect(glfwResourceBridge()->factoryResource())->toBeInstanceOf(LibraryPoller::class);
});

it('makes a polled resource from factoryResource() on a PHP that cannot run threads', function() {
    ThreadSupport::pretend(false, 'ext-parallel is not loaded');

    expect(glfwResourceBridge()->factoryResource(glfwLoopDescriptor()))->toBeInstanceOf(LibraryPoller::class);
});

it('commits the bridge every turn as a polled resource, and the loop keeps its own time', function() {
    $bridge = glfwResourceBridge();
    $bridge->bringOnline();
    $resource = $bridge->factoryResource();

    expect($resource)->toBeInstanceOf(Tickable::class)
        ->and(glfwHearsPipeAfter($resource))->toBeGreaterThan(0.1)->toBeLessThan(1.0)
        ->and($bridge->commit())->toBeTrue();
});

it('wakes with the loop while the library is online', function() {
    $bridge = glfwResourceBridge();
    $bridge->bringOnline();
    $resource = $bridge->factoryResource(glfwLoopDescriptor());

    expect(glfwHearsPipeAfter($resource))->toBeGreaterThan(0.1)->toBeLessThan(1.0)
        ->and($resource->watching())->toBeTrue();
})->skip(fn() => !ThreadSupport::probe()->supported, 'this PHP cannot run a second thread');

it('wakes with the loop while the library is offline, with no thread', function() {
    $resource = glfwResourceBridge()->factoryResource(glfwLoopDescriptor());

    expect(glfwHearsPipeAfter($resource))->toBeGreaterThan(0.1)->toBeLessThan(1.0)
        ->and($resource->watching())->toBeFalse();
})->skip(fn() => !ThreadSupport::probe()->supported, 'this PHP cannot run a second thread');

it('leaves glfw running when its wake thread ends', function() {
    $bridge = glfwResourceBridge();
    $bridge->bringOnline();
    $resource = $bridge->factoryResource(glfwLoopDescriptor());
    glfwHearsPipeAfter($resource);

    $resource->release();

    expect($resource->watching())->toBeFalse()
        ->and($bridge->api()->isInitialized())->toBeTrue()
        ->and($bridge->commit())->toBeTrue();
})->skip(fn() => !ThreadSupport::probe()->supported, 'this PHP cannot run a second thread');

it('ends its wake thread when the library goes offline and starts it again when it comes back', function() {
    $bridge = glfwResourceBridge();
    $bridge->bringOnline();
    $resource = $bridge->factoryResource(glfwLoopDescriptor());
    glfwHearsPipeAfter($resource);

    expect($resource->watching())->toBeTrue()
        ->and($bridge->takeOffline())->toBeTrue()
        ->and($resource->watching())->toBeFalse()
        ->and($bridge->bringOnline())->toBeTrue()
        ->and(glfwHearsPipeAfter($resource))->toBeGreaterThan(0.1)->toBeLessThan(1.0)
        ->and($resource->watching())->toBeTrue();
})->skip(fn() => !ThreadSupport::probe()->supported, 'this PHP cannot run a second thread');

it('hands back the same resource until the descriptor changes or the resource is forgotten', function() {
    $bridge = glfwResourceBridge();
    $descriptor = LoopRuntime::standalone()->loop()->descriptor();
    $another = $descriptor + 1;
    $resource = $bridge->factoryResource($descriptor);

    expect($bridge->factoryResource($descriptor))->toBe($resource)
        ->and($bridge->factoryResource($another))->not->toBe($resource);

    $resource = $bridge->factoryResource($another);
    $bridge->forgetResource();

    expect($bridge->factoryResource($another))->not->toBe($resource);
});
