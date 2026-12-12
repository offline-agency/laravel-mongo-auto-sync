# Handoff: directory refresh drafts

Status: **every draft below is NOT SUBMITTED.** Nothing was sent to any directory, form or editor. The observed states were read with plain, read-only HTTP requests on **2026-12-12**. The maintainer decides whether and where to submit, from their own account.

## Facts to use (v4.1.0)

| Fact | Value | Source |
| --- | --- | --- |
| Package | `offline-agency/laravel-mongo-auto-sync` | `composer.json` |
| Latest release | v4.1.0, published 2026-12-12 | `gh release view v4.1.0` |
| PHP | ^8.4 (CI: 8.4, 8.5, 8.6) | `composer.json`, `.github/workflows/build-ci.yml` |
| Laravel | ^12.77 \| ^13.46 | `composer.json` |
| Driver | `mongodb/laravel-mongodb` ^5.12.2, `ext-mongodb` ^2.5.10 | `composer.json` |
| MongoDB server tested | 7.0 and 8.0 standalone, 8.0 replica set | [compatibility](../4.x/compatibility.md) |
| License | MIT | `LICENSE.md` |
| Quality gates in CI | PHPStan level max, 100 % line coverage, Pint | [build-ci.yml](../../.github/workflows/build-ci.yml) |
| What it does | Keeps denormalized, embedded copies (inverse `EmbedsOne` / `EmbedsMany`) in sync when the source is written through `storeWithSync()`, `updateWithSync()` or `destroyWithSync()`; synchronous by default, or queued with a `SyncTargetJob` (eventual consistency) | [README](../../README.md) |
| What it is not | Not a replacement ORM (it extends `mongodb/laravel-mongodb`), not a backup tool, not SQL-to-MongoDB replication | [README](../../README.md) |
| Documentation | https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/docs/4.x/README.md | |
| Legacy | 3.x (`jenssegers/mongodb`, Laravel 5 to 8) is no longer maintained; the external site docs.offlineagency.com documents 3.x only | |

Do not quote performance numbers in any draft: the benchmark summary is not published yet.

## 1. LaraPlugins.io — rescan request

Observed 2026-12-12 at `https://laraplugins.io/plugins/offline-agency/laravel-mongo-auto-sync` (the `/packages/...` path is `404`):

- status **"Unhealthy"**, "This package appears neglected or abandoned. Avoid for new projects";
- "The latest version 3.1.1 was released 2 years ago", Laravel 5, 6, 7, 8; 27 releases listed, the newest v3.1.1 (2024-09-27): **v4.0.0 and v4.1.0 are not listed**;
- description still the 3.x one ("This package provides a better support for MongoDB relationships in Laravel Projects."), README rendered is the 3.x README;
- "No recent version releases", "Not Specifying any Laravel Version support"; 515 downloads and 16 stars shown (Packagist on the same day: 642 total downloads, 16 stars).

The site offers "Suggest missing plugin" and an email "Watch" button; no rescan button was found. Send the text below through its contact / suggestion channel.

> **Subject:** Rescan request: offline-agency/laravel-mongo-auto-sync (v4.1.0 released 2026-12-12)
>
> Hello, the page for offline-agency/laravel-mongo-auto-sync shows 3.1.1 as the latest version and rates the package Unhealthy. Two major/minor releases have been published since: v4.0.0 (2026-12-11) and v4.1.0 (2026-12-12), both on Packagist.
>
> Current facts: PHP ^8.4, Laravel ^12.77 | ^13.46, mongodb/laravel-mongodb ^5.12.2, ext-mongodb ^2.5.10, MIT. CI runs on PHP 8.4 to 8.6, Laravel 12 and 13, MongoDB 7.0 and 8.0, with PHPStan at level max and 100 % line coverage. The description on Packagist was also updated: "Automatic sync of inverse embedded relationships and denormalized copies for Laravel MongoDB (mongodb/laravel-mongodb), synchronous or in the background on a Laravel queue."
>
> Could you rescan the package so the versions, Laravel support and README are refreshed? Thank you.

## 2. Market.dev

Observed 2026-12-12: `https://market.dev/` redirects to `https://explore.market.dev/`; `https://explore.market.dev/search?q=laravel-mongo-auto-sync` and `https://explore.market.dev/projects/offline-agency/laravel-mongo-auto-sync` return `404`. A listing for the package could not be located read-only (the site may need a signed-in search). Draft for a listing or a correction request:

> **Name:** Laravel MongoDB Auto Sync
> **Repository:** https://github.com/offline-agency/laravel-mongo-auto-sync
> **Short description:** Automatic inverse embedded relationship and denormalized document synchronization for Laravel MongoDB — synchronous or queued.
> **Long description:** When a MongoDB document embeds a copy of another (a post with its tags, an order line with a product snapshot, a contract with a client summary), the copies must be rewritten whenever the original changes. This package declares each embedded relationship and its inverse once on the model; `storeWithSync()`, `updateWithSync()` and `destroyWithSync()` then write the document and update or remove its copy in every related document, in the same request or through a Laravel queue job. It extends mongodb/laravel-mongodb, it is not a replacement ORM, a backup tool or SQL replication.
> **Requirements:** PHP ^8.4, Laravel 12.77+ / 13.46+, mongodb/laravel-mongodb ^5.12.2, ext-mongodb ^2.5.10. **License:** MIT. **Latest:** v4.1.0 (2026-12-12).

## 3. Packalyst

Observed 2026-12-12 at `https://packalyst.com/packages/package/offline-agency/laravel-mongo-auto-sync`: **already current**: description is the 4.x one, v4.1.0 and v4.0.0 listed with the correct requirements, 641 downloads, tags include `laravel-mongodb`, `denormalization`, `inverse-relationships`, `embeds-many`, `embeds-one`. Packalyst mirrors Packagist, so **no action is needed**. If the `keywords` of `composer.json` change, Packalyst follows on the next release. No draft.

## 4. Laravel News — community link / package tip

Observed 2026-12-12: `https://laravel-news.com/links` (community link feed, submission needs an account) returns `200`. No previous Laravel News coverage of the package was searched for in depth. Draft for the links feed or the "submit a tip" form:

> **Title:** Keep embedded MongoDB copies in sync in Laravel with Laravel MongoDB Auto Sync 4.1
>
> **URL:** https://github.com/offline-agency/laravel-mongo-auto-sync
>
> **Text:** Laravel MongoDB Auto Sync 4.1 is out for Laravel 12 and 13 on mongodb/laravel-mongodb 5.12. It keeps denormalized, embedded copies in sync: declare an EmbedsOne or EmbedsMany relationship and its inverse once, and `storeWithSync()`, `updateWithSync()` and `destroyWithSync()` update or remove the copy in every related document, either in the same request or through a queued job when you want the write to return early. 4.x is a rewrite of the 3.x line: PHP ^8.4, opt-in background sync with jobs queued after commit, MongoDB transactions for referenced children, console commands to find and repair broken copies, and documentation that is executed by the test suite. Upgrade guides from 3.x and 4.0 are in the repository.

## 5. MongoDB "PHP Libraries, Frameworks, and Tools" page — eligibility

Observed 2026-12-12 at `https://www.mongodb.com/docs/drivers/php-libraries/`: three tables, "Libraries and ODMs" (Laravel MongoDB, Doctrine MongoDB ODM, Mongolid, Xenus), "Web Framework Integrations" and "Application Tools" (LLPhant, PHPfastcache, Enqueue, XHGui, PHP Cache, Flysystem GridFS). A note says the listed libraries are community maintained unless stated. No public submission form was found on the page.

Assessment: the package is **not an ODM** and not a framework integration; it fits "Application Tools" (a tool for a specific function: keeping denormalized copies in sync on top of Laravel MongoDB). Eligibility is plausible but not guaranteed; the listed tools are general purpose and widely used. Suggested route: an issue or pull request on the public MongoDB documentation repository, or a message to the MongoDB PHP/Laravel developer relations team, only after the 4.x documentation is merged and the external site migration is done (a reviewer will open the Website link).

Draft row (Application Tools table):

> | Laravel MongoDB Auto Sync | A community-maintained package for Laravel MongoDB that keeps denormalized, embedded copies (inverse EmbedsOne and EmbedsMany relationships) synchronized on create, update and delete, synchronously or through Laravel queue jobs. | [Laravel MongoDB Auto Sync](https://github.com/offline-agency/laravel-mongo-auto-sync) GitHub repository |

## Order of operations

1. Merge the 4.x documentation; apply [github-metadata.md](github-metadata.md).
2. Migrate the external site ([external-docs-migration.md](external-docs-migration.md)).
3. Then send, in this order: LaraPlugins rescan, Market.dev, Laravel News, MongoDB page. Record the date and the answer of each next to its section here.
