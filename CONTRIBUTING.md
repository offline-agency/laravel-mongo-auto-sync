# Contributing

Contributions are welcome through pull requests against `master`. Please read this page before opening one.

## Development setup

The test suite runs against a real MongoDB server.

- PHP ^8.4 with `ext-mongodb` ^2.5.10 (see [docs/4.x/installation.md](docs/4.x/installation.md)).
- MongoDB on `localhost:27017` (the defaults of `phpunit.xml.dist`: `MONGO_HOST`, `MONGO_PORT`, `MONGO_DATABASE=unittest`). The transaction tests need a replica set (for example a single-node `rs0`); on a standalone server they are skipped.
- Or use Docker: `docker compose run --rm tests composer install`, then `docker compose run --rm tests vendor/bin/pest`; `docker-compose.yml` starts MongoDB 8.0 (standalone) next to the `tests` container.

```bash
composer install
composer test
```

The package does not commit a `composer.lock` (it is a library): CI resolves the latest allowed versions, the lowest allowed versions and a pinned reference.

## Checks a pull request must pass

```bash
composer lint:check   # Pint, Laravel preset (pint.json); `composer lint` fixes the style
composer stan         # PHPStan at level max, no baseline
composer test         # Pest
vendor/bin/pest --coverage --min=100   # CI fails below 100% line coverage
composer docs:check   # documentation checks (tests/Docs and the relative-link check)
```

- Every behaviour change comes with a test that fails before the change. Integration tests assert the raw stored documents (read with the MongoDB collection), not only model getters.
- Do not add PHPStan ignores or a baseline to make a change pass.
- The README quickstart is executed by `tests/Console/ConsoleReadmeQuickstartTest.php`, and the examples of several 4.x guides by `tests/Docs/`: change the documentation and its test together.
- If you change a file listed in `llms.txt`, run `composer docs:llms` and commit the regenerated `llms-full.txt` (`tests/Docs/LlmsTxtTest.php` fails otherwise).
- Benchmark figures are published only from committed JSON results under `docs/benchmarks/` ([BENCHMARK.md](BENCHMARK.md)).

## Documentation

The 4.x documentation lives in [docs/4.x](docs/4.x/README.md) and describes the code of the same commit. Update the relevant page, the [CHANGELOG](CHANGELOG.md) (under `## [Unreleased]`) and, for a breaking change, an `UPGRADE-*.md` guide.

## Versioning and commits

- The project follows [Semantic Versioning](https://semver.org/): a change of behaviour or of the public API needs a CHANGELOG entry and, when it changes stored data, an opt-in or a documented migration.
- Use [Conventional Commits](https://www.conventionalcommits.org/) (`fix(sync): ...`, `docs: ...`, `test: ...`) and keep each commit meaningful; rebase on `master` instead of merging it into your branch.

## Security

Do not open a public issue for a vulnerability: see [docs/4.x/security.md](docs/4.x/security.md).
