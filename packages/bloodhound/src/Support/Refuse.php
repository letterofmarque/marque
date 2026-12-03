<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Support;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Marque\Threepio\Support\TrackerResponse;

/**
 * The one way bloodhound refuses a tracker request (Job #394).
 *
 * Tags the current request with the refusal's code, for the traffic figures,
 * and returns the bencoded failure a client shows. A test fails if anything
 * in bloodhound calls TrackerResponse::error() directly, so a new refusal
 * can't go uncounted, or be counted as unclassified, without someone noticing.
 */
final class Refuse
{
    public const ATTRIBUTE = 'bloodhound.refusal';

    public static function with(RefusalCode $code, string $message): Response
    {
        app('request')->attributes->set(self::ATTRIBUTE, $code);

        return TrackerResponse::error($message);
    }

    /**
     * The code a request was refused with, if it was refused through with().
     */
    public static function codeOf(Request $request): ?RefusalCode
    {
        $code = $request->attributes->get(self::ATTRIBUTE);

        return $code instanceof RefusalCode ? $code : null;
    }
}
