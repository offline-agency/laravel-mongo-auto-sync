# Handoff: GitHub repository metadata and Composer links

Status: **proposal, not applied**. Nothing here has been changed on GitHub. The maintainer runs the commands below after the 4.x documentation is merged to `master`.

## Current state (read-only, observed 2026-12-12)

Command: `gh repo view offline-agency/laravel-mongo-auto-sync --json description,homepageUrl,repositoryTopics`

| Field | Current value |
| --- | --- |
| Description | "This package provides a better support for MongoDB relationships in Laravel Projects." (the 3.x wording; it says nothing about synchronization, inverse relationships or queues) |
| Website (`homepageUrl`) | `https://docs.offlineagency.com/laravel-mongo-auto-sync` (the external site documents **3.x only**, see [external-docs-migration.md](external-docs-migration.md)) |
| Topics | `mongodb`, `laravel`, `sync-collection`, `relationships`, `hacktoberfest2020`, `hacktoberfest`, `database`, `hacktoberfest2021`, `hacktoberfest2022` |

Latest release: `v4.1.0`, published 2026-12-12 (`gh release view v4.1.0 -R offline-agency/laravel-mongo-auto-sync`).

## Proposed values

**Description** (GitHub limit is 350 characters; this is 118):

> Automatic inverse embedded relationship and denormalized document synchronization for Laravel MongoDB — synchronous or queued.

**Website**: `https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/docs/4.x/README.md` until the external site serves the 4.x documentation; then the new canonical 4.x URL on that site (see [external-docs-migration.md](external-docs-migration.md)). Pointing the Website field at the 3.x-only site keeps sending new users to outdated instructions (wrong Composer name, `jenssegers/mongodb`).

**Topics** (GitHub allows 20; this list has 18):

| Topic | Why |
| --- | --- |
| `laravel` | kept |
| `mongodb` | kept |
| `laravel-mongodb` | the driver it extends |
| `eloquent` | the model layer it builds on |
| `php` | language |
| `embedded-documents` | what is synchronized |
| `denormalization` | the problem it solves |
| `data-synchronization` | the problem it solves |
| `inverse-relationships` | the main feature |
| `embeds-many` | relationship type |
| `embeds-one` | relationship type |
| `laravel-queue` | background mode |
| `background-jobs` | background mode |
| `laravel-package` | package type |
| `relationships` | kept, still accurate |
| `database` | kept, still accurate |
| `sync-collection` | kept: name of a console command (`mongo-sync:sync-collection`) |
| `hacktoberfest` | kept: the repository still takes part in community events (drop it if not) |

Removed: `hacktoberfest2020`, `hacktoberfest2021`, `hacktoberfest2022` (expired event years, no discovery value).

## Commands for the maintainer

Run from any directory with a `gh` login that has admin rights on the repository. Review before running; each command is idempotent.

```bash
gh repo edit offline-agency/laravel-mongo-auto-sync \
  --description "Automatic inverse embedded relationship and denormalized document synchronization for Laravel MongoDB — synchronous or queued." \
  --homepage "https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/docs/4.x/README.md"

gh repo edit offline-agency/laravel-mongo-auto-sync \
  --remove-topic hacktoberfest2020 \
  --remove-topic hacktoberfest2021 \
  --remove-topic hacktoberfest2022

gh repo edit offline-agency/laravel-mongo-auto-sync \
  --add-topic laravel-mongodb \
  --add-topic eloquent \
  --add-topic php \
  --add-topic embedded-documents \
  --add-topic denormalization \
  --add-topic data-synchronization \
  --add-topic inverse-relationships \
  --add-topic embeds-many \
  --add-topic embeds-one \
  --add-topic laravel-queue \
  --add-topic background-jobs \
  --add-topic laravel-package

# verify
gh repo view offline-agency/laravel-mongo-auto-sync --json description,homepageUrl,repositoryTopics
```

When the external site serves 4.x, update the Website again:

```bash
gh repo edit offline-agency/laravel-mongo-auto-sync --homepage "https://docs.offlineagency.com/laravel-mongo-auto-sync/"
```

## composer.json homepage/support

Applied on this branch: `composer.json` now declares `homepage` (the repository) and `support` (`issues`, `source`, `docs` pointing to `docs/4.x/README.md`, `security` pointing to `docs/4.x/security.md`); `composer validate --strict` passes. Packagist shows the documentation link after the next release or a manual "Update" of the package. If the docs move to the external site, change `support.docs` there as well.

## Related

- [external-docs-migration.md](external-docs-migration.md): moving docs.offlineagency.com to 4.x.
- [directory-refresh-drafts.md](directory-refresh-drafts.md): directory listings that still show 3.x.
