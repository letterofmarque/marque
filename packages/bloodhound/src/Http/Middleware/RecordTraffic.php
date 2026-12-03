<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Marque\Bloodhound\Http\Controllers\ScrapeController;
use Marque\Bloodhound\Services\TrafficRecorder;
use Marque\Bloodhound\Support\RefusalCode;
use Marque\Bloodhound\Support\Refuse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Counts every announce and scrape for the traffic figures (Job #394).
 *
 * The counting is in terminate(), which runs after the response has been
 * sent (under PHP-FPM, after fastcgi_finish_request), so the client never
 * waits on it. Every exit is seen here, including refusals added later.
 *
 * A refusal is told apart by its body: threepio's error response is the only
 * shape that starts with a `failure reason`, and bencoded dictionary keys are
 * sorted, so no answered response begins that way. Its code is the one
 * Refuse::with() tagged the request with.
 */
class RecordTraffic
{
    public const ANSWERED_BY = 'bloodhound.answered_by';

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        // By controller rather than route name or path: the paths are the
        // operator's, and the catch-all routes for malformed keys are unnamed.
        $kind = $request->route()?->getControllerClass() === ScrapeController::class ? 'scrape' : 'announce';

        $refused = str_starts_with((string) $response->getContent(), 'd14:failure reason');
        $answeredBy = $request->attributes->get(self::ANSWERED_BY);

        app(TrafficRecorder::class)->record(
            kind: $kind,
            refusal: $refused ? (Refuse::codeOf($request) ?? RefusalCode::Unclassified) : null,
            ip: $refused ? null : ($answeredBy['ip'] ?? null),
            member: $refused ? null : ($answeredBy['member'] ?? null),
        );
    }
}
