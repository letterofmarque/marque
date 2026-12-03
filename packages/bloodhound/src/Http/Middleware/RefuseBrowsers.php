<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Marque\Bloodhound\Support\RefusalCode;
use Marque\Bloodhound\Support\Refuse;
use Marque\Threepio\Http\Middleware\BlockBrowsers;

/**
 * threepio's BlockBrowsers, with its refusal counted as `browser` (Job #394).
 *
 * BlockBrowsers lives in threepio, shared with hound, so it refuses without
 * a code; on bloodhound's routes every browser or crawler opening an announce
 * URL would count as unclassified. This runs it and tags the request when it
 * stops there. BlockBrowsers is resolved from the container, so a test that
 * turns it off with withoutMiddleware(BlockBrowsers::class) still does.
 */
class RefuseBrowsers
{
    public function handle(Request $request, Closure $next): mixed
    {
        $passed = false;

        $response = app(BlockBrowsers::class)->handle($request, function (Request $request) use ($next, &$passed) {
            $passed = true;

            return $next($request);
        });

        if (! $passed) {
            $request->attributes->set(Refuse::ATTRIBUTE, RefusalCode::Browser);
        }

        return $response;
    }
}
