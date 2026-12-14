# Silverstripe Local Data Blurrer

[![CI](https://github.com/normann/silverstripe-local-data-blurrer/actions/workflows/ci.yml/badge.svg?branch=1)](https://github.com/normann/silverstripe-local-data-blurrer/actions/workflows/ci.yml)
[![Latest Stable Version](https://img.shields.io/packagist/v/normann/silverstripe-local-data-blurrer.svg)](https://packagist.org/packages/normann/silverstripe-local-data-blurrer)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE)

A build task for **local copies** of Silverstripe 5 sites. It takes a database and `assets`
folder imported from production, UAT or dev and removes everything that can identify a person,
every unpublished change, and every real file, **without deleting the records the site needs**.
The front end and the CMS keep working with the same pages, relations and IDs.

What a blurred site looks like:

| Before | After |
|---|---|
| Member 123: Jane Smith, jane.smith@agency.govt.nz | Normann123 Lou123, normann+123@example.co.nz |
| Donation 42 from Hemi Walker, 021 555 123, "In memory of my father" | Normann42 Lou42, 000 000 42, "Blurred" |
| CRM contact row 7 | Same row, blurred names, emails and phones |
| Page with a draft edit not yet published | Draft reverted to what is live |
| Page or StandardVersion that was never published | Row kept, text replaced with "Unpublished content", URL `unpublished-<id>` |
| 40 old versions of a page | Only the current draft/live version |
| `assets/Uploads/Budget-2027-CONFIDENTIAL.xlsx` (protected) | `assets/Uploads/normannlou.xlsx`, a valid empty spreadsheet, same File ID |
| `<a href="/assets/Uploads/Minister-letter.pdf">` in content | `<a href="/assets/Uploads/normannlou.pdf">` |

`Normann`, `Lou`, the email address and `normannlou` come from each developer's **own `.env`**.
The module's defaults are generic (`Blurred{id}`, `User{id}`, `blurred+{id}@example.invalid`,
`placeholder`).

## Versions

| Branch | Release | Silverstripe | PHP |
|---|---|---|---|
| `1` | 1.x | 5 | 8.1+ |
| `2` | 2.x | 6 | 8.3+ |

This is the README for branch `1` (Silverstripe 5). Both branches share the same
features and configuration; only the task's command line differs.

## Why not an existing module?

[sunnysideup/database-share-clean-up](https://github.com/sunnysideup/silverstripe-database-share-clean-up)
is the closest. It anonymises fields that look sensitive and removes old versions, but it does not
replace files, does not handle unpublished drafts, and does not build values from the record ID.
Picsum/placeholder modules replace images only. This module does all of these together, with one
config file.

## Requirements

- PHP 8.1+
- Silverstripe 5 (`silverstripe/framework` ^5.0, `silverstripe/versioned` ^2.0, `silverstripe/assets` ^2.0)
- MySQL or MariaDB
- Optional: Fluent (localised tables are handled), userforms, comments, MFA, queued jobs, session
  manager (rules for them switch on automatically when they are installed)

## Installation

The module is meant for development only, so require it as a dev dependency:

```bash
composer require --dev normann/silverstripe-local-data-blurrer:^1
```

Or from a clone on your machine, to try changes to the module:

```json
"repositories": [
    { "type": "path", "url": "../silverstripe-local-data-blurrer" }
]
```

Then flush: `vendor/bin/sake dev/build flush=1`.

## Set up your local `.env`

These values stay on your machine. Never commit them.

```dotenv
# Required before anything is changed. Dry runs work without it.
LOCAL_DATA_BLURRER_ALLOWED=true

# Your identity. {id} (the record's original ID) is added automatically.
LOCAL_DATA_BLURRER_FIRST_NAME="Normann"           # FirstName -> Normann123
LOCAL_DATA_BLURRER_LAST_NAME="Lou"                # Surname   -> Lou123
LOCAL_DATA_BLURRER_EMAIL="normann@example.co.nz"  # Email     -> normann+123@example.co.nz
LOCAL_DATA_BLURRER_FILE_NAME="normannlou"         # Files     -> <folder>/normannlou.<ext>

# Optional: every member gets this password, so you can log in as any user to test roles.
# Leave it out and all passwords are removed (log in with SS_DEFAULT_ADMIN_USERNAME / _PASSWORD).
LOCAL_DATA_BLURRER_PASSWORD="local-only-password"
```

Use an email address whose `+` aliases arrive in a mailbox you own, or one on a domain that can't
receive mail, so a local test can never email a real person.

## Run it

Always start with a dry run. It changes nothing and reports what would happen.

```bash
vendor/bin/sake dev/tasks/blur-local-data                                     # dry run
vendor/bin/sake dev/tasks/blur-local-data confirm=1
vendor/bin/sake dev/tasks/blur-local-data confirm=1 only=members,assets
vendor/bin/sake dev/tasks/blur-local-data confirm=1 skip=assets
```

`only` and `skip` take rule names (e.g. `members`, `donations`) and these step names:
`rules`, `versioned`, `auto_mask`, `assets`.

Then flush, so resized images and templates are rebuilt: `vendor/bin/sake dev/build flush=1`.

The task can be run more than once. Each run is recorded in the `LocalDataBlurrerLog` table.

### Recommended workflow

1. Import the production/UAT database and assets into your local site.
2. Run the dry run, read the report, add rules for anything project-specific (see recipes below).
3. Run with `confirm=1`.
4. Delete the original dump and the original assets archive from your machine.
5. If a blurred copy is needed somewhere else (a teammate, a cloud dev environment, an AI coding
   session), export it from this local site (`sspak save`, `mysqldump`) and share that, never the
   original.

## Safety guards

The task refuses to run when:

- it is not run from the command line (`can_run_in_browser` is false);
- the environment type is `live`, whatever the config says;
- the environment type is not in `allowed_environment_types` (default: `dev` only);
- the database name matches `refuse_database_patterns` (default: names containing `prod` or `production`);
- `LOCAL_DATA_BLURRER_ALLOWED` is not `true` in `.env` (dry runs don't need it).

There is no undo. Take a backup of your local database first if you might need the original.

## What it does, in order

1. **Delete rules.** Throwaway security, session and job tables are emptied: password history,
   "remember me" hashes, login attempts, login sessions, MFA registrations, queued jobs (so
   production emails and syncs don't run on your machine), campaigns.
2. **Versioned.** Applies to every Versioned class: SiteTree, File, elemental blocks, DMS
   documents, StandardVersion and so on, including Fluent localised tables.
   - Draft edits to published records are reverted to the live version.
   - Records that were never published keep their row, but their text columns become
     `Unpublished content` and their `URLSegment` becomes `unpublished-<id>`. Columns that hold
     structure rather than content (ClassName, Status, Type, Code, Locale...) and values that look
     like JSON or serialised PHP are left alone, so nothing breaks.
   - Version history is cut down to the current draft and live versions.
3. **Auto-mask.** Every column of every table, including raw CRM/DMS/shop tables that aren't
   DataObjects, is checked against name patterns (`*Email`, `*Phone`, `FirstName`, `Surname`,
   `*Address`, `DateOfBirth`, `BankAccountNumber`, `*Token`, `*Notes`...). Matching columns
   are blurred. This is a safety net for data nobody wrote a rule for.
4. **Explicit rules.** Your anonymise/keep rules run last, so they override the safety net.
   Members get their blurred names and emails, and the optional local password.
5. **Assets.** Every real file, published and protected, is deleted. Every File record keeps its
   ID, folder and extension but is renamed to `<placeholder_name>.<ext>` and points at a tiny valid
   file of that type. Links to `/assets/...` in content are rewritten to the new names.

Values are built from the record's **original ID**, so they are unique (unique email indexes still
work) and the same record has the same value in draft, live and history.

## Configuration

Everything lives under `Normann\LocalDataBlurrer\Blurrer`. The defaults, with comments, are in
[_config/local-data-blurrer.yml](_config/local-data-blurrer.yml). Add a project file, for example
`app/_config/local-data-blurrer.yml`, that loads after it:

```yaml
---
Name: app-local-data-blurrer
After: '#local-data-blurrer'
---
Normann\LocalDataBlurrer\Blurrer:
  rules:
    donations:
      class: App\Model\Donation
      fields:
        DonorName: full_name
        DonorEmail: email
        Amount: keep
```

Committing this file to the project is fine: it holds column names, not data. Personal values
belong in `.env`.

### Rules

```yaml
rules:
  rule_name:
    class: Fully\Qualified\DataObject   # its whole table hierarchy, plus _Live and _Versions
    table: Raw_Table_*                   # OR a raw table name; * and ? wildcards allowed
    action: anonymise                    # anonymise (default) | delete | keep
    where: '"Donation"."Amount" > 1000'  # optional SQL filter; quote columns as "StageTable"."Column"
    key: ContactID                       # raw tables only: the column used for {id} (default ID)
    fields:
      Column: masker
    enabled: false                       # switch a rule off (also works for the default rules)
```

- Rules for classes or tables that don't exist are skipped with a notice, so one config can serve
  several projects.
- Columns that don't exist are skipped with a notice.
- Prefer `anonymise` over `delete`. Deleting rows can break relations and CMS screens.
- Rules run in the order they are defined. Two rules on the same column: the later one wins.
- A rule with no `where` covers its columns for the auto-mask step. A rule with a `where` only
  covers the rows it selects, so the auto-mask step still blurs the other rows.

### Maskers

| Masker | Result |
|---|---|
| `first_name`, `last_name`, `full_name`, `email`, `phone`, `street_address`, `postcode`, `date_of_birth`, `ip`, `company`, `url`, `text` | The matching `identity` template, e.g. `Normann{id}` |
| `template:Donor {id}` | Your own template |
| `fixed:Some value` | The same value for every row |
| `hash` / `hash:12` | Salted one-way SHA-256 (optionally cut to a length). Equal values stay equal within one run, so joins on the column still match |
| `nullify` | `NULL`, or `''` / `0` / `1970-01-01` when the column is NOT NULL |
| `blank` | `''` |
| `zero` | `0` |
| `keep` | Leave the column alone. Also stops the auto-mask step touching it |
| `sql:CONCAT('Ref-', {id})` | A raw SQL expression. `{id}` is the key column, `{col}` this column |
| `php:App\Blurrer\MyMasker` | A class implementing `Normann\LocalDataBlurrer\Masker\ValueMasker`, called once per row |

Empty and NULL values stay empty (`preserve_empty: true`), so an optional field that was blank
stays blank.

A PHP masker:

```php
namespace App\Blurrer;

use Normann\LocalDataBlurrer\Masker\ValueMasker;

class OrgMasker implements ValueMasker
{
    // $context: table, column, id, identity (the identity templates)
    public function mask($value, array $context)
    {
        return 'Org-' . $context['id'];
    }
}
```

### Identity

```yaml
identity:
  first_name: 'Blurred{id}'        # LOCAL_DATA_BLURRER_FIRST_NAME overrides: '<value>{id}'
  last_name: 'User{id}'              # LOCAL_DATA_BLURRER_LAST_NAME
  full_name: '{first_name} {last_name}'
  email: 'blurred+{id}@example.invalid'   # LOCAL_DATA_BLURRER_EMAIL: 'local+{id}@domain'
  phone: '000 000 {id}'
  street_address: '{id} Blurred Street'
  postcode: '0000'
  date_of_birth: '1970-01-01'
  ip: '127.0.0.1'
  company: 'Organisation {id}'
  url: 'https://example.invalid/{id}'
  text: 'Blurred'
  password: ''                       # LOCAL_DATA_BLURRER_PASSWORD
```

Values are cut to the column's length, so `Normann123456` in a `Varchar(10)` becomes `Normann123`.

### Auto-mask

```yaml
auto_mask:
  enabled: true
  patterns:
    '/(preferred|known_?as)_?name$/i': first_name   # add your own; first match wins
  ignore:
    - 'SomeTable.PublicContactEmail'                # "Table.Column" or "Table" globs
    - 'Legacy_*'
```

A masker only writes columns of a type it fits: text maskers write text columns, `date_of_birth`
also writes date columns, `nullify` writes anything. A match on a column of the wrong type (an
`Int` called `Phone`, say) is reported and left alone; add an explicit rule if it holds personal
data.

### Versioned

```yaml
versioned:
  pending_changes: revert      # revert | keep
  unpublished: blur            # blur | delete | keep
  history: current_only        # current_only | keep
  blur_text: 'Unpublished content'
  blur_skip_pattern: '/(Class|ClassName|Type|Locale|Code|...)$/i'
  localised_suffixes: ['_Localised']
  overrides:
    'App\Model\StandardVersion': { history: keep }
  exclude:
    - 'App\Model\SomethingHarmless'
```

### Assets

```yaml
assets:
  mode: placeholder            # placeholder | keep
  placeholder_name: placeholder   # LOCAL_DATA_BLURRER_FILE_NAME overrides
  placeholder_dir: ''          # your own placeholder.<ext> set, relative to the project root
  scrub_asset_links: true
  keep_paths: ['web.config', 'error-*.html', '_tinymce/*', '_combinedfiles/*', '_graphql/*']
```

The module ships a valid, minimal file for each of the 73 extensions Silverstripe allows by
default (`placeholders/`, about 116 KB in total). Images are 1×1 pixels, office documents contain
one line, audio and video are a fraction of a second. Thumbnails, `[image]` shortcodes and
`[file_link]` shortcodes keep working. An extension without a shipped file gets a small text file.

The files were made by [tools/build_placeholders.py](tools/build_placeholders.py) (needs Python 3,
Pillow, ffmpeg and LibreOffice). Run it again to rebuild them, or point `placeholder_dir` at your
own set.

## Recipes

Example configs for common kinds of project data, in [docs/recipes](docs/recipes). Class and
field names in them are examples: check them against the project.

- [donations.yml](docs/recipes/donations.yml): donors, payment logs
- [crm.yml](docs/recipes/crm.yml): CRM contacts synced as DataObjects or raw tables
- [ecommerce.yml](docs/recipes/ecommerce.yml): orders, addresses, payments (SilverShop field names)
- [dms.yml](docs/recipes/dms.yml): synced or custom document systems
- [standards.yml](docs/recipes/standards.yml): standards with draft and unpublished versions
- [site-secrets.yml](docs/recipes/site-secrets.yml): API keys and settings stored in the database

## Known limitations

- **Folder names are not changed.** A folder named after a person or a confidential project keeps
  its name. Rename it with a rule on `SilverStripe\Assets\Folder` if needed.
- **One physical file per folder and extension.** All `.pdf` records in `Uploads/` point at the same
  `Uploads/normannlou.pdf`. That is fine for browsing and testing, but replacing or renaming one of
  them in the CMS can affect what the others show.
- Alt text and titles written inside content shortcodes are not changed.
- Free text that doesn't match a rule or pattern (a page that names a person in its published
  content, for example) is not detected. Published content is already public, so this is usually
  acceptable, but check sensitive projects by hand.
- MySQL/MariaDB only.
- Dry-run counts for version history are estimates.
- Tested locally with Silverstripe 5.4, PHP 8.3 and MariaDB 10.11, with and without Fluent 7. CI also
  runs PHP 8.1 and MySQL 8.0.

## Development

```sh
composer install
composer lint   # PHP code style
```

The PHP tests run in a Silverstripe project with this module installed from source, ie. with
`composer require --prefer-source`, or a symlinked Composer `path` repository (copies leave the tests out):

```sh
vendor/bin/phpunit vendor/normann/silverstripe-local-data-blurrer/tests/php
```

`tests/ci` holds an end-to-end test, which CI also runs. It installs a fresh Silverstripe 5 site with
this module, seeds personal data, drafts, unpublished records and files, checks the dry run and the
safety guard change nothing, blurs the data, then checks every table, the assets folder, the front
end and the CMS. To run it against a scratch database:

```sh
DB_HOST=127.0.0.1 DB_USER=root DB_PASSWORD=root DB_NAME=blurrer_ci tests/ci/install.sh /tmp/blurrer-ci '^5'
tests/ci/run.sh /tmp/blurrer-ci
```

## License

[BSD-3-Clause](LICENSE)
