<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Http\Controllers;

use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Marque\Bloodhound\Services\AnnounceKeyProvisioner;
use Marque\Bloodhound\Services\AnnounceService;
use Marque\Bloodhound\Support\AnnounceRouting;
use Marque\Bloodhound\Support\RefusalCode;
use Marque\Bloodhound\Support\Refuse;
use Marque\Threepio\Support\PeerAddresses;
use Marque\Threepio\Support\RawQuery;
use Marque\Threepio\Support\TrackerResponse;
use Marque\Trove\Contracts\UserInterface;
use Marque\Trove\Models\Torrent;

class AnnounceController extends Controller
{
    public function __construct(
        private readonly AnnounceService $announceService,
    ) {}

    /**
     * Handle announce request.
     *
     * URL shape is configurable (`bloodhound.routes`): the key is either a path
     * segment — /announce/<key> — or a query parameter, ?passkey=<key>. In path
     * mode the router has already vetted the key against the configured pattern
     * and a malformed one never arrives here. In query mode nothing has, so the
     * check below is the only one, which is why it is not redundant.
     *
     * The parameter is optional because in query mode the route declares none.
     */
    public function __invoke(Request $request, ?string $announceKey = null): Response
    {
        // The endpoint the request came in on (Job #109): its own key source
        // and pattern, never another endpoint's.
        $endpoint = AnnounceRouting::forRequest($request);

        // A legacy endpoint's transform reshapes the request first (Job #109);
        // everything below sees the reshaped one.
        $request = $endpoint->transform($request);
        $announceKey = $endpoint->keyFromRequest($request, $announceKey);

        // Absent entirely (query mode, parameter missing) or malformed. Both are
        // a bencoded failure with HTTP 200, the shape every other tracker error
        // uses — clients surface the reason rather than reporting a dead tracker.
        if ($announceKey === null || ! $endpoint->matches($announceKey)) {
            return Refuse::with(RefusalCode::InvalidKey, 'Invalid announce key');
        }

        // The endpoint's transform finds the member if it can (and may
        // provision one a migration hasn't brought over yet); otherwise the
        // native lookup by key. One or the other, never both (Job #109).
        $user = $endpoint->resolveUser($request) ?? $this->findUserByAnnounceKey($announceKey);
        if ($user === null) {
            return Refuse::with(RefusalCode::UnknownKey, 'Unknown announce key');
        }

        // Check if user is enabled
        if (! $this->isUserEnabled($user)) {
            return Refuse::with(RefusalCode::AccountDisabled, 'Account disabled');
        }

        // Validate required parameters
        $validation = $this->validateRequest($request);
        if ($validation !== null) {
            return $validation;
        }

        // Get info_hash and find torrent
        $infoHash = $this->parseInfoHash(RawQuery::of($request)->first('info_hash') ?? '');
        if ($infoHash === null) {
            return Refuse::with(RefusalCode::BadRequest, 'Invalid info_hash');
        }

        $torrent = Torrent::where('info_hash', $infoHash)->first();
        if ($torrent === null) {
            return Refuse::with(RefusalCode::UnregisteredTorrent, 'Torrent not registered');
        }

        // Check if torrent is banned
        if ($torrent->banned ?? false) {
            return Refuse::with(RefusalCode::BannedTorrent, 'Torrent is banned');
        }

        // Get peer_id
        $peerId = (string) RawQuery::of($request)->first('peer_id');
        if (strlen($peerId) !== 20) {
            return Refuse::with(RefusalCode::BadRequest, 'Invalid peer_id length');
        }

        // Parse numeric parameters
        $port = (int) $request->get('port', 0);
        $uploaded = (int) $request->get('uploaded', 0);
        $downloaded = (int) $request->get('downloaded', 0);
        $left = (int) $request->get('left', 0);
        $numWant = (int) ($request->get('numwant') ?? $request->get('num_want') ?? 50);
        $compact = $request->get('compact', '1') === '1';
        $event = $request->get('event');

        // Get IP (use X-Forwarded-For if behind proxy, with validation)
        $ip = $this->getClientIp($request);
        if ($ip === null) {
            return Refuse::with(RefusalCode::BadRequest, 'Invalid IP');
        }

        $declined = $this->declinedFamily($ip, $torrent, $compact);
        if ($declined !== null) {
            return $declined;
        }

        // Get user agent
        $userAgent = $request->userAgent() ?? '';

        [$ipv4, $ipv6] = $this->announcedAddresses($request, $ip);

        return $this->announceService->handle(
            user: $user,
            torrent: $torrent,
            peerId: $peerId,
            infoHash: $infoHash,
            ip: $ip,
            port: $port,
            uploaded: $uploaded,
            downloaded: $downloaded,
            left: $left,
            event: $event,
            userAgent: $userAgent,
            compact: $compact,
            numWant: $numWant,
            ipv4: $ipv4,
            ipv6: $ipv6,
        );
    }

    /**
     * An announce over an address family the operator has turned off
     * (`bloodhound.address_families`), answered rather than refused.
     *
     * A dual-stack client announces over both families, and a failure would
     * show it a red error for the one that is off. It gets an ordinary
     * response instead, with no peers, the torrent's stored counts and a
     * `warning message` (not BEP 3's, but the long-standing tracker key
     * clients show) saying which family the tracker takes, so a client
     * that has only the other family is told why it finds nobody. Nothing is
     * recorded, in the ledger or the swarm: the announce over the family that
     * is on carries the client's counters, cumulative as always. An event
     * sent only over the family that is off is lost; clients send events to
     * every endpoint.
     */
    private function declinedFamily(string $ip, Torrent $torrent, bool $compact): ?Response
    {
        $families = PeerAddresses::families(config('bloodhound.address_families', 'ipv4,ipv6'));

        if (in_array(PeerAddresses::family($ip), $families, true)) {
            return null;
        }

        return TrackerResponse::announce(
            peers: [],
            complete: (int) $torrent->seeders,
            incomplete: (int) $torrent->leechers,
            interval: (int) config('threepio.announce_interval', 1800),
            minInterval: (int) config('threepio.min_announce_interval', 300),
            compact: $compact,
            warning: 'This tracker accepts IPv'.$families[0].' announces only',
        );
    }

    /**
     * The addresses the client says it has besides the one it connected from
     * (BEP 7's `ipv4=` and `ipv6=`), so a dual-stack peer is handed out in
     * both families after one announce.
     *
     * Trusted by default (`bloodhound.trust_announced_addresses`): the
     * announcer is a member, and what they claimed goes in the ledger with
     * the announce. Each is held to the rule the connecting address is: the
     * right family, and public in production. Anything else is ignored, not
     * refused.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function announcedAddresses(Request $request, string $ip): array
    {
        if (! config('bloodhound.trust_announced_addresses', true)) {
            return [null, null];
        }

        $publicOnly = app()->environment('production');
        $connected = PeerAddresses::family($ip);
        $families = PeerAddresses::families(config('bloodhound.address_families', 'ipv4,ipv6'));

        // Only the family the announce didn't come over: the address it came
        // from is what the tracker saw, and a claim for that family is unused.
        // Never a family the operator has turned off.
        return [
            $connected === 4 || ! in_array(4, $families, true) ? null : PeerAddresses::announced($request->query('ipv4'), 4, $publicOnly),
            $connected === 6 || ! in_array(6, $families, true) ? null : PeerAddresses::announced($request->query('ipv6'), 6, $publicOnly),
        ];
    }

    /**
     * Find user by announce key.
     *
     * One statement: the key lookup is a subquery, so moving keys into
     * announce_keys added no query to the hot path. users.announce_key is
     * deprecated and deliberately not consulted (Spec #119).
     */
    private function findUserByAnnounceKey(string $announceKey): ?UserInterface
    {
        return app(AnnounceKeyProvisioner::class)->userForKey($announceKey);
    }

    /**
     * Check if user is enabled.
     *
     * Reads the attributes. This used to ask property_exists(), which is
     * always false for an Eloquent attribute, so every user counted as
     * enabled and a banned one kept announcing (found in Job #141).
     *
     * Only values that mean "not active" refuse: an app's own status column
     * can hold anything, and a value bloodhound doesn't recognise is not a
     * ban. The inactive set matches usarrs' UserStatus, without depending on
     * it.
     */
    private function isUserEnabled(UserInterface $user): bool
    {
        if (! method_exists($user, 'getAttribute')) {
            return true;
        }

        $enabled = $user->getAttribute('enabled');

        if ($enabled !== null && in_array($enabled, [false, 0, '0', 'no'], true)) {
            return false;
        }

        $status = $user->getAttribute('status');

        if ($status instanceof BackedEnum) {
            $status = $status->value;
        }

        return ! in_array($status, ['banned', 'disabled', 'pending'], true);
    }

    /**
     * Validate required request parameters.
     */
    private function validateRequest(Request $request): ?Response
    {
        $required = ['info_hash', 'peer_id', 'port', 'uploaded', 'downloaded', 'left'];

        // From the raw query string: info_hash and peer_id are binary, and
        // the trimmed copies in $request can be shorter, or empty, or gone.
        $raw = RawQuery::of($request);

        foreach ($required as $param) {
            if ($raw->first($param) === null && ! $request->has($param)) {
                return Refuse::with(RefusalCode::BadRequest, "Missing parameter: {$param}");
            }
        }

        // Validate port
        $port = (int) $request->get('port');
        if ($port <= 0 || $port > 65535) {
            return Refuse::with(RefusalCode::BadRequest, 'Invalid port');
        }

        return null;
    }

    /**
     * Parse info_hash from request (may be URL-encoded binary).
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

    /**
     * Get client IP address.
     */
    private function getClientIp(Request $request): ?string
    {
        // Get IP from request (Laravel handles X-Forwarded-For if trusted proxies configured)
        $ip = $request->ip();

        // Validate it's a proper IP
        if ($ip === null || ! filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }

        // A dual-stack listener reports an IPv4 client as ::ffff:a.b.c.d; it
        // is an IPv4 peer, and goes in `peers`, not `peers6`.
        $ip = PeerAddresses::normalise($ip);

        // Don't allow private/reserved IPs (unless in development)
        if (app()->environment('production')) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return null;
            }
        }

        return $ip;
    }
}
