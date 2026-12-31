# flarum-translations-builder

Builder for [rob006-software/flarum-translations](https://github.com/rob006-software/flarum-translations) - collects
translation sources from Flarum extensions, keeps Weblate and the translations monorepo in sync, splits translations into
`flarum-lang/*` language packs and releases them.

There are two production instances, one per Flarum line, with the same code but different `translations` branches:

| Flarum | `translations` branch | Language packs branches          |
|--------|-----------------------|----------------------------------|
| 1.x    | `master`              | `master` / `main`                |
| 2.x    | `flarum2`             | `2.x` (a few use `3.x`-`5.x`)    |

Both instances work on the **same** `flarum-lang/*` repositories. The line is selected by `params['flarumVersion']`
in `config/local.php`, and everything version-dependent goes through `app\helpers\FlarumVersion`.

Languages and language packs are configured once, in the builder (`config/translations/`), and are shared by both lines.
The only line-specific part is the branch of each language pack, stored in `metadata/branches.json` in the translations
repo (there is no fallback - a language pack without an entry fails loudly).

> [!WARNING]
> Almost every command writes to public repositories (translations repo, language packs, pull requests, releases,
> forum posts). Without `--push`, most commands only change local clones, but **`translations/split` and all
> `release/*` commands push regardless of `--push`**. Use `--dryRun=1` where it exists, and test ad-hoc code through
> `test/*` actions (see [Testing](#testing)).


## Cheat sheet

```bash
./yii                                   # list all commands
./yii help translations/split           # arguments and options of a command

./cron                                  # regular sync - run every 10 minutes on prod

./yii translations/split pl --push      # split translations only for Polish language pack
./yii readme/update-subsplits pl --push # update README of Polish language pack
./yii readme/update-agents pl --push    # update AGENTS.md/CLAUDE.md of Polish language pack
./yii release/pr pl                     # create/update release PR for Polish language pack
./yii release/merge pl                  # merge approved release PR (normally done by webhook)
./yii release/check-pull-requests --dryRun=1 --verbose=1

./yii janitor/components                # list extensions that should be removed from translations
./yii janitor/remove-extension vendor-ext
./yii janitor/migrate-extension old-ext-id new-ext-id
./yii janitor/orphans                   # find (and remove) files for unknown components/languages
./yii janitor/reset-rate-limit-for-extension vendor/package

./yii queue/info                        # queue status
```


## Common conventions

**Arguments.** Array arguments are comma-separated: `./yii translations/split pl,de,fr`. An empty list means "all".
Every command accepts an optional last argument with path to translations config
(default: `@app/translations/config.php`), which is practically never used.

**Options** (defined in `app\components\ConsoleController`, but each command whitelists which of them are accepted -
check `./yii help <command>`):

| Option        | Default | Meaning                                                                                   |
|---------------|---------|-------------------------------------------------------------------------------------------|
| `--update`    | `1`     | Pull `translations/` repo (or the builder itself for `self-update`) before running.       |
| `--commit`    | `0`     | Commit changes (`config/update` commits by default).                                      |
| `--push`      | `0`     | Commit **and** push changes.                                                              |
| `--frequency` | -       | Seconds. Skip the run if the same inputs were already processed within this time.         |
| `--verbose`   | `0`     | Print git output / progress. Cron-oriented commands are silent without it.                |

**Frequency limit.** `--frequency=N` skips the command when it was already run within `N` seconds **for the same
input** - the limit key contains a hash of the relevant state (config, sources, translations, subsplit translations,
week number, etc.), so any real change in inputs makes the command run immediately anyway. Without `--frequency`
the command always runs. Keys are stored in the file cache (`runtime/cache`) for 31 days.

**Locks.** Each action takes a mutex for itself (waits up to 15 minutes, then fails with
`Cannot acquire lock for ...`), and repositories are locked while in use, so overlapping cron runs are safe.


## Schedule

Both instances run the same schedule:

| Commands                                                                                                                    | When                                                                     |
|-----------------------------------------------------------------------------------------------------------------------------|--------------------------------------------------------------------------|
| `queue/single-listen`                                                                                                       | every minute                                                             |
| `config/update-core`, `config/update`, `translations/update`, `translations/split`, `readme/update`, `extensions/detect-new 10` | every 10 minutes (via `./cron`), with 6 hours rate limit                 |
| `translations/inherit`                                                                                                      | every 10 minutes (via `./cron`), with 24 hours rate limit                |
| `translations/update-inheritors-status`, `stats`, `weblate/update-priorities`, `weblate/update-units-flags`, `release/check-pull-requests` | daily, in the morning                          |
| `translations/update-outdated-translations-metadata`, `translations/update-outdated-subsplits-metadata`                    | weekly, on Sunday morning                                                |
| `janitor/logs`                                                                                                              | daily, at night                                                          |

Every batch (`./cron`, daily, weekly) starts with `self-update`. Rate limit means `--frequency`, so a command runs
earlier when its input changes. `./cron` runs its steps sequentially - see the script for the order.

**Not scheduled - run manually:**

* `translations/prepare-minor-release` - on important Flarum releases (removes outdated translations, bumps required
  Flarum version and minor version of language packs, creates release PRs).
* `automation/pause`, `automation/resume` - around big manual changes, like a minor release.
* `release/pr`, `release/merge` - when automation needs a nudge.
* `janitor/*` - housekeeping, from time to time.
* `github/sync-maintainers`, `weblate/sync-maintainers` - after changing maintainers in config.
* `github/sync-details` - after adding a language pack or changing its `discussThreadId`.
* `github/set-default-branch` - after adding a language pack or changing its branch in `metadata/branches.json`.
* `forum/sync-discussion` - when adding a language pack or changing the first post template.
* `readme/update-agents` - when adding a language pack or changing the `AGENTS.md` template.
* `readme/update-git-files` - when adding a language pack or changing the `.gitattributes`/`.gitignore` template.
* `readme/update-composer` - when adding a language pack, changing the `composer.json` template, maintainers,
  `discussThreadId` or language names/direction.
* `readme/update-extend` - when adding a language pack or changing the `extend.php` template.
* `translations/update-dayjs` - from time to time, to pick up Day.js locale fixes.


## Commands

### `self-update`

```bash
./yii self-update [--update=1] [--force=1]
```

Pulls the builder itself (`master` branch), runs `composer install`, and pulls `translations/` repo (skipped with
`--update=0`). Run before every cron batch so all commands use fresh code. It fails when automation is paused (which stops
the whole batch) - use `--force=1` to deploy changes anyway.

### `automation/*` - pausing queue and cron

```bash
./yii automation/pause [reason]
./yii automation/resume
./yii automation/status
```

`pause` stops the queue and cron batches of this instance until `resume` is called - the other Flarum line needs to be
paused separately. Commands executed manually work as usual (except `self-update` and `queue/run`).

* Queue worker keeps running, but it does not pick up any jobs. New jobs (like approvals from webhook) are still added to
  the queue, and they are processed after `resume`.
* `./cron` exits silently before its next step. Daily and weekly batches are stopped by failing `self-update` - it prints
  a message, so forgotten pause is reported by cron at least once a day.
* Work that has already started is not interrupted - `pause` and `status` print the number of running jobs.

The pause is stored in `runtime/automation-paused`.

### `config/*` - extensions config

Config of components lives in the translations repo, in `config/components.php`.

```bash
./yii config/update-core [--push] [--frequency=N]
./yii config/update [--push] [--frequency=N]
./yii config/update-built-in-languages <extensionIds>
```

* `config/update-core` - points `core` and `validation` components to the last release of the two last minor versions
  of `flarum/core` (versions from Packagist, files from `flarum/flarum-core` repo) and sets `supportedVersions` in
  `config.php` to match (`x.y.0` of each tracked minor + `x.99.99`). Only stable releases of the current Flarum line are
  tracked. It fails hard and changes nothing if anything looks wrong: API error, a URL that does not return valid YAML,
  a version older than the configured one, or config sections that do not match the expected format exactly (so
  manual edits block it until the format is restored). Commits by default.
* `config/update` - refreshes config of every extension component (URLs of stable/beta translation sources). Commits
  **by default**, one commit per extension (`[1.x] Update config for vendor/package`).
* `config/update-built-in-languages ext-a,ext-b` - as above, but also detects languages that are bundled in the
  extension repository and saves them in `__builtInLanguages` (these languages are then skipped for that component).
  Only changes the file - review and commit manually.

### `translations/*` - translations monorepo

```bash
./yii translations/update [--push] [--frequency=N]
./yii translations/inherit [inheritorIds] [--push] [--frequency=N]
./yii translations/split [subsplitIds] [--push] [--frequency=N]
./yii translations/update-inheritors-status [--push]
./yii translations/import <sourceFile> <componentId> <language> [--push]
./yii translations/update-dayjs [subsplitIds] [--push]

./yii translations/update-outdated-translations-metadata [--push]
./yii translations/update-outdated-subsplits-metadata [--push]
./yii translations/prepare-minor-release <flarumVersion> [subsplitIds] [--range='-1 year'] [--push] [--verbose=1]
```

* **`update`** - downloads English sources from extensions into `sources/*.json` and updates translation files of
  every language (adds new keys as empty strings). Weblate picks it up from the repo.
* **`inherit`** - copies translations between related languages (e.g. `de` → `de@formal`, `sr_Cyrl` → `sr_Latn`), one
  commit per inheritor. Inheritors are configured in `translations/config/inheritors.php`; bookkeeping is in
  `metadata/inheritors/<id>.json`. Manual overrides in the inheriting language are never replaced.
* **`update-inheritors-status`** - regenerates `status/inheritors/` (differences between inheriting languages).
* **`split`** - writes YAML translations into each language pack repository (`runtime/subsplits/*`) and commits
  `Sync translations with main repository` with `Co-authored-by` trailers for translators, then updates README
  (as `readme/update-subsplits`) and pushes both commits. Then, if releases are
  enabled for the language pack, creates or updates the release PR (see [`release/*`](#release---language-packs-releases)).
  Per-language-pack frequency limit, so only changed packs are processed. Errors in one pack do not stop others.
  ⚠️ The release PR step always pushes, even without `--push`.
* **`import`** - imports a YAML file (Flarum format, e.g. from an existing language pack) into
  `translations/<language>/<componentId>.json`. Non-empty strings from the file override existing translations.
  `sourceFile` may be a Yii alias.
* **`update-dayjs`** - updates the Day.js locale in `locale/config.js` of language packs with `dayjsLocale` in
  `config/translations/subsplits.php` (for multi-language packs - in variant config; packs without it keep a manually
  maintained `config.js`). Downloads the compiled locale of the latest Day.js 1.x from unpkg.com and regenerates the
  whole file (source links + compiled locale + `dayjs.locale('<locale>')` - Flarum never activates the Day.js locale
  itself). Nothing is written when only the Day.js version differs, so a new Day.js release alone does not produce a
  changelog entry and release. When `config.js` changes, links to Day.js locale source in `README.md` are updated too
  (a pack without such a link gets a warning).

**Outdated translations lifecycle** - translations for keys removed from English source (and language pack files for
components that no longer exist) are not removed immediately:

1. `update-outdated-translations-metadata` (weekly) - records the date when each translation became outdated in
   `metadata/outdated-translations/<language>.json`.
2. `update-outdated-subsplits-metadata` (weekly) - records outdated YAML files in language packs (files that do not
   match any component valid for the pack) in `metadata/outdated-subsplits/<subsplitId>.json`.
3. `prepare-minor-release` (manual) - removes everything that became outdated more than a year ago (`--range`).

**`prepare-minor-release`** prepares a new minor release of language packs, for example
`./yii translations/prepare-minor-release 2.1 --push`:

1. Refreshes outdated translations metadata, removes old outdated translations and bumps release minor version in
   `metadata/versions.json` - only for packs that already released the current minor, so it is safe to run it again if
   some packs failed. This is pushed before touching language packs.
2. In each language pack: removes old outdated files, sets `flarum/core` constraint in `composer.json` (`2.1` = `^2.1`),
   syncs translations and updates README.
3. Creates release PRs or updates existing ones to the new version. If an existing PR is already queued for auto-merge,
   the `ci-merge-queued` label is removed, which postpones the merge by 7 days (unless the PR is open for more than 30
   days). Nothing is tagged until PRs are merged in the usual way (approval or auto-merge). A pack without changes in
   translations gets a PR too, if required Flarum version changed.

Without `--push` only local clones are changed (and the next command discards it), so it can be used as a preview.
Required Flarum version cannot be lowered and must belong to the current line. All components need to have sources, so
run `translations/update --push` first if the command asks for it. Recommended procedure on production:

```bash
./yii automation/pause "minor release"
./yii translations/update --push
./yii translations/prepare-minor-release 2.1 --push --verbose=1
./yii automation/resume
```

### `readme/*` - READMEs and status pages

```bash
./yii readme/update [--push] [--frequency=N]
./yii readme/update-subsplits [subsplitIds] [--push] [--frequency=N]
./yii readme/update-agents [subsplitIds] [--push]
./yii readme/update-git-files [subsplitIds] [--push]
./yii readme/update-composer [subsplitIds] [--push]
./yii readme/update-extend [subsplitIds] [--push]
```

* `readme/update` - updates translations repo: extensions and language lists in `README.md` (between
  `<!-- *-list-start -->` / `<!-- *-list-stop -->` markers), `status/summary.md`, `status/licenses.md` and
  `status/language-packs.md`.
* `readme/update-subsplits` - updates generated parts of `README.md` (English) and its optional translated copies
  (`README-*.md`, like `README-pl.md`) in each language pack. Text outside of markers is maintained manually, and
  missing markers are ignored. `translations/split` does the same for every synced pack (before it opens the release
  PR), so this command is not scheduled - use it after changing maintainers, supported Flarum versions
  (`FlarumVersion::SUPPORTED`) or locale files. Phrases in translated copies come from
  `resources/locale/subsplits/<subsplitId>.json` (English if there is no translation). Supported markers:
  * `<!-- {flarum,fof,various,premium,all}-extensions-list-start -->` - translations status tables,
  * `<!-- flarum-lines-start -->` - version of Flarum described by the current branch and links to other branches,
  * `<!-- flarum-version-start -->` - minimal Flarum version from `composer.json` (inline, do not start a line with it),
  * `<!-- maintainers-start -->` - maintainers, or information that there are none,
  * `<!-- install-command-start -->`, `<!-- unstable-command-start -->` - `composer require` commands.
* `readme/update-agents` - creates/updates `AGENTS.md` and `CLAUDE.md` (`@AGENTS.md`) in each language pack. They tell
  AI agents that `locale/*.yml` files are generated and fixes belong to the translations repo (branch of the current
  instance). Existing files not generated by builder (`AGENTS.md` without the generated marker on the first line,
  `CLAUDE.md` with other content) are skipped with a warning. Files are outside of `locale/`, so they never show up in
  the changelog or trigger a release.
* `readme/update-git-files` - creates/updates `.gitattributes` and `.gitignore` in each language pack, from templates
  in `ReadmeController::GIT_FILES`. Existing files are always overwritten (custom rules are not preserved).
* `readme/update-composer` - overwrites `composer.json` in each language pack (`ComposerJsonGenerator`). Everything
  comes from config: English language name (title, description), `nativeName` and `direction` from
  `config/translations/languages.php` (`extra.flarum-locale`), maintainers as authors, `discussThreadId` as
  `support.forum` (the "Discuss" link in admin panel), `localeCode` from subsplits config,
  `flarum-lang/utils` for multi-language packs and branch alias for non-version branches (like `master`, major
  version from `metadata/versions.json`). Only the `flarum/core` constraint and the icon are preserved from the
  existing file. `localeCode` (default: subsplit ID) must never change - forums store it in settings. Files are
  outside of `locale/`, so they never trigger a release.
* `readme/update-extend` - overwrites `extend.php` in each language pack (`ExtendPhpGenerator`): `LanguagePack`
  extender, or `LanguagePackWithVariants` from `flarum-lang/utils` for multi-language packs (label from
  `variantsLabel`, variant names from `nativeName` of each variant, default variant = variant of main `language`).
  Packs with the current Flarum version in `customExtendPhp` (zh_Hans on 1.x) are skipped. Files are outside of
  `locale/`, so they never trigger a release.

### `extensions/*` - new extensions

```bash
./yii extensions/detect-new [limit=2] [--push] [--frequency=N] [--useCache=1]
./yii extensions/pending [--push] [--frequency=N]
./yii extensions/list [--useCache=1]
./yii extensions/update-cache [--removeOutdated=1] [--push]
```

* **`detect-new`** - finds extensions (Packagist, plus premium ones from `cache/extiverse.json`) with translation sources that are not in the translations
  repo yet, and opens pull requests adding them - at most `limit` new PRs per run (cron uses 10). PRs are created from
  the fork `robbot006/flarum-translations` (local clone: `runtime/translations-fork`), branches are prefixed per Flarum
  line (`FlarumVersion::newPrPrefix()`). Also regenerates `status/pending.md`.
* **`pending`** - only regenerates `status/pending.md` (list of extensions with open PRs).
* **`list`** - prints Markdown list of supported extensions.
* **`update-cache`** - saves Extiverse API response for premium extensions into `cache/extiverse.json` in translations
  repo (the API is not public). Entries are merged with the old cache unless `--removeOutdated=1`. Disabled in `./cron`.

`--useCache=1` uses cached extensions list instead of fetching it again (faster for repeated manual runs).

Extensions that repeatedly fail to process are ignored for 1-6 months; the same happens for detected language packs
and outdated extensions. Use `janitor/reset-rate-limit-for-extension` to clear it.

### `stats`

```bash
./yii stats [languageCodes] [--push] [--frequency=N]
```

Default action `stats/update`. Regenerates `status/<language>.md` (translation status of every extension) for all or
selected languages. Commit: `Update translations status as per <date>`.

### `weblate/*`

```bash
./yii weblate/update-priorities
./yii weblate/update-units-flags [--frequency=N]
```

Both only talk to Weblate API - nothing is committed.

* `update-priorities` - sets priority of Weblate components: `flarum/*` very high, others by monthly downloads
  (≥200 high, ≥100 medium, ≥20 low, otherwise very low; premium extensions use subscribers count × 2).
* `update-units-flags` - adds `ignore-same` flag to units whose source is a reference (`=> core.ref.something`), so
  Weblate does not warn about translations identical to source.

```bash
./yii weblate/sync-maintainers [subsplitIds] [--dryRun=0] [--verbose=1]
```

Synchronizes members of `Flarum@Language maintainer - <language>` groups (e.g. `Flarum@Language maintainer - pl`)
with `weblateMaintainers` from `config/translations/subsplits.php` - adds missing users and removes users that are not
listed. For multi-language packs, maintainers are synced to groups of all variants (e.g. `de` and `de@formal`).
Groups are not created automatically: a missing group is reported only if the language pack has maintainers. Groups
are shared by both Weblate projects (1.x and 2.x), so it is enough to run it in one instance.
**Dry run by default** - it only lists changes, `--dryRun=0` applies them.

### `github/*` - language packs repositories administration

```bash
./yii github/sync-maintainers [subsplitIds] [--dryRun=0] [--verbose=1]
./yii github/sync-details [subsplitIds] [--dryRun=0] [--verbose=1]
./yii github/set-default-branch [subsplitIds] [--dryRun=0] [--verbose=1]
```

These commands need more permissions than the bot has, so they use the `gh` CLI with the account logged in on the
current machine (`gh auth status`). They are meant to be run manually, never from cron.

* **`sync-maintainers`** - synchronizes direct collaborators of language pack repositories with `maintainers` from
  `config/translations/subsplits.php`. Maintainers get `triage` permission (enough to approve PRs, change labels and
  close issues) - except members of the `flarum-lang` organization, which can only have `admin` for direct access.
  Direct collaborators and pending invitations of users that are not maintainers are removed. `robbot006` is ignored.
  New users get an invitation, which they need to accept. Languages and branches do not matter here, so it is enough
  to run it in one instance. **Dry run by default** - it only lists changes, `--dryRun=0` applies them.
* **`sync-details`** - synchronizes details of language pack repositories (the "About" section): description
  (`<Language> Language Pack for Flarum`), website (`https://discuss.flarum.org/d/<discussThreadId>`, only for packs with
  `discussThreadId` - others keep their current website) and topics (`flarum`, `flarum-extension`,
  `flarum-language-pack` - other topics are removed). "Include in the home page" settings are not available in GitHub
  API, so they are not handled. It is enough to run it in one instance. **Dry run by default**.
* **`set-default-branch`** - sets default branch of language pack repositories to the branch used by the current
  instance (from `metadata/branches.json` in translations repo). Repositories without that branch are skipped.
  ⚠️ The result depends on the instance - run it only from the instance of Flarum line which should be the default.
  **Dry run by default**.

### `forum/*` - language packs discussions

```bash
./yii forum/sync-discussion <subsplitIds> [--dryRun=0] [--verbose=1] [--tags=extensions,languages]
```

* **`sync-discussion`** - creates a discussion on the forum (`flarumApi` component, discuss.flarum.org) for language
  packs without `discussThreadId`, and saves its ID in `config/translations/subsplits.php` (uncommitted - review and
  commit it). For packs with `discussThreadId` it updates the first post of the discussion (skipped if unchanged) -
  **manual changes in the first post are overwritten**. Title and post are generated by
  `LanguagePackDiscussionGenerator` and cover both Flarum lines, so it is enough to run it in one instance. New
  discussions get tags from `--tags` (slugs). **Dry run by default** - it only lists changes, `--dryRun=0` applies
  them; `--verbose=1` prints the generated post before any request to the forum, so a dry run with `--verbose=1`
  is a way to get the post for manual edition.

### `release/*` - language packs releases

```bash
./yii release/pr <subsplitId> [--previousVersion=x.y.z] [--nextVersion=x.y.z]
./yii release/merge <subsplitId>
./yii release/check-pull-requests [subsplitIds] [--dryRun=1] [--verbose=1]
```

How releases work:

1. `translations/split` creates/updates branch `release/<pack branch>` with a changelog draft and opens a PR titled
   ``Release `x.y.z` `` (release notes live between `<!-- release-notes-begin -->` markers in PR body - keep them
   intact). Version is taken from the PR title on merge, so it can be edited in the title. Older release PRs may still
   be drafts - they are marked as ready for review right before merge.
2. Maintainer approves the PR → GitHub webhook (`POST /github/language-subsplit`) → `MergeReleasePullRequestJob` in
   queue → PR is merged, tagged, GitHub release is created and release is announced (on the forum if
   `discussThreadId` is configured for the pack, otherwise as a PR comment with announcement to copy).
3. **Auto-merge fallback**: 7 days after opening the PR the bot adds `ci-merge-queued` label with a comment, and merges
   the PR once the label is present for 24 hours. Removing the label postpones the merge by 7 days (then the label is
   added again by the daily check). PRs open for more than 30 days get a final notice and are merged 24 hours later,
   regardless of the label.

Versions: release `major.minor` for each pack is stored in `metadata/versions.json` in translations repo (missing entry =
`1.0` / `2.0` depending on Flarum line, `null` = releases disabled). Previous version is the newest tag reachable from
the pack branch, next one is `major.minor.0` for a new minor or previous patch + 1.

* **`pr`** - creates/updates the release PR manually (the same as `translations/split` does). `--previousVersion` /
  `--nextVersion` override detected versions. Pushes and opens PRs.
* **`merge`** - merges the release PR of the pack if it is approved by a maintainer - the same as webhook does.
  Useful when the webhook failed.
* **`check-pull-requests`** (daily) - fallback for lost queue jobs, for packs with auto-merge enabled: deletes release
  branches without PR (or with PR closed more than 1 hour ago), and queues auto-merge for open PRs older than 7 days.
  Silent unless something fails; `--verbose=1` shows what happens, `--dryRun=1` shows what would be done.
  ⚠️ Even when testing something unrelated, use `--dryRun=1` - without it, jobs are pushed to the real queue.

Release notes (`CHANGELOG.md`, GitHub release) are always in English; the forum announcement is localized with
`resources/locale/subsplits/<subsplitId>.json` (ICU MessageFormat, translated on Weblate, falls back to `en.json`).

### `janitor/*` - housekeeping

```bash
./yii janitor/components [--useCache=1]
./yii janitor/branches [--useCache=1]
./yii janitor/remove-extension <extensionId>
./yii janitor/migrate-extension <oldExtensionId> <newExtensionId>
./yii janitor/orphans
./yii janitor/reset-rate-limit-for-extension <vendor/package>
./yii janitor/logs
```

* **`components`** - lists components whose extension no longer has translation sources or is not valid anymore -
  candidates for removal. Markers: `X` abandoned, `!` outdated, `?` unknown.
* **`branches`** - lists branches in the fork (`runtime/translations-fork`) with new-extension PRs that are no longer
  needed. Only prints - delete them manually.
* **`remove-extension`** - removes extension from `config/components.php` and deletes its source and translation files
  in `translations/`. Does not commit - review and commit manually.
* **`migrate-extension`** - moves config, source and translations from old extension ID to new one (e.g. after the
  extension was renamed/forked). Does not commit.
* **`orphans`** - finds source/translation files that do not match any component or language, and asks to delete
  them.
* **`reset-rate-limit-for-extension`** - clears "ignore this extension" cache (failures, detected language pack,
  detected outdated extension) for given package name.
* **`logs`** (daily) - removes files older than 1 month from `runtime/git-logs`.

### `queue/*` - background jobs

```bash
./yii queue/single-listen   # run worker, unless another one is already running (used by cron)
./yii queue/listen          # run worker in foreground
./yii queue/run             # process all waiting jobs and exit
./yii queue/info            # queue statistics
./yii queue/exec ...        # internal - executes single job
./yii queue/remove <id>
./yii queue/clear
```

File queue in `runtime/queue` (TTR 15 minutes, 10 attempts), log in `runtime/logs/queue.log`. Jobs (`jobs/`):

| Job                                  | Queued by                                         | Does                                                          |
|--------------------------------------|---------------------------------------------------|---------------------------------------------------------------|
| `MergeReleasePullRequestJob`         | webhook after maintainer approval                 | merges and releases the pack                                  |
| `QueueMergeReleasePullRequestJob`    | release PR creation (7 days delay), daily check   | adds `ci-merge-queued` label + comment, queues auto-merge     |
| `AutoMergeReleasePullRequestJob`     | `QueueMergeReleasePullRequestJob` (~25h delay)    | merges the PR if the label is present for 24h                 |
| `AnnounceReleaseOnForumJob`          | merge, if `discussThreadId` is configured         | posts announcement on Flarum forum and links it in the PR     |

To drop a job queued by mistake (before a worker picks it up), use `queue/remove <id>` - the ID is the number in
`runtime/queue/job<id>.data`.


## Web endpoint

`public/index.php` serves only the GitHub webhook `POST /github/language-subsplit`
(`controllers/GithubController`): handles `pull_request_review` events for release PRs and queues
`MergeReleasePullRequestJob` when a maintainer (owner/member/collaborator) approves.


## Testing

* Run everything with `php7.3` locally (`php7.3 yii ...`) - this is the production PHP version.
* `test/*` (`commands/TestController`) is a scratch controller for ad-hoc code: add a temporary action, run it,
  restore the file. It defaults to `--update=0`.
* Safe order: `php7.3 -l` → read-only runs → `--dryRun=1` → real run.
* Local config (API tokens, Flarum line) is in `config/local.php` (template: `config/templates/local.php`), environment
  (`YII_ENV`, `YII_DEBUG`) in `config/environment.php`.


## Where things are

| Path                                 | What                                                                  |
|--------------------------------------|-----------------------------------------------------------------------|
| `translations/`                      | clone of the translations monorepo (branch depends on Flarum line)    |
| `config/translations/`               | `languages.php` and `subsplits.php` (language packs, maintainers) - shared by both Flarum lines |
| `translations/config.php`            | main translations config, includes files from `translations/config/`  |
| `translations/config/`               | `components.php`, `inheritors.php`, `ignored-extensions.php`          |
| `translations/metadata/`             | `branches.json` and `versions.json` of language packs, inheritors and outdated translations bookkeeping |
| `runtime/subsplits/`                 | clones of language pack repositories                                  |
| `runtime/translations-fork/`         | clone of the fork used for new-extension PRs                          |
| `runtime/logs/`, `runtime/git-logs/` | app logs, git command logs                                            |
| `resources/locale/subsplits/`        | localized phrases used in language packs READMEs and announcements    |
| `commands/`                          | console commands                                                      |
| `components/`, `models/`, `jobs/`    | the rest of the code                                                  |
