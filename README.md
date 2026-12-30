# Kirby Trash

A proper trash can for [Kirby CMS](https://getkirby.com): deleted pages and
files are not removed instantly but moved to a trash where they can be
restored or deleted permanently — via a dedicated Panel area.

![The trash area in the Kirby Panel](.github/screenshot.png)

## How it works

Kirby fires `page.delete:before` / `file.delete:before` hooks while the
content still exists on disk. This plugin copies the affected page folder
(including all languages, files, subpages and `_changes` versions)
or the file (including all of its content files) into the trash storage and
then lets Kirby delete as usual.

If copying to the trash fails (disk full, missing write permissions, …),
the exception blocks the actual deletion — your content is never deleted
without a safety copy.

Restoring copies the item back to its original location. Parents are looked
up freshly (by UUID first, then by id), so renamed parent pages are handled
correctly. Content files are restored verbatim, which means **UUIDs survive**
and internal links keep working.

## Requirements

| Plugin | Kirby | PHP | Branch |
| --- | --- | --- | --- |
| 1.x | 6 | 8.3+ | `main` |
| 0.7.x | 5 | 8.2+ | `kirby-5` (maintained for now) |

The menu badge needs Kirby 6.0.1 or newer (Kirby 6.0.0 drops badges of
Panel menu entries); everything else works on 6.0.0 as well.

## Installation

### Composer

```
composer require sigtrygg-space/kirby-trash
```

On Kirby 5, pin the 0.7 line, otherwise Composer installs 1.x:

```
composer require sigtrygg-space/kirby-trash:^0.7
```

Existing Kirby 5 installs are safe: Composer's `^0.7` constraint never
updates them to 1.x.

### Manual download

Download and extract this repository to `site/plugins/kirby-trash` —
the [latest release](https://github.com/sigtrygg-space/kirby-trash/releases/latest)
for Kirby 6, a 0.7.x release for Kirby 5.

### Git submodule

```
git submodule add https://github.com/sigtrygg-space/kirby-trash.git site/plugins/kirby-trash
```

For Kirby 5, add `-b kirby-5` to track the maintenance branch.

## Panel

The plugin adds a **Trash** area to the Panel menu (trash icon); the menu
entry shows the number of trashed items as a badge. The area lists
all trashed items in a table with their original path, size, deletion date
and the remaining days until automatic cleanup. Trashed image files show
a thumbnail preview, trashed pages the first image of their folder as a
cover; other items carry the same type-based icons as Kirby's own file
lists. Clicking an item opens its details dialog. Items that are about to
expire are highlighted, and the badge switches to the warning color —
a last chance to restore before the automatic cleanup removes them.
Not sure yet? Every item can be kept longer via its options menu
(requires the `restore` permission): until a later date of your choice —
prefilled with one more retention cycle — or indefinitely, which
protects it from the automatic cleanup and from "Empty trash" (it can
still be restored, or removed via its own delete action). Each item
can be restored or deleted permanently; the header button empties the
whole trash (with a confirmation dialog showing the number of items
and total size — indefinitely kept items are spared and listed as
such).

On small screens the table is reduced to the most important columns; the
options menu of every row therefore also offers a details dialog with all
metadata (original path, size, deletion date, deleting user, time left),
a large preview for images and page covers, and the restore / delete
actions.

![The details dialog of a trash item](.github/screenshot-details.png)

## Options

```php
// site/config/config.php
return [
    // days until items are removed automatically.
    // -1 = keep forever. 0 is treated as invalid and
    // falls back to the default (30), so a misconfiguration
    // can never wipe the trash instantly.
    'sigtrygg-space.kirby-trash.retentionDays' => 30,

    // where trashed items are stored (string or closure).
    // default: site/storage/trash — custom folder setups have
    // to point this at their storage location
    'sigtrygg-space.kirby-trash.root' => null,

    // disable the trash entirely: deletions become permanent
    // again and the Panel area disappears. Also accepts a
    // closure for logic-driven switching, e.g. by environment:
    // 'enabled' => fn ($kirby) => $kirby->system()->isLocal() === false
    'sigtrygg-space.kirby-trash.enabled' => true,

    // show the number of trashed items as a badge on the Panel
    // menu entry (grey; orange while items expire soon, red when
    // a cleanup is due). false disables the badge; an array
    // restyles the regular state, e.g. ['theme' => 'notice'] for
    // the orange badge of 1.0.0 and earlier
    'sigtrygg-space.kirby-trash.badge' => true,

    // thumbnail previews for trashed image files and page covers.
    // thumbs are generated lazily as JPEG below the cache root and
    // removed together with their item. false disables previews;
    // a number (px) or CSS length string scales the table rows —
    // and with them the thumbnails, which follow Kirby's standard
    // row height by default
    'sigtrygg-space.kirby-trash.previews' => true, // or e.g. '3.5rem'

    // items expiring within this many days are highlighted in
    // the table and switch the badge to the warn theme.
    // 0 disables the warn state
    'sigtrygg-space.kirby-trash.warnDays' => 5,
    'sigtrygg-space.kirby-trash.warnTheme' => 'orange',

    // the badge's expiry lookup is cached persistently
    // (site/cache); set to false to disable the plugin cache
    'sigtrygg-space.kirby-trash.cache' => true,
];
```

### Storage location

By default the trash lives in `site/storage/trash/`, deliberately **outside**
of the content folder and outside of a typical Git deployment flow. If you
version your site with Git, add it to your `.gitignore`:

```
site/storage/
```

If the folder is not readable or cannot be created — typically in custom
folder setups where the storage location differs — the trash area shows a
warning explaining the problem instead of silently appearing empty.

Each trash entry is a folder containing the original data plus a `meta.json`
with the original path, size, deletion date, the deleting user and UUIDs.
The metadata carries a `version` field, and items written by older plugin
versions are migrated on read — trash contents survive plugin upgrades.

### Automatic cleanup

Expired items are removed whenever the trash area is opened; the area
then reports how many items were just cleaned up. So that expired
items never pile up invisibly, the menu badge does not disappear when
only expired items remain — it turns red and shows their number as a
"cleanup required" call to action. Kirby has no native cron; if you
want guaranteed cleanup on sites where nobody uses the Panel at all,
run the bundled CLI command (requires
[getkirby/cli](https://github.com/getkirby/cli)) as a cronjob:

```
kirby trash:cleanup
```

![The trash area reporting what the automatic cleanup just removed](.github/screenshot-cleanup-report.png)

## Permissions

By default only admins can see and manage the trash. Admins always have
access — a custom `admin.yml` blueprint cannot lock them out accidentally.
Other roles can be allowed via their role blueprint:

```yaml
# site/blueprints/users/editor.yml
title: Editor
permissions:
  sigtrygg-space.kirby-trash:
    access: true
    restore: true
    delete: false
```

- `access` — see the trash area and its contents
- `restore` — restore items and keep them longer: until a later date or
  indefinitely
- `delete` — delete items permanently, empty the trash and shorten the
  retention of an item

Shortening needs `delete` in addition to `restore`, because the automatic
cleanup then removes the item permanently at an earlier point. It covers
every date before the item's current expiry day, and any date for an item
that is kept indefinitely. The rule applies to logged-in users; PHP code
that calls the plugin without a user (e.g. CLI commands) is not
restricted.

## Known limitations

- User files (e.g. avatars) are not moved to the trash; deleting them is
  permanent, as in plain Kirby.
- Restored pages keep their original folder name including the sorting
  number; if the sibling sorting changed in the meantime, you may want to
  re-sort manually.
- If a page or file with the same name has been created in the meantime,
  restoring fails with a clear error message instead of overwriting.
- The trash works on the filesystem level. In multi-server setups the
  trash storage must be shared between the servers.

## Development

```
composer install --no-plugins
composer test
```

The Panel components live in `src/components/` as Vue 3 single-file
components and are precompiled with [kirbyup](https://github.com/johannschopplich/kirbyup) 4
(Node.js 24 or newer). After changing them, rebuild the committed
`index.js` / `index.css`:

```
npm install
npm run build
```

The `kirby-5` branch keeps the Vue 2 components and kirbyup 3 for the
Kirby 5 line.

The test suite covers the core logic (trashing, restoring, cleanup,
retention rules, permission-independent filesystem behaviour).

Note for manual testing: the badge's expiry stats are cached, keyed
on the trash root's mtime and item count. Editing a `meta.json` by
hand bypasses that invalidation — touch the trash root (or go through
the plugin's API) to see the badge update.

Releasing a new version: bump `version` in `composer.json` and date
the CHANGELOG in one PR — merging it lets the release workflow create
the matching tag and GitHub release automatically, with the notes taken
from the CHANGELOG. `main` releases 1.x (marked as the latest release),
`kirby-5` releases 0.x (regular releases, never marked latest). Semver
pre-releases such as `1.1.0-rc.1` are published as pre-releases and
never marked latest either; a version bumped on the wrong branch stops
the release.

## License

[MIT](LICENSE)
