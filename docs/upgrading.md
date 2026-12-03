# Upgrading Marque

Everything you need to catch up: what the suite requires, what shipped in each
release, and the ordered path from whatever you're on to current.

Marque's packages version independently (see [VERSIONING.md](../VERSIONING.md) for
the per-package contract), but people upgrade the *suite*, not a package in
isolation — and "which packages need to move together, and why" isn't answerable
from version numbers alone. This page is that answer.

Looking for *everything* rather than the curated story? The root
[CHANGELOG.md](../CHANGELOG.md) is a flat, dated feed of every release of every
package, including the small ones that never warranted a write-up.

## Requirements

**PHP 8.3+ and Laravel 13.** Composer enforces this — if your app doesn't meet it,
installing or upgrading any Marque package will refuse with a dependency conflict.

The Laravel floor has been 13 since [Marque 3.0](releases/3.0.md). The PHP floor
was 8.4 from 3.0 until Marque 5.1 **lowered** it to 8.3, which is Laravel 13's own
floor — nothing in Marque ever needed 8.4. Lowering a floor never breaks an existing
install, so there is nothing to do about this on an upgrade.

**If you already have any Marque package installed** and need to raise your Laravel
version too, upgrade Laravel and every Marque package you use **in one atomic
`composer require`**, not as two separate steps. See
[Marque 3.0's "What you need to do"](releases/3.0.md#what-you-need-to-do) for why —
the short version is that an old Marque package's own constraints block the new
Laravel version just as much as the new Marque version needs it, so there is no
working order to do it in two steps once anything is installed.

**A private tracker (bloodhound 8.0, Marque 9.0) also needs two things Composer can't
check:**

- **A Redis that persists and never evicts**: `appendonly yes` (with `appendfsync
  everysec`) and `maxmemory-policy noeviction`, on a database of its own. Bloodhound
  credits every announce against peer state held in Redis, so a Redis that restarts empty
  or evicts a key silently costs members their credit. In production bloodhound refuses
  announces until this is right, and `marque:install` refuses to install a private tracker
  without it. `php artisan bloodhound:check-redis` says what to set; a provider that makes
  the data durable without AOF can set `BLOODHOUND_REDIS_DURABILITY=attested` (the
  eviction policy is still checked). A public tracker (hound) is not held to this.
- **SQLite 3.33 or later**, if you run on SQLite: the aggregator's batched writes use
  `UPDATE ... FROM`, and an older SQLite fails with a syntax error rather than a clear
  refusal. On MySQL, MariaDB and PostgreSQL the supported versions are MySQL 8.4 (8.0
  deprecated), MariaDB 10.11 or 11.8, and PostgreSQL 15 to 18: see
  [VERSIONING.md](../VERSIONING.md#which-database-versions-are-supported).

## Releases

Newest first. Each links to the full write-up.

| Release | Date | Summary | Who's affected |
|---|---|---|---|
| [14.0](releases/14.0.md) ([usarrs steps](../packages/usarrs/README.md#upgrading-from-10x-to-110)) | 2026-11-15 | Only admins and the owner create invites by default (`invites.min_role`); allowances by role, admins and the owner unlimited by default (`invites.max_per_role`); the create page, button and dashboard panel follow one policy; expired invites stop using an allowance. Since 13.0, usarrs 10.1 also limits sign-up and auth mail and adds a captcha hook | sites where members invite each other (set `USARRS_INVITES_MIN_ROLE=user` to keep that); anyone who published usarrs' config or the Invites panel view |
| [13.0](releases/13.0.md) ([usarrs steps](../packages/usarrs/README.md#upgrading-from-9x-to-100)) | 2026-11-11 | Confirming it's you works for every member, whatever the auth driver, and guards OAuth connections, two-factor, recovery codes and email/password changes; members see and remove their OAuth connections; remember-me is a choice; invites can't be planted and the invite email works on OAuth sites | `socialite` and `magic_link` sites most; anyone who published usarrs views (six changed); anyone with their own links into OAuth; every site sending usarrs mail (now queued) |
| [12.0](releases/12.0.md) ([bloodhound steps](../packages/bloodhound/README.md#upgrading-from-10x-to-110)) | 2026-11-02 | IPv6 peers reach the swarm (`peers6`, dual-stack clients in both families, `ipv4=`/`ipv6=`); a tracker can take one address family only; dual-stack households aren't refused for switching families (ambiguous locations, flagged by default), with a daily account-sharing detector and a bindable `LocationJudge` | anyone running bloodhound (ambiguous locations are accepted and flagged; set `refuse` for 10.x's refusals, on 11.1.2 or later; `migrate` coming from 10.0); app code reading `announce_log` refusals directly; hound users upgrade with `-W` to get IPv6 peers |
| [11.0](releases/11.0.md) ([bloodhound steps](../packages/bloodhound/README.md#upgrading-from-9x-to-100)) | 2026-10-28 | An Owner role above Admin; every package records its staff actions; new `marque/bosun` keeps them, with the owner's Staff and Audit log screens; bans and role changes now save on a stock `User` model; the installer takes a preseed file | everyone: run `usarrs:owner` after upgrading; app code matching on roles or using `isAdmin()` as exactly-Admin; hand-written user models and interface implementations; scripted `bloodhound:standing` (needs `--by`) |
| [10.1](releases/10.1.md) | 2026-10-22 | Hit-and-run: a downloaded torrent is owed 72 hours of seeding or 1:1 on it; pre-warning, then strike; three strikes pause new downloading. Off on upgrade, on for a new private tracker; members see what they owe | nobody on upgrade; anyone who turns it on (a published `min_seedtime` of 86400 enforces 24 hours) |
| [10.0](releases/10.0.md) ([upgrade steps](../packages/bloodhound/README.md#upgrading-from-8x-to-90)) | 2026-10-22 | The ratio is enforced: members below `min_ratio` go on watch, then have new downloading paused until they recover (seeding never is); grace allowance, staff and per-member exemptions; members see their standing on the dashboard; a malformed announce key gets a reason by default | anyone running bloodhound, whose members go on watch after upgrading; guise/disguise must be 5.3 |
| [9.1](releases/9.1.md) | 2026-10-21 | From one real 6.0 → 9.0 upgrade: an app's own `/dashboard` no longer breaks every page and is reported; a stale published bloodhound config is reported; login returns to the page it was going to; every member can get an announce key; a tracker with no scheduler says so; seed and leech time on the dashboard; `FakeTorrent` for consumer tests | apps with their own `/dashboard`; bloodhound configs published before 2.0; installs that imported members |
| [9.0](releases/9.0.md) ([upgrade steps](../packages/bloodhound/README.md#upgrading-from-7x-to-80)) | 2026-10-20 | Bloodhound credits every announce when it arrives, bytes and seedtime alike, against a Redis that must persist and never evict; anti-cheat stops refusing legitimate clients; members register seedboxes and end their own sessions (screens in usarrs); a banned member's API token is refused | anyone running bloodhound, who must configure Redis before upgrading; hound users (`ip_limiting.max_per_ip` is replaced by `max_peers_per_torrent`, a cap per address per torrent) |
| [8.0](releases/8.0.md) | 2026-10-06 | Downloads carry each member's own announce URL around the untouched info dictionary; uploads must match the tracker's private-flag rule (bloodhound requires private, hound disallows it) | anyone running bloodhound or hound |
| [7.0](releases/7.0.md) | 2026-09-25 | Tracker data gets an owner: packages ask a declared contract instead of probing your User model; announce keys move to a bloodhound-owned table; tracker columns no longer mass-assignable | anyone running bloodhound; anyone reading `$user->announce_key` |
| [6.0](releases/6.0.md) | 2026-09-11 | Marque gets an admin panel (`marque/skipper`); `marque/ise` renamed to `marque/deck`; packages now declare their own nav entries and admin screens | anyone using guise, disguise, usarrs or parley |
| [5.2](releases/5.2.md) | 2026-09-09 | `marque/taxonomy` added — declare your catalogue's structure in YAML instead of hardcoding it | nobody negatively; optional new package |
| [5.1](releases/5.1.md) | 2026-09-04 | PHP floor lowered to 8.3, matching Laravel 13's own requirement | nobody negatively; unblocks Laravel 13 apps on PHP 8.3 |
| [5.0](releases/5.0.md) | 2026-09-03 | Ratio becomes durable and auditable; per-torrent access control; API reads now require auth by default | everyone — especially bloodhound and cennad users |
| [4.3](releases/4.3.md) | 2026-09-02 | usarrs registers email verification + password confirmation routes, fixing a lockout for unverified users | usarrs users only, especially anyone using `verified`/`password.confirm` middleware or the admin panel |
| [4.2](releases/4.2.md) | 2026-09-01 | usarrs requires Fortify; adds off-by-default 2FA and passkeys; closes a Fortify route collision | usarrs users only |
| [4.1](releases/4.1.md) | 2026-08-26 | Tracker `passkey` renamed to `announce_key` (avoids collision with Laravel's own WebAuthn passkeys) | bloodhound, usarrs users only |
| [4.0](releases/4.0.md) | 2026-08-20 | `marque/id` renamed to `marque/ise` (now `marque/deck`); squidink and parley added | guise, usarrs, disguise users; anyone wanting rich text/discussion |
| [3.0](releases/3.0.md) | 2026-08-13 | PHP 8.4 / Laravel 13 now required | everyone |

## The path, in order

Oldest first — the reverse of the table above, because this is the order you *read*
rather than the order things shipped. Start at whichever row matches the version
you're on and read down. If you don't know your version, `composer show marque/trove`
(or whichever package you have) tells you.

Two kinds of document appear here:

- **Release** — plain-language "what changed and why". Read these to understand why
  a version exists.
- **Guide** — the technical, step-by-step checklist for one breaking change. Read
  these when a release points you at one for the full mechanics.

⚠️ **Guide titles name a PACKAGE version, not the suite version.** "usarrs v6" is
usarrs' own major, which shipped as part of *suite* 4.2. The suite column says which
release each guide belongs to.

| # | Kind | Doc | Suite | What it covers |
|---|---|---|---|---|
| 1 | Guide | [v1 → v2](upgrade-guide-v2.md) | 2.0 | The package-lineup refactor (4 packages → the current split) |
| 2 | Release | [Marque 3.0](releases/3.0.md) | 3.0 | PHP 8.4 / Laravel 13 floor raise — see [Requirements](#requirements) above for the current floor |
| 3 | Release | [Marque 4.0](releases/4.0.md) | 4.0 | `marque/id` → `marque/ise` rename; squidink and parley added |
| 4 | Release | [Marque 4.1](releases/4.1.md) | 4.1 | Tracker `passkey` renamed to `announce_key` |
| 5 | Guide | [bloodhound v4 / usarrs v5](upgrade-guide-bloodhound-v4-usarrs-v5.md) | 4.1 | Technical checklist for the `announce_key` rename |
| 6 | Release | [Marque 4.2](releases/4.2.md) | 4.2 | usarrs requires Fortify; adds 2FA/passkeys; closes a Fortify route collision |
| 7 | Guide | [usarrs v6](upgrade-guide-usarrs-v6.md) | 4.2 | Technical checklist for the Fortify changes |
| 8 | Release | [Marque 4.3](releases/4.3.md) | 4.3 | usarrs registers email verification + password confirmation routes (fixes a lockout) |
| 9 | Release | [Marque 5.0](releases/5.0.md) | 5.0 | Durable, auditable ratio accounting; per-torrent access control; API reads require auth by default |
| 10 | Release | [Marque 5.1](releases/5.1.md) | 5.1 | PHP floor lowered to 8.3 (nothing to do; unblocks PHP 8.3 apps) |
| 11 | Release | [Marque 5.2](releases/5.2.md) | 5.2 | `marque/taxonomy` added — declare your catalogue's structure in YAML (nothing to do; optional new package) |
| 12 | Guide | [ise → deck](upgrade-guide-ise-to-deck.md) | 6.0 | `marque/ise` renamed to `marque/deck`; namespace, view namespace, config and published-config changes |
| 13 | Release | [Marque 6.0](releases/6.0.md) | 6.0 | The admin panel arrives; the shell rename ripples through every frontend package |
| 14 | Release | [Marque 7.0](releases/7.0.md) | 7.0 | The tracker stats contract; announce keys move to `announce_keys`; mass-assignment hole closed |
| 15 | Guide | [bloodhound v6 / usarrs v8](upgrade-guide-bloodhound-v6-usarrs-v8.md) | 7.0 | Technical checklist: stop reading `$user->announce_key`, removed trait methods, published usarrs views |
| 16 | Release | [Marque 8.0](releases/8.0.md) | 8.0 | Personalised downloads; private-flag rules on upload (set `*_PRIVATE_FLAG=allow` to keep the old behaviour) |
| 17 | Release | [Marque 9.0](releases/9.0.md) | 9.0 | Credit at announce time on a durable Redis; anti-cheat that doesn't refuse legitimate clients; seedboxes and members' sessions; hound's per-torrent IP cap |
| 18 | Guide | [bloodhound 7.x → 8.0](../packages/bloodhound/README.md#upgrading-from-7x-to-80) | 9.0 | Durable Redis first (production refuses announces without it), then config, migrate, the old Redis keys, and the optional history backfill |
| 19 | Release | [Marque 9.1](releases/9.1.md) | 9.1 | Your own `/dashboard`, a stale published bloodhound config, imported members' keys, the scheduler, and test fixtures |
| 20 | Release | [Marque 10.0](releases/10.0.md) | 10.0 | Ratio enforcement on by default: tell members, check the numbers, exempt, or `ratio_mode=off` |
| 21 | Guide | [bloodhound 8.x → 9.0](../packages/bloodhound/README.md#upgrading-from-8x-to-90) | 10.0 | What changes for members, the malformed-key default, upgrading guise/disguise together |
| 22 | Release | [Marque 10.1](releases/10.1.md) | 10.1 | Hit-and-run, off until you turn it on; check a published `min_seedtime` first |
| 23 | Release | [Marque 11.0](releases/11.0.md) | 11.0 | trove 5 and its dependants together, then `usarrs:owner`; check role matches in app code; optional `marque/bosun` |
| 24 | Guide | [bloodhound 9.x → 10.0](../packages/bloodhound/README.md#upgrading-from-9x-to-100) | 11.0 | trove ^5 alongside usarrs 9; `--by` on scripted exemptions |
| 25 | Release | [Marque 12.0](releases/12.0.md) | 12.0 | IPv6 peers, one-family trackers, and ambiguous locations: decide `ambiguous_locations` |
| 26 | Guide | [bloodhound 10.0 → 10.1](../packages/bloodhound/README.md#upgrading-to-101), then [10.x → 11.0](../packages/bloodhound/README.md#upgrading-from-10x-to-110) | 12.0 | `migrate` (10.1); `refuse` to keep 10.x's refusals (11.1.2 or later); `AnnounceLog::refused()` for app code reading the ledger; listen for the new `CheatDetected` types |
| 27 | Release | [Marque 13.0](releases/13.0.md) | 13.0 | Confirming it's you on every driver, connected accounts, remember-me, invite planting: republish changed views, run a queue worker |
| 28 | Guide | [usarrs 9.x → 10.0](../packages/usarrs/README.md#upgrading-from-9x-to-100) | 13.0 | The six views to republish, your own OAuth links, remember-me, queued mail, the new step-ups |
| 29 | Release | [Marque 14.0](releases/14.0.md) | 14.0 | Invites become admin-and-owner only by default: decide `invites.min_role` |
| 30 | Guide | [usarrs 10.x → 11.0](../packages/usarrs/README.md#upgrading-from-10x-to-110) | 14.0 | `min_role` and the way back to member invites, admin and owner allowances, a published config, the Invites panel view |

## Currently at 2.x or earlier?

Read [3.0](releases/3.0.md) first — it's the floor raise everything else builds on —
then work down the table in order. Each release doc says plainly whether it applies
to the packages you actually use.

## What's next

There's no fixed release cadence for the suite as a whole — packages still tag
individually whenever a finished feature is ready (see
[VERSIONING.md](../VERSIONING.md)). A new entry appears here whenever a change is
significant or breaking enough that someone upgrading needs the story behind it, not
just the version diff.
