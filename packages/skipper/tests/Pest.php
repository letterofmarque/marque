<?php

declare(strict_types=1);

use Marque\Skipper\Tests\StaffPrefixTestCase;
use Marque\Skipper\Tests\TestCase;
use Marque\Skipper\Tests\TrafficTestCase;

pest()->extend(TestCase::class)->in('Feature');
pest()->extend(StaffPrefixTestCase::class)->in('StaffPrefix');

// Job #394: the Traffic screen, with bloodhound booted. The rest of the suite
// runs as an install without bloodhound (WithoutBloodhoundProvider).
pest()->extend(TrafficTestCase::class)->in('Traffic');
