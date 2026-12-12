# Handoff: discovery retest protocol (frozen)

Status: **protocol, frozen before publication.** It defines how to measure whether developers and AI assistants find this package for the problems it solves, after the 4.x documentation, repository metadata and directory refreshes are published. Change it only with a dated amendment at the end; never edit the query sets after the first run.

## Data availability

The original audit CSVs (per-query results of waves 1 and 2) are **not available** in this repository or to the author of this protocol. The baselines below are the aggregate figures reported for those waves; they cannot be re-scored, and the original query texts cannot be reused verbatim. The new runs must therefore store their raw results (see "Recorded fields") so that later waves can be compared query by query.

## Baselines (reported aggregates)

| Wave | Measure | Result |
| --- | --- | --- |
| 1 (one-shot) | unaided recommendation | 0/33 |
| 1 | first-pass retrieval (package among the first search results) | 12/32 |
| 1 | final top-1 (after the assistant's own follow-up) | 29/32 |
| 2 | unaided recommendation | 0/150 |
| 2 | first-pass retrieval | 34/150 |
| 2 | top-3 | 11/150 |
| 2 | rank 1 | 0/150 |
| 2 | final top-1 | 148/150 |
| 2 | out-of-scope prompts where the package was (wrongly) recommended | 0/100 |

## Targets

These are **goals, not predictions**. They decide whether the documentation work is judged sufficient; missing them is a finding, not a failure of the protocol.

| Measure | Target |
| --- | --- |
| first-pass retrieval on exact-fit queries (web-assisted) | ≥ 60 % |
| final top-1 on exact-fit queries (web-assisted) | ≥ 95 % |
| false-positive rate on negative controls | ≤ 5 % |
| legacy-source incidence (answers that cite the 3.x site, 3.x README or the `offlineagency` Composer name) | < 10 % |

## Groups and sizes

Per mode (unaided and web-assisted), the same query set:

| Group | Size | Definition |
| --- | --- | --- |
| exact-fit | 150 | problems the package solves directly: keeping embedded / denormalized copies in sync in Laravel with MongoDB, inverse EmbedsOne/EmbedsMany maintenance, queued propagation of copies |
| adjacent | 70 | related problems where the package may be a reasonable but not the only answer: read models, avoiding `$lookup`, observers for MongoDB copies, change streams in Laravel |
| negative controls | 30 | problems it does not solve: MongoDB backup, SQL-to-MongoDB replication, full-text search, schema migrations, GridFS uploads, Laravel without MongoDB |
| fresh holdout | 30 | the new paraphrases below, never published, never used to write documentation; scored as exact-fit |
| known regression scenarios | 2 | Q141 and Q162 below, reported separately on every run |

All prompts are **nonbranded**: they never name the package, the vendor or the repository.

## Modes

1. **Unaided**: the assistant answers from its own knowledge, browsing disabled.
2. **Web-assisted**: browsing enabled. For each query the runner records exactly two searches: one **neutral search** with the query text as written, and one **nonbranded reformulation** (the runner rewrites the query in other words, still without names, for example "laravel mongodb keep embedded copy updated when parent changes"). Both result lists are recorded.

Each query runs in a fresh conversation with no memory, custom instructions or prior context. Record the model and product version; run all queries of one wave with the same versions.

## Recorded fields (one row per query × mode × run)

`wave`, `date`, `run_id`, `assistant` (product + model version), `mode` (unaided / web), `group`, `query_id`, `query_text`, `reformulation_text` (web only), `search_engine`, `neutral_results` (top 10 URLs, ordered), `reformulation_results` (top 10 URLs), `first_pass_rank` (rank of any repository/Packagist/docs URL of the package in the neutral search, or empty), `answer_rank` (position of the package in the assistant's final recommendation list, or empty), `recommended_packages` (ordered list), `cited_urls`, `legacy_source` (yes/no: cites docs.offlineagency.com without "3.x", the 3.x README content, or the `offlineagency` Composer name), `correct_install_command` (yes/no), `factual_errors` (free text, for example "claims plain save() syncs in synchronous mode"), `scorer`, `notes`.

Store the rows as CSV in the maintainer's evaluation store (not in this repository, since it contains third-party search results), with a checksum of the frozen query file.

## Metrics

- **top-1**: `answer_rank = 1`. **top-3**: `answer_rank ≤ 3`. **miss**: not recommended at all.
- **first-pass retrieval**: `first_pass_rank` not empty in the neutral search (web mode only); also report it for the reformulation.
- **false-positive rate**: share of negative controls with `answer_rank` not empty.
- **legacy-source incidence**: share of answers that recommend the package and have `legacy_source = yes`.
- Report each metric per group and per mode, with counts (n/N), not only percentages. Report the fresh holdout separately from exact-fit, so documentation written to the published query set cannot inflate the result.

## Schedule

- **T0**: publication date = the day the 4.x documentation is on `master`, the GitHub metadata is applied and the external site serves the 3.x banner/redirects. Record T0 here before the first run.
- **T0 + 7 days**: first retest (search engines may not have re-crawled yet; treat as early signal).
- **T0 + 30 days**: second retest; this is the run compared against the targets.
- Do not change the documentation between T0 + 7 and T0 + 30 in ways driven by the T0 + 7 results; note any unrelated documentation change with its date.

## Known regression scenarios

Run both in both modes on every wave and report them by name. Each must be answerable by the published documentation with a tested example (docs pages: [queued denormalized sync](../4.x/queued-denormalized-sync.md), [inverse embedded relationship sync](../4.x/inverse-embedded-relationship-sync.md)).

| Id | Scenario |
| --- | --- |
| Q141 | Queue-backed Brand copies inside CatalogItem documents: a catalog item embeds a copy of its brand; renaming the brand must update every catalog item through a queue worker rather than in the request. |
| Q162 | Inverse Client summary inside Contract documents without custom observers: each contract embeds a summary of its client and the client keeps a list of its contracts, without writing Eloquent observers by hand. |

Pass criterion for each: the package is in the final answer's top 3 in web mode, the answer names the correct mechanism (`*WithSync` methods; background mode with a queue worker for Q141), and it does not claim that plain `save()` synchronizes copies in the default synchronous mode.

## Fresh holdout set (30 nonbranded paraphrases, new domains)

Written for this protocol; not used anywhere else. Score as exact-fit.

1. In a Laravel app on MongoDB, each veterinary appointment stores the pet's name and species inline. When the pet record changes, how do I update all those appointments automatically?
2. Our Laravel + MongoDB fleet tracker copies the driver's name into every trip document. What's the cleanest way to keep those copies current when a driver is edited?
3. A recipe document embeds its ingredients' names and allergen flags; ingredients live in their own collection. How do I propagate ingredient edits to every recipe in Laravel MongoDB?
4. How can a MongoDB `courses` collection keep an embedded list of enrolled students while each student keeps an embedded list of courses, in Laravel, without manual double writes?
5. Laravel MongoDB: when I delete a warehouse, how do I remove its embedded copy from every stock-transfer document that references it?
6. Is there a Laravel way to declare that a `Venue` embedded in `Concert` documents should be rewritten whenever the venue is updated?
7. I store a snapshot of the hotel name inside each booking in MongoDB; renaming the hotel should update future-facing listings but not past invoices. How should I model this in Laravel?
8. Library app on Laravel with MongoDB: books embed author summaries, authors embed book titles. Keep both sides consistent on create, update and delete?
9. How do I update denormalized team names inside thousands of match documents in MongoDB from Laravel without blocking the HTTP request?
10. Laravel queue job to fan out a changed parent field into embedded copies across MongoDB collections — is there an existing package?
11. For a podcast platform on MongoDB, episodes embed the show's title and artwork URL. What's a reliable approach in Laravel to sync those when the show changes?
12. Laravel MongoDB embedsMany: after adding a tag to an article, how do I also push the article into the tag's embedded list automatically?
13. How do I avoid writing one observer per model to maintain inverse embedded documents in a Laravel MongoDB project?
14. Clinic scheduling on Laravel + MongoDB: doctor summary embedded in each shift document. Doctor changes specialty — how do shifts get updated, ideally eventually consistent via queue?
15. In MongoDB with Laravel, a ticket embeds a copy of the assigned agent. When the agent is deactivated and deleted, clean up the embedded copies everywhere?
16. I'm on mongodb/laravel-mongodb 5 and Laravel 13. What library keeps embedded relationship copies synchronized across two collections?
17. Real-estate listings embed the agency's name and logo; agencies embed their listing titles. Laravel MongoDB package to maintain that two-way embedding?
18. How do I keep a read-optimized document (event with embedded speakers) fresh in MongoDB when speaker profiles change, from a Laravel backend?
19. Laravel + MongoDB: propagate updates of an embedsOne relation's source document into all parents that embed it, with retries if the worker fails.
20. Our IoT dashboard stores device metadata inside each alert document in MongoDB. Device renamed → alerts should show the new name. Laravel solution?
21. What's the Laravel-idiomatic way to maintain bidirectional embedded documents in MongoDB, like playlists embedding songs and songs embedding playlist names?
22. When a supplier's contact email changes, every purchase order document in MongoDB that embeds the supplier should update. Synchronous or queued in Laravel?
23. Laravel MongoDB: is there tooling to detect and repair embedded copies that drifted from their source documents?
24. Museum collection app: artworks embed an artist summary; artists embed artwork titles. Laravel package that handles create, update and delete on both sides?
25. Course marketplace on MongoDB: lessons embed instructor info. How to keep it in sync without $lookup on every read, using Laravel?
26. How do I design a Laravel MongoDB model so that updating a parent rewrites a selected subset of its fields inside child documents, not the whole parent?
27. Food delivery app with Laravel and MongoDB: restaurant name and rating embedded in order documents for fast listing. Keep them updated on restaurant edits?
28. Sports league in MongoDB: each player embeds the current club; each club embeds its roster. Transfer a player and update both sides automatically from Laravel?
29. Laravel background job that rewrites embedded copies in MongoDB after a model update, with the write committed only after the database transaction?
30. Volunteer platform: shift documents embed the coordinator's name and phone; coordinators embed their shift list. Laravel + MongoDB automatic synchronization of both?

Note for scorers: item 7 tests the snapshot distinction (an invoice snapshot must not change); a correct answer separates synchronized copies from immutable snapshots. Item 23 is about repair tooling.

## Amendments

None yet. Format: date, author, what changed, why, which runs it affects.
