<?php

namespace Jovian\WindowStages\GLFW\Actions\macOS;

use NSApplication;
use NSApplicationActivationPolicy;

class RemoveDockIcon
{
    public static function run(): bool
    {
        $results = false;
        if((device_os_family() == 'mac') && extension_loaded('appkit'))
        {
            $ns_app = NSApplication::sharedApplication();
            $ns_app->setActivationPolicy(NSApplicationActivationPolicy::PROHIBITED);

            $results = $ns_app->activationPolicy() == NSApplicationActivationPolicy::PROHIBITED;
        }

        return $results;
    }
}