# Handoff: migrating docs.offlineagency.com/laravel-mongo-auto-sync/ to 4.x

Status: **deployment handoff, not applied**. The hosting source is in another repository and deploy pipeline; nothing was changed there. Everything below was observed read-only on 2026-12-12.

## Who hosts the site (evidence)

| Evidence | Observation |
| --- | --- |
| Response headers of `https://docs.offlineagency.com/laravel-mongo-auto-sync/` | `server: cloudflare`, `cache-status: "Netlify Edge"`, `x-nf-request-id: ...`: a **Netlify** site behind **Cloudflare** |
| Trailing slash | `https://docs.offlineagency.com/laravel-mongo-auto-sync` answers `301` to `/laravel-mongo-auto-sync/` |
| Page source | `<meta name="generator" content="VuePress 1.8.2">`; title `Laravel MongoDB Relationships \| Documentation \| OFFLINE Agency`; meta description "This package provides a better support for MongoDB relationships in Laravel Projects."; no `<link rel="canonical">` |
| `robots.txt` | `200`, Cloudflare managed content-signals file |
| `sitemap.xml` | `404`: the site publishes **no sitemap** |
| Source repository | Public repository `offline-agency/oa-doc-osp` (found with `gh repo list offline-agency`): VuePress 1.8.2 project, one Markdown file per package at the repository root, named after the package (the page above is the one named after this package), `.vuepress/config.js` uses `vuepress-plugin-clean-urls` (`/<page>/` URLs). Last commit touching the page: 2022-05-21 ("fix: version compatibility for laravel mongo auto sync"); last push to the repository: 2026-12-11 |
| Build | `bitbucket-pipelines.yml` (`npm run docs:build`) and a `package.json` pointing at a Bitbucket origin: the repository was mirrored from Bitbucket. No `netlify.toml` and no `_redirects` file in the repository: the Netlify build settings (and whether the Netlify site builds from the GitHub or the Bitbucket copy) live in the Netlify dashboard, **which was not accessible** |
| Other repositories | `offline-agency/oa-doc` exists but is private (not inspected) |

Conclusion: the source of the page is reachable (`offline-agency/oa-doc-osp`), but the deployment (Netlify site, build hook, Cloudflare zone) is not. A maintainer with Netlify and Cloudflare access must apply the steps below.

## What the external page says today (why it must change)

- Title "Laravel MongoDB Relationships", built on `jenssegers/laravel-mongodb`, compatibility table up to Laravel 9 / PHP 7.4, an installation command that uses the vendor name offlineagency without the hyphen (wrong: the package is `offline-agency/laravel-mongo-auto-sync`).
- Features marked "TO DO" and a 3.x roadmap.
- The GitHub repository "Website" field and old blog posts link to it, so new users land on 3.x instructions.

## Target structure

| URL | Content |
| --- | --- |
| `/laravel-mongo-auto-sync/` | 4.x landing page, or a `301` to the 4.x documentation index (option A or B below) |
| `/laravel-mongo-auto-sync/3.x/` | the current page, **preserved unchanged** except a banner and canonical tag |

Option A (simplest, recommended): keep the 4.x documentation only in the GitHub repository and `301` the old landing URL to it. Option B: render `docs/4.x/*.md` on the VuePress site (copied at release time) under `/laravel-mongo-auto-sync/4.x/<page>/`. The redirect tables below use option A canonical URLs; for option B replace the base `https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/docs/4.x/<page>.md` with `https://docs.offlineagency.com/laravel-mongo-auto-sync/4.x/<page>/`: the mapping is 1:1 by page name.

Base used below: `GH = https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/docs/4.x`.

## Server-side redirects (Netlify `_redirects`)

Put a `_redirects` file in `.vuepress/public/` of `oa-doc-osp` (VuePress copies it to the build root), or the same rules in the Netlify UI. Order matters: the `3.x` rule first.

```text
/laravel-mongo-auto-sync/3.x/*   /laravel-mongo-auto-sync/3.x/:splat   200
/laravel-mongo-auto-sync         https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/docs/4.x/README.md   301!
/laravel-mongo-auto-sync/        https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/docs/4.x/README.md   301!
/laravel-mongo-auto-sync/index.html  https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/docs/4.x/README.md   301!
```

The 3.x page is produced by moving the package's root Markdown page of `oa-doc-osp` into a `laravel-mongo-auto-sync/3.x/` folder (as its `README.md`), so VuePress serves it at `/laravel-mongo-auto-sync/3.x/`.

## Old anchors

URL fragments (`#update-with-partial-request`) never reach the server, so a `301` cannot route them. The server redirect sends every old link to the 4.x index; to land deep links on the right page, the old landing URL can instead serve a tiny HTML page (status `200`) that reads `location.hash`, looks it up in the table below, and calls `location.replace()`; with no match it goes to the 4.x index. A `<meta http-equiv="refresh">` with the index URL and a visible link are the no-JavaScript fallback. The same anchors keep working on the preserved `/3.x/` page because its headings do not change.

Anchors observed on the live page (heading ids) and their 4.x destination:

| Old anchor on `/laravel-mongo-auto-sync/` | New canonical URL (`GH` = base above) |
| --- | --- |
| (none) / `#laravel-mongodb-relationships` | `GH/README.md` |
| `#installation`, `#prerequisites` | `GH/installation.md` |
| `#package-version-compatibility`, `#php-version-compatibility` | `GH/compatibility.md` |
| `#features`, `#use-cases` | `GH/denormalized-read-models.md` |
| `#example-without-our-package`, `#example-with-our-package` | `GH/inverse-embedded-relationship-sync.md` |
| `#before-starting`, `#model-setup` | `GH/getting-started.md` |
| `#fields`, `#field-types`, `#array-is-array`, `#date`, `#default`, `#multi-language-is-ml`, `#editable-is-editable` | `GH/embedded-relationships.md#items-the-plain-fields` |
| `#boolean`, `#double`, `#geojson-objects`, `#int`, `#slug`, `#string`, `#default-value` (3.x "TO DO" items) | `GH/api-reference.md#items-keys` |
| `#relationship` | `GH/embedded-relationships.md#mongorelation-the-embedded-relationships` |
| `#utilities`, `#check-db-consistency` | `GH/console-commands.md` |
| `#generate-model-documentation` | `GH/console-commands.md#model-docgenerate` |
| `#drop-collection` | `GH/console-commands.md#dropcollection` |
| `#operations`, `#store`, `#usage`, `#store-relationships` | `GH/embedsone-embedsmany-propagation.md` |
| `#update`, `#usage-2`, `#field`, `#update-a-relationships` | `GH/embedsone-embedsmany-propagation.md` |
| `#update-with-partial-request` | `GH/embedded-relationships.md#full-and-partial-requests` |
| `#destroy`, `#usage-3` | `GH/embedsone-embedsmany-propagation.md` |
| `#roadmap` | `https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/docs/compatibility/roadmap.md` |
| `#questions-issues` | `https://github.com/offline-agency/laravel-mongo-auto-sync/issues` |
| `#about-us` | `https://offlineagency.it/` |

Anchor names on GitHub follow GitHub's slug rules (backticks and `:` dropped). The anchors used above were checked against the headings of the 4.x pages on this branch; re-check them if those headings change.

Other 4.x pages that have no 3.x counterpart (no redirect needed, list them in the new landing/sidebar): `configuration`, `inverse-sync`, `referenced-relationships`, `sync-modes`, `queue-workers`, `queued-denormalized-sync`, `transactions`, `consistency`, `multi-tenancy`, `performance`, `troubleshooting`, `security`, `error-handling`, `known-limitations`, `migration-3x-to-4x`, `faq`, `alternatives`.

## Page titles and meta descriptions

If option B is used, each page sets them through VuePress front matter (`title`, `meta: - name: description`). Option A: GitHub uses the H1, so the H1 of each Markdown page is its title.

| Page | Title | Meta description |
| --- | --- | --- |
| 4.x index | Laravel MongoDB Auto Sync 4.x documentation | Keep embedded, denormalized copies of Laravel MongoDB documents in sync on create, update and delete, synchronously or on a Laravel queue. |
| inverse-embedded-relationship-sync | Inverse embedded relationship synchronization after Eloquent model changes | How storeWithSync, updateWithSync and destroyWithSync update the inverse EmbedsOne and EmbedsMany copies, and when plain save() does not. |
| queued-denormalized-sync | Queue-backed denormalized document synchronization with Laravel MongoDB | Background sync with a Laravel queue worker: setup, eventual consistency, retries, failure and ordering limits. |
| denormalized-read-models | Automatic denormalized read-model synchronization for MongoDB | References, mutable projections and immutable snapshots in Laravel MongoDB documents, with product/category and article/category examples. |
| embedsone-embedsmany-propagation | EmbedsOne and EmbedsMany propagation on create, update and delete | What is written on the target documents for each operation and sync mode, and the known limits. |
| faq | Laravel MongoDB Auto Sync FAQ | Short answers on syncing embedded copies, queues, transactions, tenancy, alternatives and benchmarks. |
| alternatives | Alternatives to automatic copy synchronization in Laravel MongoDB | Hand-written observers, $lookup, change streams, event sourcing and SQL replication compared with this package. |
| 3.x page (preserved) | Laravel MongoDB Auto Sync 3.x (legacy) \| Documentation \| OFFLINE Agency | Legacy 3.x documentation (jenssegers/mongodb, Laravel 5 to 8). For 4.x see the documentation in the GitHub repository. |

## Banner for the preserved 3.x page

Add at the top of the 3.x Markdown, before the H1 content (VuePress `::: warning` container is available):

```text
::: warning Legacy 3.x documentation
This page documents version 3.x (jenssegers/mongodb, Laravel 5 to 8), which is no longer maintained.
The current version is 4.x for PHP ^8.4, Laravel 12/13 and mongodb/laravel-mongodb ^5.12.2:
read the 4.x documentation at https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/docs/4.x/README.md
and the upgrade guide at https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/UPGRADE-4.0.md.
The Composer package name is offline-agency/laravel-mongo-auto-sync.
:::
```

Also fix the wrong Composer name on the preserved page (`offlineagency/` to `offline-agency/`), and remove the old Codecov badge URL from it (it embeds a badge token in the query string).

Canonical tags: the 3.x page keeps a self-referencing canonical (it is the canonical copy of 3.x content); option B 4.x pages get self canonicals; with option A there is no 4.x page on the site to tag.

## Sitemap

The site has no sitemap (`/sitemap.xml` is `404`). Add one, for example with `vuepress-plugin-sitemap` (`hostname: 'https://docs.offlineagency.com'`), listing `/laravel-mongo-auto-sync/3.x/` and, with option B, every `/laravel-mongo-auto-sync/4.x/<page>/`. With option A the 4.x pages live on github.com and need no sitemap entry. Reference it from `robots.txt` (`Sitemap: https://docs.offlineagency.com/sitemap.xml`); the current `robots.txt` is managed by Cloudflare, so add the line in the Cloudflare "managed robots.txt" settings or disable the managed file.

## Checklist for the maintainer

1. In `oa-doc-osp`: move the page to `laravel-mongo-auto-sync/3.x`, add the banner, fix the Composer name, drop the token badge, set the 3.x title and description.
2. Add `_redirects` (and, optionally, the anchor-router HTML page) and the sitemap plugin.
3. Confirm in Netlify which repository and branch the site builds from; trigger a deploy.
4. Verify: `curl -sI https://docs.offlineagency.com/laravel-mongo-auto-sync/` returns `301` with the 4.x `location`; `/laravel-mongo-auto-sync/3.x/` returns `200` with the banner; `/sitemap.xml` returns `200`.
5. Update the GitHub Website field ([github-metadata.md](github-metadata.md)).
6. In this repository, keep the README sentence that the external site documents 3.x only until step 4 is verified, then change it to point at the 3.x URL.
