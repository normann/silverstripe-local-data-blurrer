# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.0.0] - 2026-12-14

### Added

- Silverstripe 6 support: `php` ^8.3, `silverstripe/framework` ^6.0, `silverstripe/versioned` ^3.0,
  `silverstripe/assets` ^3.0, `silverstripe/recipe-testing` ^4.

### Changed

- The task is a Silverstripe 6 command: `sake tasks:blur-local-data`, with `--confirm`, `--only=`
  and `--skip=` instead of `confirm=1`, `only=` and `skip=`.

### Removed

- Silverstripe 5 support. Use the 1.x releases for Silverstripe 5.

## [1.0.0] - 2026-12-14

First release, for Silverstripe 5 (`php` ^8.1, `silverstripe/framework` ^5.0).

### Added

- `BlurLocalDataTask` (`sake dev/tasks/blur-local-data`), a dry run unless `confirm=1`, with `only=`
  and `skip=` to pick rules and steps.
- Safety guards: command line only, never on `live`, only in allowed environment types, refuses
  database names that look like production, and needs `LOCAL_DATA_BLURRER_ALLOWED=true` in `.env`
  before it changes anything.
- Blurring by each record's original ID from identity templates that each developer sets in
  their own `.env` (`LOCAL_DATA_BLURRER_FIRST_NAME`, `_LAST_NAME`, `_EMAIL`, `_FILE_NAME`,
  `_PASSWORD`).
- Explicit rules per class or raw table (with wildcards, `where` filters and a key column) and
  maskers: identity templates, `template:`, `fixed:`, `hash`, `nullify`, `blank`, `zero`, `keep`,
  `sql:` and `php:` (a `ValueMasker` class).
- Automatic pass over every column of every table whose name looks personal, as a safety net for
  data nobody wrote a rule for.
- Default rules for members, password history, login attempts and sessions, MFA, queued jobs,
  campaigns, userforms submissions and comments.
- Versioned records, including Fluent translations: draft changes reverted to live, records
  never published kept but blurred, version history cut to the current versions.
- Every file, published and protected, replaced by a minimal valid placeholder of the same type
  (73 extensions shipped), keeping every File ID, and `/assets/` links in content rewritten.
- Recipes for donations, CRM data, eCommerce, document systems, standards and site secrets.
- PHPUnit tests and an end-to-end test that blurs a seeded site and checks the database, the
  assets folder, the front end and the CMS.

[Unreleased]: https://github.com/normann/silverstripe-local-data-blurrer/compare/2.0.0...HEAD
[2.0.0]: https://github.com/normann/silverstripe-local-data-blurrer/compare/1.0.0...2.0.0
[1.0.0]: https://github.com/normann/silverstripe-local-data-blurrer/releases/tag/1.0.0
