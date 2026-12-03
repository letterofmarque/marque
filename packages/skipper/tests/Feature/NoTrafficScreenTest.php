<?php

declare(strict_types=1);

use Marque\Trove\Registry\AdminScreenRegistry;

it('offers no Traffic screen without bloodhound', function () {
    expect(app(AdminScreenRegistry::class)->find('bloodhound-traffic'))->toBeNull();
});
