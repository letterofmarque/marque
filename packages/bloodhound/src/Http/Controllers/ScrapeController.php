<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Marque\Bloodhound\Support\AnnounceRouting;
use Marque\Bloodhound\Support\RefusalCode;
use Marque\Bloodhound\Support\Refuse;
use Marque\Threepio\Services\PeerService;
use Marque\Threepio\Support\RawQuery;
use Marque\Threepio\Support\TrackerResponse;
use Marque\Trove\Models\Torrent;

class ScrapeController extends Controller
{
    public function __construct(
        private readonly PeerService $peerService,
    ) {}

    /**
     * Handle scrape request.
     *
     * Returns stats for one or more torrents. URL shape follows the same config
     * as announce (`bloodhound.routes`) — changing announce and not scrape is a
     * half-migration.
     *
     * The key is optional here, unlike announce: a public scrape is legitimate.
     * So an absent key is fine and only a PRESENT-but-malformed one is refused.
     */
    public function __invoke(Request $request, ?string $announceKey = null): Response
    {
        $endpoint = AnnounceRouting::forRequest($request);
        $request = $endpoint->transform($request);
        $announceKey = $endpoint->keyFromRequest($request, $announceKey);

        if ($announceKey !== null && ! $endpoint->matches($announceKey)) {
            return Refuse::with(RefusalCode::InvalidKey, 'Invalid announce key');
        }

        // Get info_hash(es) - can be single or multiple
        $infoHashes = $this->parseInfoHashes($request);

        if (empty($infoHashes)) {
            return Refuse::with(RefusalCode::BadRequest, 'Missing info_hash');
        }

        // Limit number of hashes to prevent abuse
        $maxHashes = 50;
        if (count($infoHashes) > $maxHashes) {
            $infoHashes = array_slice($infoHashes, 0, $maxHashes);
        }

        // Get stats for each torrent
        $files = [];

        foreach ($infoHashes as $infoHash) {
            $torrent = Torrent::where('info_hash', $infoHash)->first();

            if ($torrent === null) {
                continue; // Skip unknown torrents
            }

            // Get live peer counts from Redis
            $seeders = $this->peerService->getSeeders($torrent->id);
            $leechers = $this->peerService->getLeechers($torrent->id);

            $files[$infoHash] = [
                'complete' => $seeders,
                'downloaded' => $torrent->times_completed ?? 0,
                'incomplete' => $leechers,
            ];
        }

        return TrackerResponse::scrape($files);
    }

    /**
     * Parse info_hash(es) from request.
     *
     * Handles both single and multiple info_hash parameters.
     *
     * @return array<string>
     */
    private function parseInfoHashes(Request $request): array
    {
        $hashes = [];
        // Every value of a repeated key, from the raw query string: PHP keeps
        // only the last, and TrimStrings mangles binary ones (#11057).
        $rawHashes = RawQuery::of($request)->all('info_hash');

        foreach ($rawHashes as $rawHash) {
            $parsed = $this->parseInfoHash($rawHash);
            if ($parsed !== null) {
                $hashes[] = $parsed;
            }
        }

        return array_unique($hashes);
    }

    /**
     * Parse a single info_hash (may be binary or hex).
     */
    private function parseInfoHash(string $rawHash): ?string
    {
        // Check if already hex (40 chars)
        if (strlen($rawHash) === 40 && ctype_xdigit($rawHash)) {
            return strtolower($rawHash);
        }

        // Binary format (20 bytes) - convert to hex
        if (strlen($rawHash) === 20) {
            return strtolower(bin2hex($rawHash));
        }

        return null;
    }
}
