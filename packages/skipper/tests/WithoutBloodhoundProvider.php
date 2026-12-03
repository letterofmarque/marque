<?php

declare(strict_types=1);

namespace Marque\Skipper\Tests;

use Marque\Skipper\SkipperServiceProvider;

// skipper as an install without bloodhound has it (a catalogue, or a public
// tracker on hound), which is what most of the suite asserts against.
// bloodhound is a dev dependency, so its classes exist here; this provider is
// told they don't. TrafficTestCase uses the real one, with bloodhound booted.
class WithoutBloodhoundProvider extends SkipperServiceProvider
{
    protected function bloodhoundInstalled(): bool
    {
        return false;
    }
}
