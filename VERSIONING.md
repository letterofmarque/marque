# Versioning Policy

Marque packages follow [Semantic Versioning](https://semver.org). Each package in
`packages/` is versioned and released independently, so one package on its eighth major
while another is still on its third is normal and expected.

This document is the contract. If you pin a constraint based on what is written here
and we break it, that is a bug in our release, not in your constraint.

## Choosing a constraint

| You want | Write | You get |
|----------|-------|---------|
| Conservative — patches only | `~3.0.0` | 3.0.1, 3.0.2 … never 3.1.0 |
| **Recommended** — features, no breakage | `^3.0` | 3.1.0, 3.4.2 … never 4.0.0 |
| Pre-release features, opt-in | `^3.1@beta` | 3.1.0-beta1 and later |
| Bleeding edge, no guarantees | `dev-main` | whatever is on main right now |

**A caret on the current major (`^3.0` in this table's example) is the right choice for
almost everyone**, and it is what `composer require` gives you by default. You receive new features and bug fixes automatically, and never
a breaking change without an explicit major bump on your side.

We cut minor releases **frequently** — a feature that is merged and green is usually
tagged the same day. You should not have to track `dev-main` to get a finished feature.

`dev-main` is for people developing against Marque itself. It is not a support channel,
it can break at any time, and no upgrade notes are written for it.

## What each bump means

### PATCH — 3.0.0 → 3.0.1

Backward compatible bug fixes. Safe to take without reading anything.

- Bug fixes that do not change documented behaviour
- Performance work with no API change
- Internal refactoring
- Dependency constraint widening (e.g. also allowing a new Laravel minor)
- Documentation and test-only changes

### MINOR — 3.0.0 → 3.1.0

New functionality, backward compatible. Safe to take, but read the changelog — there may
be new config keys or opt-in behaviour worth knowing about.

- New features, services, Livewire components, or Blade components
- New optional parameters (existing calls keep working)
- New config keys **with defaults that preserve current behaviour**
- New database columns that are nullable or defaulted
- New routes
- Deprecating something (announcing it — removal happens in the next major)

### MAJOR — 3.0.0 → 4.0.0

Anything that can break a working installation. Never taken automatically; requires
changing your constraint, and ships with upgrade notes.

- Removing or renaming any public class, method, service, contract, route, config key,
  event, or published view
- Changing a method signature in a way that breaks existing calls
- Changing default behaviour (a config default flipping, different response shape)
- Raising the PHP or Laravel floor
- Database migrations that drop or rename columns, or require data transformation
- Adding a required `marque/*` package (see the grey areas)
- Removing a published Blade component or changing its rendered markup in a way that
  breaks consumers who have not published their own copy

## The grey areas

These are the calls that are genuinely ambiguous. Written down so they are decided in
advance rather than under release pressure.

**Blade markup changes in frontend packages.** The published views (`--tag=*-views`) are
explicitly an override point — consumers are expected to publish and customise them. But
consumers who *have not* published them get whatever we ship. Rule: changing the internal
markup or Tailwind classes of a component is **minor**. Removing a component, renaming it,
or changing its props is **major**. Swapping the entire UI foundation is **major** —
it changes what a consumer must install.

**Adding a required dependency.** If a package starts requiring another `marque/*` package
it did not before, that is **major** — it changes the install set.

**Dropping a required dependency.** If a package stops requiring a `marque/*` package its
code never used, and that package still arrives through another it requires, that is
**minor**: the install set does not change. guise, disguise, cennad, usarrs and the
installer dropped `marque/threepio` this way in Marque 9.0; it arrives through trove.
Dropping one that would then leave the install is **major**.

**Widening a framework constraint** (e.g. `^13.0` → `^13.0|^14.0`) is **minor**, because
nothing breaks for existing users. **Raising the floor** (dropping `^13.0`) is **major**.

**New database columns.** Nullable or defaulted is **minor**. Anything requiring
backfill or making an existing column stricter is **major**.

**Bug fix that changes behaviour people may rely on.** If the documented behaviour was
wrong, fixing it is **patch**. If the documented behaviour changes, it is **major**,
regardless of how small the fix looks.

**The surface registries.** `Marque\Trove\Registry\` — `AdminScreen`, `AdminScreenRegistry`,
`NavItem`, `NavRegistry`, `DashboardPanel`, `DashboardPanelRegistry`, `FooterItem`,
`FooterItemRegistry`, their constructor parameters and public methods — is **public API
from trove 4.2** (the dashboard pair from 4.3, the footer pair from 4.11), because
third-party packages register admin screens, navigation entries, dashboard panels and footer
items against it. Adding an optional constructor parameter or a new method is **minor**; changing
or removing one is **major on trove**, the mandatory package and so the most expensive place
to break. That is the correct incentive rather than an unfortunate side effect.

What is deliberately *not* covered: skipper's rendering of those screens — its views,
grouping and layout — is skipper's own surface and versions with skipper. Likewise the
dashboard page that renders panels, and usarrs' own panels on it, version with usarrs. The contract and
the renderer live in different packages precisely so committing to one does not commit us to
the other.

**The staff actions contract.** `Marque\Trove\Contracts\StaffActionsInterface`, the
`Marque\Trove\Support\StaffAction` value object (its constructor parameters, `of()` and
`package()`), and the failure rules the interface's docblock sets out (fail open, or fail
closed on purpose) are **public API from trove 5.0**. Every package records through it, and a
store such as `marque/bosun` implements it. The same rules as the registries apply: an
optional parameter or a new method is **minor**, and changing or removing one is **major on
trove**. Which actions a package records, and their names, version with that package. A
renamed action is a breaking change for anyone filtering on it.

## Dependencies and floors

Every Marque package declares the same four constraints. They are set deliberately, and
the reasoning matters if you are planning an upgrade.

| Dependency | Constraint | Why this floor |
|---|---|---|
| `php` | `^8.3` | Laravel 13's own floor. Nothing in Marque needs 8.4. |
| `illuminate/*` | `^13.0` | The framework Marque targets. |
| `orchestra/testbench` | `^11.0` (dev) | Matches Laravel 13. |
| `pestphp/pest` | `^4.7` (dev) | Pest 5 requires PHP 8.4, which would raise our floor. |

**Lowering a floor is a MINOR. Raising one is a MAJOR.** That asymmetry is the thing to
plan around: a floor is easy to give away and expensive to take back.

### Which PHP versions are supported

**Supported: PHP 8.3, 8.4 and 8.5.** Every release is tested on each of them before it's
tagged. MySQL, MariaDB and PostgreSQL are tested on 8.5, and SQLite on all three.

**A newer PHP should work, but isn't supported until it's added.** `php: ^8.3` deliberately
has no upper bound, so Composer won't stop you installing on PHP 8.6. We run the suite
on it nightly as an early warning, but it's not a release gate, and a problem that only
shows there doesn't block a release. You're on your own there until it joins the supported
range. A new PHP version comes out every November, and the supported range is reviewed
once a year, around August or September, when we move to the next Laravel major. By then
the new version has been out for most of a year.

### Which database versions are supported

| Engine | Supported | Early warning (not supported) |
|---|---|---|
| MySQL | 8.4; 8.0 is **deprecated** (tested until April 2027, not recommended) | 9.7 |
| MariaDB | 10.11, 11.8 | |
| PostgreSQL | 15, 16, 17, 18 | 19 |
| SQLite | 3.33 or later (bloodhound needs `UPDATE ... FROM`) | |

**Supported means tested before every release.** Both ends of each engine's range (MySQL
8.0 and 8.4, MariaDB 10.11 and 11.8, PostgreSQL 15 and 18) run on every push, and the whole
range runs nightly. The range is what the main server distros ship by default and their
upstreams still support: Ubuntu 24.04 and 26.04 LTS, Debian 12 and 13, and RHEL 9 and 10
(with AlmaLinux and Rocky).

**MySQL 8.0 is on its way out.** Oracle stopped supporting it on 30 April 2026, but it's
still the default on Ubuntu 24.04 and RHEL 9, so it stays tested until April 2027 and is
then dropped. Run 8.4 if you can.

**The next version of an engine runs nightly as an early warning** (MySQL 9.7, PostgreSQL
19). A problem that only shows there doesn't block a release, and you're on your own on
it until it joins the supported range at a yearly review.

### Why the PHP floor is 8.3, and what it costs

Marque required PHP 8.4 from [3.0](docs/releases/3.0.md) until
[5.1](docs/releases/5.1.md) lowered it. Nothing in the code ever needed 8.4 — no property
hooks, no asymmetric visibility, none of the 8.4 array or `mb_*` functions — and Laravel 13
itself only requires `^8.3`, so the old floor turned away working Laravel 13 apps for no
technical reason.

The cost is that **the test suite is pinned to Pest 4**, because Pest 5 requires PHP 8.4.
Adopting any Pest 5 feature means raising the PHP floor back to 8.4, which is a MAJOR for
all fifteen packages. The suite uses only long-standing Pest features (`it`, `test`,
`expect`, `describe`, `beforeEach`, `afterEach`, datasets via `->with()` and `dataset()`,
`->throws()`, `uses()` and `pest()->extend()`), none of them Pest 5-only, so nothing is lost today. But TIA
(test-impact analysis), the agent browser plugin, built-in Rector and agent evals are all
Pest 5-only and stay out of reach while the floor is 8.3.

If you are weighing that trade later: standalone PHPStan gives you the static-analysis half
without the coupling, and TIA's appeal is smallest here anyway — the suite runs in seconds
on SQLite, and the slow path is the cross-engine CI matrix, where you want everything run
rather than a subset.

### Transitive traps

Two dependencies resolve *above* our floor by default and will fail on PHP 8.3 if they get
in. Both are already handled; they are recorded here because the symptom is a confusing
platform error rather than an obvious constraint conflict.

- **`symfony/error-handler` v8 requires `>= 8.4.1`**, and Laravel 13 accepts
  `^7.4.0 || ^8.0.0`, so Composer takes v8 given the chance. With Pest 4 in place the
  resolver picks 7.4 on its own and no pin is needed — but if a future change reintroduces
  this, pin `symfony/error-handler: ^7.4` in `require-dev` rather than raising the PHP floor.
- **`orchestra/testbench` 11.4.0 ships an `App\Models\User` stub** that 11.3.5 does not.
  Package code must never assume that class exists; it is a test-harness artefact, not
  something a consumer's app is required to provide. This masked a real bug in usarrs until
  a `--prefer-lowest` run exposed it (see [5.0](docs/releases/5.0.md) and usarrs 6.1.2).

### How these stay honest

The nightly CI matrix runs every package against both ends of every declared range:
`--prefer-lowest` and highest, on SQLite, MySQL, MariaDB and PostgreSQL under PHP 8.5, and
on SQLite under the other supported PHPs (8.3 and 8.4). PHP 8.6 runs too, as an early
warning that isn't a gate. A
constraint that claims more than it delivers fails there rather than in a consumer's
`composer update`.

`--prefer-lowest` is the load-bearing one. `^13.0` is a promise about an entire range, and
`composer update` only ever exercises the top of it.

## Pre-releases

When a feature is finished but wants real-world soak time before it is blessed, we tag a
beta rather than sitting on it:

```
3.1.0-beta1  →  3.1.0-beta2  →  3.1.0
```

Opt in with `"marque/guise": "^3.1@beta"`. Betas may change before the stable tag. They
are still tagged releases, so your lock file records exactly what you took — which is why
we prefer them to telling people to track a branch.

`alpha` and `rc` are available on the same terms; `beta` is what we normally reach for.

**A pre-release is tested as the release it is rehearsing.** `3.1.0-beta1` gets a minor's
gate because `3.1.0` would — the whole point of a beta is soak time before the stable tag,
so putting it through a lighter matrix would be testing the wrong artifact. The suffix
changes who opts in, not how much the change can break. Promoting `3.1.0-beta2` to
`3.1.0` is likewise gated against the last *stable* (3.0.x), not against the beta.

## Support

The current major receives patches and features. When a new major ships, the previous
major receives **security and data-loss fixes only, for six months**.

There is no long-term support release. This is a solo-maintained project and pretending
otherwise would be dishonest.

## Upgrade notes

Every package keeps its own `CHANGELOG.md` — every release, patch included, gets an
entry there. That's the record of what changed in *that package*.

Each entry opens with a one-sentence summary as a blockquote, directly under the version
heading:

```markdown
## [4.1.0] — 2026-09-02

> Adds an opt-in announce log for investigating cheating reports and disputed ratios.

### Added
...
```

Those summaries are collected into the root [CHANGELOG.md](CHANGELOG.md) — one flat,
dated feed of every release across every package, newest first. It is generated by
`tools/build-changelog`, which the release tooling runs on every release, so it cannot drift.
Releasing without a summary line is refused rather than left blank.

Majors that are big enough to need explaining — a renamed package, a floor raise, a
column rename — also get a plain-language write-up in [docs/upgrading.md](docs/upgrading.md), which
groups whatever package versions moved together for one real reason and says who's
affected and what to do, without assuming you know the codebase. Not every major package
bump gets its own suite release entry — only ones where the "why" and "what do I do"
aren't obvious from the changelog alone.
