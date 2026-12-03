<?php

declare(strict_types=1);

namespace Marque\Skipper\Tests;

use Marque\Bloodhound\BloodhoundServiceProvider;
use Marque\Skipper\SkipperServiceProvider;
use Marque\Threepio\ThreepioServiceProvider;

// bloodhound installed, as a private tracker has it, for the Traffic screen
// skipper hosts on its behalf (Job #394). Its figures live in Redis and in
// tracker_traffic, so this boots bloodhound and runs its migrations.
abstract class TrafficTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        $providers = array_map(
            fn (string $provider) => $provider === WithoutBloodhoundProvider::class ? SkipperServiceProvider::class : $provider,
            parent::getPackageProviders($app),
        );

        return [...$providers, ThreepioServiceProvider::class, BloodhoundServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('threepio.redis.connection', 'default');
        $app['config']->set('threepio.redis.prefix', 'skipper_test:');
    }
}
