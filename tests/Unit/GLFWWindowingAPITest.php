<?php

use Jovian\WindowStages\GLFW\Windowing\GLFWWindowingAPI;

afterEach(function () {
    new GLFWWindowingAPI()->terminate();
});

it('returns false when calling isInitialized() before init()', function() {
    $api = new GLFWWindowingAPI();

    expect($api->isInitialized())->toBeFalse();
});

it('returns true when calling init()', function() {
    $api = new GLFWWindowingAPI();

    expect($api->init())->toBeTrue()
        ->and($api->isInitialized())->toBeTrue();
});

it('returns true when calling init() a second time', function() {
    $api = new GLFWWindowingAPI();
    $api->init();

    expect($api->init())->toBeTrue()
        ->and($api->isInitialized())->toBeTrue();
});

it('returns true when calling terminate() and leaves glfw stopped', function() {
    $api = new GLFWWindowingAPI();
    $api->init();

    expect($api->terminate())->toBeTrue()
        ->and($api->isInitialized())->toBeFalse()
        ->and($api->terminate())->toBeTrue();
});
