<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Support;

/**
 * Why the tracker refused a request, as a fixed code (Job #394).
 *
 * The traffic figures count refusals by code, never by message: several
 * messages carry values (a port, a client version, ratio figures) and some
 * come from the operator's config, so counting by text would grow a bucket
 * per variation and break whenever a message is reworded.
 *
 * Every refusal in bloodhound goes through Refuse::with(), which takes one of
 * these. Unclassified is what a refusal that somehow carries no code is
 * counted as; nothing in bloodhound should ever produce it.
 */
enum RefusalCode: string
{
    case Browser = 'browser';
    case InvalidKey = 'invalid_key';
    case UnknownKey = 'unknown_key';
    case AccountDisabled = 'account_disabled';
    case BadRequest = 'bad_request';
    case UnregisteredTorrent = 'unregistered_torrent';
    case BannedTorrent = 'banned_torrent';
    case StorageNotDurable = 'storage_not_durable';
    case ClientNotAllowed = 'client_not_allowed';
    case PeerBusy = 'peer_busy';
    case PeerIdClash = 'peer_id_clash';
    case RatioPaused = 'ratio_paused';
    case TooFrequent = 'too_frequent';
    case PortBlacklisted = 'port_blacklisted';
    case Location = 'location';
    case ClientLimit = 'client_limit';
    case Unclassified = 'unclassified';
}
