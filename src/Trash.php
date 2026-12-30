<?php

namespace SigtryggSpace\KirbyTrash;

use Closure;
use Exception;
use Kirby\Cms\App;
use Kirby\Cms\File;
use Kirby\Cms\Page;
use Kirby\Cms\Site;
use Kirby\Data\Data;
use Kirby\Exception\DuplicateException;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Exception\NotFoundException;
use Kirby\Exception\PermissionException;
use Kirby\Filesystem\Dir;
use Kirby\Filesystem\F;
use Kirby\Filesystem\Mime;
use Kirby\Http\Response;
use Kirby\Toolkit\I18n;
use Kirby\Toolkit\Str;
use Kirby\Uuid\Uuid;
use Throwable;

/**
 * Core logic of the trash bin: copying deleted models into the
 * trash storage, listing, restoring, deleting and cleaning up items.
 */
class Trash
{
	public const DEFAULT_RETENTION_DAYS = 30;

	/**
	 * Edge length of the square preview thumbnails; generous enough
	 * for retina table rows, small enough to stay a few KB as JPEG
	 */
	public const PREVIEW_SIZE = 400;

	/**
	 * Image types the preview endpoint accepts, by sniffed MIME type
	 * (never by extension). SVG is deliberately absent: it can carry
	 * script content and would be streamed to the browser as-is.
	 */
	public const PREVIEW_MIMES = [
		'image/jpeg',
		'image/png',
		'image/gif',
		'image/webp',
		'image/avif',
	];

	protected static self|null $instance = null;

	/**
	 * Roots of pages that are currently being deleted and have
	 * already been copied to the trash. Nested deletions (children,
	 * files) triggered by Kirby inside such a root must not create
	 * their own trash items.
	 */
	protected array $active = [];

	/**
	 * Request-scoped cache of all item metadata,
	 * invalidated by every mutating operation
	 */
	protected array|null $index = null;

	/**
	 * Request-scoped memo of the expiry stats (see expiryStats());
	 * reset alongside $index by flushIndex()
	 */
	protected array|null $stats = null;

	public function __construct(protected App $kirby)
	{
	}

	/**
	 * The trash of the current App instance. Always a plain Trash:
	 * the instance is shared across subclasses, so `static` would
	 * promise a subclass it cannot guarantee (tests construct their
	 * subclasses directly)
	 */
	public static function instance(): self
	{
		$kirby = App::instance();

		if (self::$instance === null || self::$instance->kirby !== $kirby) {
			self::$instance = new self($kirby);
		}

		return self::$instance;
	}

	/**
	 * Besides a boolean the option accepts a closure for
	 * logic-driven switching, e.g. by environment:
	 * `'enabled' => fn ($kirby) => $kirby->system()->isLocal() === false`
	 */
	public function enabled(): bool
	{
		$enabled = $this->kirby->option('sigtrygg-space.kirby-trash.enabled', true);

		if ($enabled instanceof Closure) {
			$enabled = $enabled($this->kirby);
		}

		return $enabled !== false;
	}

	public function root(): string
	{
		$root = $this->kirby->option('sigtrygg-space.kirby-trash.root');

		if ($root instanceof Closure) {
			$root = $root($this->kirby);
		}

		return $root ?? $this->kirby->root('site') . '/storage/trash';
	}

	/**
	 * Human-readable problem with the configured trash root, or
	 * null when the root is usable. Custom folder setups have to
	 * point the `root` option at their storage location; this
	 * powers the warning box in the Panel area instead of a
	 * silently empty (or broken) one.
	 */
	public function rootIssue(): string|null
	{
		$root = $this->root();

		if (is_dir($root) === true) {
			if (is_readable($root) === false) {
				return I18n::template('sigtrygg-space.kirby-trash.issue.notReadable', null, [
					'path' => $root,
				]);
			}

			return null;
		}

		// a missing root is normal before the first deletion — it
		// only becomes a problem when it cannot be created: the root
		// itself must not exist as a file, and the closest existing
		// ancestor (a file anywhere on the path blocks creation too)
		// must be a writable directory. is_link() catches dangling
		// symlinks, which file_exists() reports as missing although
		// the node exists and blocks creation.
		$parent = dirname($root);

		while (
			$parent !== dirname($parent) &&
			file_exists($parent) === false &&
			is_link($parent) === false
		) {
			$parent = dirname($parent);
		}

		if (
			file_exists($root) === true ||
			is_link($root) === true ||
			is_dir($parent) === false ||
			is_writable($parent) === false
		) {
			return I18n::template('sigtrygg-space.kirby-trash.issue.notCreatable', null, [
				'path' => $root,
			]);
		}

		return null;
	}

	/**
	 * Number of days items are kept before they are removed
	 * automatically; `null` means items are kept forever.
	 *
	 * Any negative value (documented as `-1`) disables automatic
	 * cleanup; `0` is invalid and falls back to the default, so a
	 * misconfiguration can never wipe the trash instantly.
	 */
	public function retentionDays(): int|null
	{
		$days = $this->kirby->option(
			'sigtrygg-space.kirby-trash.retentionDays',
			static::DEFAULT_RETENTION_DAYS
		);

		if (is_numeric($days) === false) {
			return static::DEFAULT_RETENTION_DAYS;
		}

		// check before the int cast, so fractional values
		// like -0.5 don't truncate to 0 and re-enable cleanup
		if ($days < 0) {
			return null;
		}

		$days = (int)$days;

		if ($days === 0) {
			return static::DEFAULT_RETENTION_DAYS;
		}

		return $days;
	}

	/**
	 * Marks a page root as being trashed, so nested delete hooks
	 * for its files and children are skipped. Called by trashPage()
	 * itself, so programmatic callers get the protection too.
	 * Guarded roots are released by the `page.delete:after` hook;
	 * if Kirby's deletion itself fails, the root stays guarded for
	 * the rest of the request (and an orphaned trash item remains).
	 */
	protected function guard(string $root): void
	{
		$this->active[] = $this->normalizeRoot($root);
	}

	/**
	 * Whether the given filesystem root lies within a page
	 * that is already being trashed in this request
	 */
	public function covers(string $root): bool
	{
		$root = $this->normalizeRoot($root);

		foreach ($this->active as $active) {
			if ($root === $active || str_starts_with($root, $active . '/') === true) {
				return true;
			}
		}

		return false;
	}

	public function release(string $root): void
	{
		$root = $this->normalizeRoot($root);

		$this->active = array_values(
			array_filter($this->active, fn (string $active) => $active !== $root)
		);
	}

	/**
	 * Kirby composes roots with `/` but path segments coming from
	 * PHP (realpath, dirname, …) use `\` on Windows, so the same
	 * page can be reported with mixed separators within one request.
	 * All guard comparisons therefore work on normalized paths.
	 */
	protected function normalizeRoot(string $root): string
	{
		return str_replace('\\', '/', $root);
	}

	/**
	 * Copies the whole page directory (incl. all languages, files,
	 * children and `_changes`) into the trash. Must be called from
	 * `page.delete:before` while the page still exists on disk.
	 * Exceptions are passed on intentionally: a failing copy
	 * blocks the actual deletion.
	 */
	public function trashPage(Page $page): string
	{
		$id         = $this->createId($page->slug());
		$itemRoot   = $this->root() . '/' . $id;
		$parent     = $page->parent();
		$parentRoot = $parent?->root() ?? $this->kirby->root('content');

		try {
			Dir::copy($page->root(), $itemRoot . '/data');

			// recorded once here, so the trash list doesn't have to
			// re-scan the folder per request; null when the page has
			// no image (distinguished from legacy items, which lack
			// the key entirely and scan lazily)
			[$cover, $coverMime] = $this->findCover($itemRoot . '/data');

			$this->writeMeta($itemRoot, [
				'type'         => 'page',
				'id'           => $page->id(),
				'title'        => $page->title()->value(),
				'parent'       => $parent?->id(),
				'parentUuid'   => $this->uuidOf($parent, generate: true),
				'uuid'         => $this->uuidOf($page),
				'relativePath' => ltrim(substr($page->root(), strlen($parentRoot)), '/'),
				'cover'        => $cover,
				'coverMime'    => $coverMime,
			]);
		} catch (Throwable $e) {
			Dir::remove($itemRoot);
			throw $e;
		}

		$this->guard($page->root());

		return $id;
	}

	/**
	 * Copies a single file plus all of its content ("companion")
	 * files into the trash. Must be called from `file.delete:before`.
	 * Files of users (e.g. avatars) are not supported and skipped.
	 */
	public function trashFile(File $file): string|null
	{
		$parent = $file->parent();

		if ($parent instanceof Page === false && $parent instanceof Site === false) {
			return null;
		}

		$id        = $this->createId($file->filename());
		$itemRoot  = $this->root() . '/' . $id;
		$dataRoot  = $itemRoot . '/data';
		$sourceDir = dirname($file->root());

		try {
			Dir::make($dataRoot);
			F::copy($file->root(), $dataRoot . '/' . $file->filename());

			foreach ($this->companionFiles($sourceDir, $file->filename()) as $relative) {
				F::copy($sourceDir . '/' . $relative, $dataRoot . '/' . $relative);
			}

			$this->writeMeta($itemRoot, [
				'type'         => 'file',
				'id'           => $file->id(),
				'title'        => $file->filename(),
				'parent'       => $parent instanceof Page ? $parent->id() : null,
				'parentUuid'   => $parent instanceof Page ? $this->uuidOf($parent, generate: true) : null,
				'uuid'         => $this->uuidOf($file),
				'relativePath' => $file->filename(),
				// content-sniffed once here, so listing the trash
				// doesn't have to re-sniff every payload per request
				'mime'         => Mime::type($file->root()),
			]);
		} catch (Throwable $e) {
			Dir::remove($itemRoot);
			throw $e;
		}

		return $id;
	}

	/**
	 * All content files that belong to the given file, relative to
	 * its directory: `image.jpg.txt` in single-language setups,
	 * `image.jpg.en.txt` etc. in multi-language setups, plus their
	 * counterparts in the `_changes` folder (Kirby 5 versioning).
	 *
	 * Matches exact names only — a prefix match would also capture
	 * content files of sibling files like `image.jpg.gz`.
	 */
	protected function companionFiles(string $dir, string $filename): array
	{
		$extension = $this->kirby->contentExtension();
		$names     = [$filename . '.' . $extension];

		if ($this->kirby->multilang() === true) {
			foreach ($this->kirby->languages()->codes() as $code) {
				$names[] = $filename . '.' . $code . '.' . $extension;
			}
		}

		$relatives = [];

		foreach ([null, '_changes'] as $subfolder) {
			$scan = $subfolder === null ? $dir : $dir . '/' . $subfolder;

			if (is_dir($scan) === false) {
				continue;
			}

			foreach (Dir::files($scan) as $candidate) {
				if (in_array($candidate, $names, true) === true) {
					$relatives[] = ($subfolder === null ? '' : $subfolder . '/') . $candidate;
				}
			}
		}

		return $relatives;
	}

	/**
	 * Discards the request-scoped item cache and the cached expiry
	 * stats; must be called by anything that modifies the trash
	 * storage directly on disk
	 */
	public function flushIndex(): void
	{
		$this->index = null;
		$this->stats = null;
		$this->kirby->cache('sigtrygg-space.kirby-trash')->remove('expiryStats');
	}

	/**
	 * All trash items, newest first
	 */
	public function items(): array
	{
		if ($this->index !== null) {
			return $this->index;
		}

		$root = $this->root();

		if (is_dir($root) === false) {
			return $this->index = [];
		}

		// an unreadable root lists as empty; the Panel area
		// explains the problem via rootIssue()
		try {
			$entries = Dir::read($root);
		} catch (Throwable) {
			return $this->index = [];
		}

		$items = [];

		foreach ($entries as $dir) {
			try {
				$meta = Data::read($root . '/' . $dir . '/meta.json', 'json');
			} catch (Throwable) {
				continue;
			}

			$meta = $this->normalizeMeta($meta);
			$meta['trashId'] = $dir;
			$items[] = $meta;
		}

		// latest expiry first: identical to "newest deletion first"
		// as long as nothing is postponed, but a postponed item moves
		// up — it now lives longest. Without an expiry (retention
		// disabled, corrupt meta) the deletion date takes over.
		$days = $this->retentionDays();

		usort(
			$items,
			fn (array $a, array $b) =>
				$this->sortRank($b, $days) <=> $this->sortRank($a, $days)
		);

		return $this->index = $items;
	}

	public function item(string $id): array
	{
		$id   = $this->validateId($id);
		$file = $this->root() . '/' . $id . '/meta.json';

		if (is_file($file) === false) {
			throw $this->notFound();
		}

		$meta = $this->normalizeMeta(Data::read($file, 'json'));
		$meta['trashId'] = $id;

		return $meta;
	}

	/**
	 * Moves a trash item back to its original location.
	 * UUIDs survive because the content files are restored verbatim.
	 */
	public function restore(string $id): void
	{
		$meta       = $this->item($id);
		$itemRoot   = $this->root() . '/' . $meta['trashId'];
		$dataRoot   = $itemRoot . '/data';
		$parentRoot = $this->resolveParentRoot($meta);
		$target     = $parentRoot . '/' . $meta['relativePath'];

		if (file_exists($target) === true) {
			throw new DuplicateException(
				key: 'sigtrygg-space.kirby-trash.exists',
				fallback: 'The restore target already exists'
			);
		}

		if (($meta['type'] ?? null) === 'page') {
			Dir::copy($dataRoot, $target);
		} else {
			// merge the file and its companions into the
			// live parent directory instead of replacing it
			foreach (Dir::index($dataRoot, true) as $relative) {
				$source = $dataRoot . '/' . $relative;

				if (is_file($source) === false) {
					continue;
				}

				F::copy($source, $parentRoot . '/' . $relative, true);
			}
		}

		Dir::remove($itemRoot);
		$this->removePreview($meta['trashId']);
		$this->flushIndex();
		$this->flushCaches();
	}

	/**
	 * Removes a single trash item permanently
	 */
	public function delete(string $id): void
	{
		$id   = $this->validateId($id);
		$root = $this->root() . '/' . $id;

		if (is_dir($root) === false) {
			throw $this->notFound();
		}

		Dir::remove($root);
		$this->removePreview($id);
		$this->flushIndex();
	}

	/**
	 * Removes all trash items permanently, including broken entries
	 * without meta.json — but spares indefinitely kept items: those
	 * were put under explicit protection and can only be removed
	 * individually via their own delete action
	 */
	public function emptyTrash(): void
	{
		$root = $this->root();

		if (is_dir($root) === false) {
			return;
		}

		// flipped for O(1) lookups per directory entry
		$kept = array_flip($this->keptIds());

		foreach (Dir::read($root) as $entry) {
			if (isset($kept[$entry]) === true) {
				continue;
			}

			$path = $root . '/' . $entry;
			is_dir($path) === true ? Dir::remove($path) : F::remove($path);
		}

		// previews are cache: dropping the folder also hits thumbs
		// of kept items, which simply regenerate on the next request
		Dir::remove($this->previewRoot());
		$this->flushIndex();
	}

	/**
	 * Trash ids of indefinitely kept items — the entries that
	 * "empty trash" spares. Unlistable entries (no readable
	 * meta.json) can never be kept and stay removable.
	 */
	protected function keptIds(): array
	{
		return array_column(
			array_filter(
				$this->items(),
				fn (array $meta) => ($meta['keepUntil'] ?? null) === true
			),
			'trashId'
		);
	}

	/**
	 * Number of entries "empty trash" would remove — the size-free
	 * companion of emptyStats(), cheap enough to gate the header
	 * button on every view request (a directory count minus the
	 * kept items; no recursive byte measuring)
	 */
	public function removableCount(): int
	{
		return max(0, $this->count() - count($this->keptIds()));
	}

	/**
	 * What "empty trash" would remove: the number of entries and
	 * their bytes — excluding indefinitely kept items — plus how
	 * many kept items are spared. Powers the confirmation dialog;
	 * measured one entry at a time for the same reasons as
	 * totalSize(). The view's button gating uses the cheaper
	 * removableCount() instead.
	 */
	public function emptyStats(): array
	{
		$root  = $this->root();
		$kept  = array_flip($this->keptIds());
		$stats = ['count' => 0, 'size' => 0, 'kept' => count($kept)];

		if (is_dir($root) === false) {
			return $stats;
		}

		try {
			$entries = Dir::read($root);
		} catch (Throwable) {
			return $stats;
		}

		foreach ($entries as $entry) {
			if (isset($kept[$entry]) === true) {
				continue;
			}

			$stats['count']++;
			$path = $root . '/' . $entry;

			try {
				$stats['size'] += (is_dir($path) === true ? Dir::size($path) : F::size($path)) ?: 0;
			} catch (Throwable) {
				continue;
			}
		}

		return $stats;
	}

	/**
	 * Removes all items whose retention has passed;
	 * returns the number of removed items
	 */
	public function cleanup(): int
	{
		$days = $this->retentionDays();

		if ($days === null) {
			return 0;
		}

		$now     = time();
		$removed = 0;

		foreach ($this->items() as $item) {
			$expiry = $this->expiresAt($item, $days);

			if ($expiry !== null && $expiry <= $now) {
				$this->delete($item['trashId']);
				$removed++;
			}
		}

		return $removed;
	}

	/**
	 * Postpones the automatic cleanup of an item. `$until` accepts
	 * a date string ("keep until …"), `true` ("keep indefinitely" —
	 * spared by the automatic cleanup and by "empty trash"; only
	 * its own delete action removes it) or null for one retention
	 * cycle from now. Deliberately implemented via a `keepUntil` meta
	 * field instead of re-stamping `deletedAt`, so the "Deleted"
	 * column keeps telling the truth.
	 *
	 * An earlier deadline lets the automatic cleanup delete the item
	 * sooner, so a logged-in user needs the permission to delete to
	 * set one. The check lives here and not in the dialog, to
	 * cover every caller and to compare with the very metadata that
	 * gets overwritten. Without a user (CLI, own PHP code) the call
	 * is trusted, like delete() and restore().
	 */
	public function postpone(string $id, string|bool|null $until = null): void
	{
		$days = $this->retentionDays();
		$id   = $this->validateId($id);
		$file = $this->root() . '/' . $id . '/meta.json';

		if (is_file($file) === false) {
			throw $this->notFound();
		}

		$meta = Data::read($file, 'json');

		// enforce the same invariant the UI's `postponable` flag
		// gates on: a keepUntil for a corrupt (non-expiring) or
		// retention-disabled item would create an expiry out of nowhere
		if ($this->postponable($meta, $days) === false) {
			throw $this->notFound();
		}

		$current = $this->expiresAt($meta, $days);
		$cycle   = time() + $days * 86400;

		// "one more cycle" never takes time away from an item that
		// is already kept longer (null = indefinitely)
		if (
			$until !== true &&
			is_string($until) === false &&
			($current === null || $current >= $cycle)
		) {
			return;
		}

		$meta['keepUntil'] = match (true) {
			$until === true    => true,
			is_string($until)  => date('c', $this->futureTime($until)),
			default            => date('c', $cycle),
		};

		if (
			$this->shortens($current, $this->expiresAt($meta, $days)) === true &&
			$this->kirby->user() !== null &&
			$this->can('delete') === false
		) {
			throw new PermissionException(
				key: 'sigtrygg-space.kirby-trash.shorten',
				fallback: 'You are not allowed to shorten the retention: this requires the permission to delete permanently'
			);
		}

		Data::write($file, $meta, 'json');

		$this->flushIndex();
	}

	/**
	 * Whether a new deadline ends the retention earlier than the
	 * current one; null stands for "indefinitely". Both have to be
	 * effective deadlines (see expiresAt()): a stored date that
	 * cannot be read back falls back to the regular retention. The
	 * same calendar day is no shortening, as a date chosen in the
	 * dialog counts until the end of that day.
	 */
	protected function shortens(int|null $current, int|null $new): bool
	{
		if ($new === null) {
			return false;
		}

		return $current === null || date('Y-m-d', $new) < date('Y-m-d', $current);
	}

	/**
	 * Earliest date the current user may choose in the postpone
	 * dialog: tomorrow, or the current deadline for users who are
	 * not allowed to delete. Only mirrors what postpone() enforces.
	 */
	public function earliestDate(array $meta): string
	{
		$earliest = strtotime('tomorrow');
		$days     = $this->retentionDays();

		if ($days !== null && $this->can('delete') === false) {
			$earliest = max($earliest, $this->expiresAt($meta, $days) ?? 0);
		}

		return date('Y-m-d', $earliest);
	}

	/**
	 * Parses a user-provided "keep until" date and enforces the
	 * dialog's contract server-side: tomorrow at the earliest.
	 * A past keepUntil would expire the item instantly — the
	 * opposite of what postponing promises — and "today" would
	 * fall short of what the date field's `min` allows.
	 */
	protected function futureTime(string $date): int
	{
		// a plain date means "keep for the whole of that day" —
		// midnight would expire the item at the day's very start
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
			$date .= ' 23:59:59';
		}

		$time = strtotime($date);

		if ($time === false || $time < strtotime('tomorrow')) {
			throw new InvalidArgumentException(
				key: 'sigtrygg-space.kirby-trash.pastDate',
				fallback: 'The earliest possible date is tomorrow'
			);
		}

		return $time;
	}

	/**
	 * Whether an item can be postponed: retention has to be active
	 * (otherwise nothing expires) and the item needs a valid
	 * deletion date to postpone from. The single source of the rule
	 * for both the exposed `postponable` flag and postpone()'s guard.
	 */
	protected function postponable(array $meta, int|null $days): bool
	{
		return $days !== null && $this->metaTime($meta, 'deletedAt') !== null;
	}

	/**
	 * Position of an item in the trash list: the expiry timestamp
	 * when there is one, the deletion timestamp otherwise (retention
	 * disabled, or corrupt metadata — which thereby sinks to the
	 * bottom, as before)
	 */
	protected function sortRank(array $meta, int|null $days): int
	{
		// indefinitely kept items live longest of all
		if (($meta['keepUntil'] ?? null) === true) {
			return PHP_INT_MAX;
		}

		$rank = $days === null ? null : $this->expiresAt($meta, $days);

		return $rank ?? $this->metaTime($meta, 'deletedAt') ?? 0;
	}

	/**
	 * Effective expiry timestamp of an item: an explicit
	 * `keepUntil` (set by postpone()) wins over the regular
	 * `deletedAt` + retention; `keepUntil: true` means the item
	 * never expires — the automatic cleanup and "empty trash"
	 * spare it, only its own delete action removes it
	 */
	protected function expiresAt(array $meta, int $days): int|null
	{
		if (($meta['keepUntil'] ?? null) === true) {
			return null;
		}

		if (($keepUntil = $this->metaTime($meta, 'keepUntil')) !== null) {
			return $keepUntil;
		}

		$deletedAt = $this->metaTime($meta, 'deletedAt');

		return $deletedAt === null ? null : $deletedAt + $days * 86400;
	}

	/**
	 * Parses a timestamp meta field into a Unix time, or null when
	 * it is missing, invalid or not a string (corrupt meta.json must
	 * not throw). The Unix epoch (`strtotime()` returning 0) counts
	 * as a valid time.
	 */
	protected function metaTime(array $meta, string $key): int|null
	{
		$value = $meta[$key] ?? null;

		if (is_string($value) === false) {
			return null;
		}

		$time = strtotime($value);

		return $time === false ? null : $time;
	}

	/**
	 * Label for the postpone action including the cycle length
	 * (count translation, so `retentionDays => 1` reads correctly),
	 * or null when retention is disabled (nothing to postpone)
	 */
	public function postponeLabel(): string|null
	{
		if ($this->retentionDays() === null) {
			return null;
		}

		// generic since the dialog offers a free date and
		// indefinite keeping — no fixed "+N days" anymore
		return I18n::translate('sigtrygg-space.kirby-trash.postpone', 'Keep longer');
	}

	/**
	 * Number of bytes the trash occupies on disk. Measured on the
	 * root rather than summed from the stored `size` fields, so
	 * entries without a readable meta.json count too. (The
	 * empty-trash dialog uses emptyStats() instead, which
	 * additionally excludes indefinitely kept items.)
	 * An unreadable root reports 0, like items() and count(), and the
	 * Panel area explains the problem via rootIssue(). Measured one
	 * entry at a time because Dir::size() recurses and throws on any
	 * unreadable folder in the tree: summing the root in one call
	 * would let a single bad subfolder discard every healthy entry's
	 * bytes, where items() drops only the entry it cannot read.
	 */
	public function totalSize(): int
	{
		$root = $this->root();

		if (is_dir($root) === false) {
			return 0;
		}

		try {
			$entries = Dir::read($root);
		} catch (Throwable) {
			return 0;
		}

		$size = 0;

		foreach ($entries as $entry) {
			$path = $root . '/' . $entry;

			try {
				$size += (is_dir($path) === true ? Dir::size($path) : F::size($path)) ?: 0;
			} catch (Throwable) {
				continue;
			}
		}

		return $size;
	}

	/**
	 * Number of items in the trash. Cheap enough for every Panel
	 * request (one directory listing, no meta parsing) — which is
	 * why broken entries without meta.json count too and expired
	 * items count until the next cleanup runs.
	 * An unreadable root counts as empty; the Panel area explains
	 * the problem via rootIssue().
	 */
	public function count(): int
	{
		$root = $this->root();

		if (is_dir($root) === false) {
			return 0;
		}

		try {
			$entries = Dir::read($root);
		} catch (Throwable) {
			return 0;
		}

		$count = 0;

		foreach ($entries as $entry) {
			if (is_dir($root . '/' . $entry) === true) {
				$count++;
			}
		}

		return $count;
	}

	/**
	 * Note about entries that occupy the trash but never reach the
	 * table: their meta.json is missing or unreadable, so items()
	 * skips them while count() — and with it the menu badge — still
	 * counts them. Without the note the view would claim an empty
	 * trash next to an active empty-trash button. Null when
	 * everything on disk is listed, which is the normal case.
	 */
	public function unlistedLabel(): string|null
	{
		$unlisted = $this->count() - count($this->items());

		if ($unlisted < 1) {
			return null;
		}

		return I18n::translateCount('sigtrygg-space.kirby-trash.unlisted', $unlisted);
	}

	/**
	 * Badge for the Panel menu button showing the number of live
	 * (not yet expired) items, or null when the badge is disabled
	 * or the trash is empty. The option accepts `true`, `false` or
	 * an array with a `theme` key — any Panel theme, e.g. `notice`
	 * for an orange badge. The default is `passive` (grey), so the
	 * warn theme (default `orange`, the same color as `notice`)
	 * stands out: when an item expires within the warn threshold,
	 * the badge switches to it.
	 *
	 * When ONLY expired items remain, the badge does not disappear
	 * (that would hide occupied disk space entirely) — it turns into
	 * a red call to action showing their number. Opening the area
	 * runs the cleanup and reports what was removed.
	 */
	public function badge(): array|null
	{
		$option = $this->kirby->option('sigtrygg-space.kirby-trash.badge', true);

		if ($option === false) {
			return null;
		}

		// the badge is computed on every Panel request; a broken
		// trash setup (unreadable root, failing cache, …) must
		// never take the whole Panel down, so it degrades to
		// "no badge" and the area view reports the problem
		try {
			$total = $this->count();

			if ($total === 0) {
				return null;
			}

			$live = $total - $this->expiredCount();

			if ($live <= 0) {
				return [
					'theme' => 'negative',
					'text'  => $total,
				];
			}

			return [
				'theme' => $this->expiresSoon() === true
					? $this->warnTheme()
					: ((is_array($option) === true ? $option['theme'] ?? null : null) ?? 'passive'),
				'text'  => $live,
			];
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * Items expiring within this many days are highlighted in the
	 * table and escalate the menu badge; 0 disables the warn state
	 */
	public function warnDays(): int
	{
		$days = $this->kirby->option('sigtrygg-space.kirby-trash.warnDays', 5);

		return is_numeric($days) === true ? max(0, (int)$days) : 0;
	}

	public function warnTheme(): string
	{
		return $this->kirby->option('sigtrygg-space.kirby-trash.warnTheme', 'orange');
	}

	/**
	 * Whether any item expires within the warn threshold.
	 * Already expired items don't warn — they are removed by the
	 * next cleanup anyway and are not counted by the badge either.
	 */
	public function expiresSoon(): bool
	{
		$warnDays = $this->warnDays();

		if ($warnDays === 0) {
			return false;
		}

		$expiry = $this->nextExpiry();

		return $expiry !== null && $expiry <= time() + $warnDays * 86400;
	}

	/**
	 * Timestamp at which the next item expires, or null when nothing
	 * does (empty trash or retention disabled); expiries in the past
	 * are ignored
	 */
	public function nextExpiry(): int|null
	{
		return $this->expiryStats()['next'];
	}

	/**
	 * Number of items whose retention has already passed;
	 * they are removed by the next cleanup
	 */
	public function expiredCount(): int
	{
		return $this->expiryStats()['expired'];
	}

	/**
	 * Smallest future expiry and the number of already expired
	 * items in one pass. The Panel menu needs this on every request,
	 * so the result is cached persistently, keyed on the trash root's
	 * mtime and item count — every meta.json is only parsed when the
	 * trash actually changed. A cached entry additionally expires the
	 * moment its own `next` timestamp passes, so the stats stay
	 * correct when only time moves on.
	 */
	protected function expiryStats(): array
	{
		// memoized per request: badge() reads expired + next via
		// expiredCount()/expiresSoon() within one request, and the
		// menu is built alongside the area view; flushIndex() resets it
		if ($this->stats !== null) {
			return $this->stats;
		}

		$days = $this->retentionDays();
		$root = $this->root();

		if ($days === null || is_dir($root) === false) {
			return $this->stats = ['next' => null, 'expired' => 0];
		}

		$now    = time();
		$cache  = $this->kirby->cache('sigtrygg-space.kirby-trash');
		$key    = $root . ':' . (filemtime($root) ?: 0) . ':' . $this->count();
		$cached = $cache->get('expiryStats');

		if (
			is_array($cached) === true &&
			($cached['key'] ?? null) === $key &&
			(($cached['next'] ?? null) === null || $cached['next'] > $now)
		) {
			return $this->stats = ['next' => $cached['next'], 'expired' => $cached['expired'] ?? 0];
		}

		$next    = null;
		$expired = 0;

		foreach ($this->items() as $item) {
			$expiry = $this->expiresAt($item, $days);

			if ($expiry === null) {
				continue;
			}

			if ($expiry <= $now) {
				$expired++;
				continue;
			}

			$next = min($next ?? $expiry, $expiry);
		}

		$cache->set('expiryStats', ['key' => $key, 'next' => $next, 'expired' => $expired]);

		return $this->stats = ['next' => $next, 'expired' => $expired];
	}

	/**
	 * Permission check for the current user. Admins are always
	 * allowed: a site with a custom admin.yml blueprint that does
	 * not state `permissions: true` would otherwise resolve the
	 * registered plugin defaults (`false`) and lock admins out.
	 * Other roles need an explicit `sigtrygg-space.kirby-trash`
	 * grant in their role blueprint.
	 */
	public function can(string $action): bool
	{
		$user = $this->kirby->user();

		if ($user === null) {
			return false;
		}

		if ($user->isAdmin() === true) {
			return true;
		}

		return $user->role()->permissions()->for('sigtrygg-space.kirby-trash', $action) === true;
	}

	/**
	 * Gate for the Panel area and the API routes: a disabled
	 * plugin refuses them entirely, everything else depends on
	 * the current user's permissions
	 */
	public function ensure(string $action): void
	{
		if ($this->enabled() === false) {
			throw new PermissionException(
				key: 'sigtrygg-space.kirby-trash.disabled',
				fallback: 'The trash is disabled'
			);
		}

		if ($this->can($action) === false) {
			throw new PermissionException(
				key: 'sigtrygg-space.kirby-trash.permission',
				fallback: 'You are not allowed to do this'
			);
		}
	}

	/**
	 * Column definitions for the Panel table, keyed by the row
	 * fields of panelRow(); the details dialog derives its field
	 * labels from the same map
	 */
	public function panelColumns(): array
	{
		return [
			// resolved by the Panel's own k-image-field-preview cell,
			// which renders k-item-image: an image frame when the row
			// value carries a `src`, an icon frame otherwise
			'image' => [
				'label'  => ' ',
				'mobile' => true,
				'type'   => 'image',
				'width'  => 'var(--table-row-height)',
			],
			'title' => [
				'label'  => I18n::translate('sigtrygg-space.kirby-trash.column.title'),
				'mobile' => true,
			],
			'path' => [
				'label' => I18n::translate('sigtrygg-space.kirby-trash.column.path'),
			],
			'size' => [
				'label' => I18n::translate('sigtrygg-space.kirby-trash.column.size'),
				'width' => '7rem',
			],
			'deletedAt' => [
				'label' => I18n::translate('sigtrygg-space.kirby-trash.column.deleted'),
				'width' => '10rem',
			],
			'remaining' => [
				'label'  => I18n::translate('sigtrygg-space.kirby-trash.column.remaining'),
				'width'  => '10rem',
				'mobile' => true,
				// rendered by the plugin's k-table-remaining-cell,
				// which applies the warn theme to expiring rows
				'type'      => 'remaining',
				'warnTheme' => $this->warnTheme(),
			],
		];
	}

	/**
	 * Items prepared for the Panel view: one table row per item,
	 * keyed by the column ids of the view's table layout
	 */
	public function panelItems(): array
	{
		$days     = $this->retentionDays();
		$warnDays = $this->warnDays();

		return array_map(
			fn (array $meta) => $this->panelRow($meta, $days, $warnDays),
			$this->items()
		);
	}

	/**
	 * A single item in the same shape as panelItems();
	 * used by the details dialog
	 */
	public function panelItem(string $id): array
	{
		return $this->panelRow($this->item($id), $this->retentionDays(), $this->warnDays());
	}

	protected function panelRow(array $meta, int|null $days, int $warnDays): array
	{
		$deletedAt = $this->metaTime($meta, 'deletedAt');
		$expiresAt = $days === null ? null : $this->expiresAt($meta, $days);
		$remaining = null;

		if ($expiresAt !== null) {
			$remaining = max(0, (int)ceil(($expiresAt - time()) / 86400));
		}

		return [
			'trashId'   => $meta['trashId'],
			// not a string, so the details dialog's field loop
			// skips it automatically
			'image'     => $this->panelImage($meta),
			'title'     => $meta['title'] ?? $meta['id'] ?? $meta['trashId'],
			'path'      => $meta['id'] ?? '',
			'size'      => F::niceSize((int)($meta['size'] ?? 0)),
			'deletedAt' => $deletedAt !== null ? date('Y-m-d H:i', $deletedAt) : '',
			// not a table column; shown in the details dialog
			'deletedBy' => $meta['deletedBy'] ?? '',
			'remaining' => $remaining === null
				? I18n::translate('sigtrygg-space.kirby-trash.remaining.forever', 'Kept forever')
				: I18n::translateCount('sigtrygg-space.kirby-trash.remaining', $remaining),
			// drives the warn styling of the remaining cell;
			// `remaining` 0 means already expired — those neither
			// warn nor count, the next cleanup removes them
			'expiresSoon' => $remaining !== null && $remaining > 0
				&& $warnDays > 0 && $remaining <= $warnDays,
			// whether the postpone action applies (retention active
			// and a deletion date to postpone from)
			'postponable' => $this->postponable($meta, $days),
		];
	}

	/**
	 * The Panel image object for a table row: a thumbnail for
	 * previewable image files, an icon frame for everything else —
	 * with the same type-based icons and colors as Kirby's own
	 * file panels
	 */
	/**
	 * URL of the preview request route for an item. Since Kirby
	 * 5.6.4 every Panel route except views requires the Panel's
	 * CSRF token, also for plain GETs. The previews are loaded via
	 * `<img src>`, which cannot send the `X-CSRF` header, so the
	 * token travels as the `csrf` query parameter — the second
	 * channel `Request::csrf()` reads. Older Kirby versions ignore
	 * the parameter.
	 */
	protected function previewUrl(string $id): string
	{
		return $this->kirby->url('panel') . '/trash/preview/' . $id
			. '?csrf=' . rawurlencode($this->kirby->auth()->csrfFromSession());
	}

	protected function panelImage(array $meta): array
	{
		if ($this->previewSource($meta) !== null) {
			return [
				'src'   => $this->previewUrl($meta['trashId']),
				'back'  => 'pattern',
				'cover' => true,
			];
		}

		if (($meta['type'] ?? null) !== 'file') {
			return [
				'icon'  => 'page',
				'back'  => 'pattern',
				'color' => 'gray-500',
			];
		}

		// pass the extension, not the filename: F::type() treats any
		// 2-4 character input as a literal extension, so a short
		// filename like `a.js` would be looked up verbatim and miss
		$filename  = $meta['relativePath'] ?? null;
		$extension = is_string($filename) === true ? F::extension($filename) : '';
		$type      = ($extension === '' ? null : F::type($extension)) ?? 'file';

		return [
			'icon'  => $type,
			'back'  => 'pattern',
			'color' => match ($type) {
				'archive'  => 'gray-500',
				'audio'    => 'aqua-500',
				'code'     => 'pink-500',
				'document' => 'red-500',
				'image'    => 'orange-500',
				'video'    => 'yellow-500',
				default    => 'gray-500',
			},
		];
	}

	/**
	 * The image file behind an item's preview, or null when there
	 * is none: previews are limited to file items whose payload is
	 * a supported image type — decided by content, never by file
	 * extension. Listing trusts the MIME type sniffed at trash time
	 * (re-sniffing every payload on every Panel request adds up);
	 * the endpoint passes `$sniff` to re-validate the actual bytes
	 * before anything is fed to the thumb driver.
	 */
	protected function previewSource(array $meta, bool $sniff = false): string|null
	{
		// only `false` disables previews — numbers and length
		// strings are row-height values (see rowHeight()) and
		// keep them enabled
		if ($this->kirby->option('sigtrygg-space.kirby-trash.previews', true) === false) {
			return null;
		}

		// file items preview their own payload, page items their
		// cover — the first image of the trashed folder
		[$filename, $mime] = match ($meta['type'] ?? null) {
			'file'  => [$meta['relativePath'] ?? null, $meta['mime'] ?? null],
			'page'  => $this->coverOf($meta),
			default => [null, null],
		};

		// a plain filename in both cases; guard against
		// crafted or corrupted metadata anyway
		if (
			is_string($filename) === false
			|| $filename === ''
			|| $filename !== basename($filename)
		) {
			return null;
		}

		$source = $this->root() . '/' . ($meta['trashId'] ?? '') . '/data/' . $filename;

		if (is_file($source) === false) {
			return null;
		}

		if ($sniff === true || is_string($mime) === false) {
			$mime = Mime::type($source);
		}

		if (in_array($mime, static::PREVIEW_MIMES, true) === false) {
			return null;
		}

		return $this->previewSupported($mime) === true ? $source : null;
	}

	/**
	 * The cover of a page item as a `[filename, mime]` pair —
	 * both null when the page has none. Recorded at trash time;
	 * items trashed before covers existed (no `cover` key at all)
	 * fall back to scanning their folder lazily.
	 */
	protected function coverOf(array $meta): array
	{
		if (array_key_exists('cover', $meta) === true) {
			return is_string($meta['cover']) === true
				? [$meta['cover'], $meta['coverMime'] ?? null]
				: [null, null];
		}

		return $this->findCover(
			$this->root() . '/' . ($meta['trashId'] ?? '') . '/data'
		);
	}

	/**
	 * The first image directly inside the given folder as a
	 * `[filename, mime]` pair, decided by content sniffing.
	 * Deliberately shallow: for page items this covers the page's
	 * own files — digging into children would make trashing large
	 * trees expensive for a nicety.
	 */
	protected function findCover(string $root): array
	{
		try {
			$files = Dir::files($root);
		} catch (Throwable) {
			return [null, null];
		}

		foreach ($files as $file) {
			$mime = Mime::type($root . '/' . $file);

			if (in_array($mime, static::PREVIEW_MIMES, true) === true) {
				return [$file, $mime];
			}
		}

		return [null, null];
	}

	/**
	 * Whether the configured thumb driver can read the given image
	 * type and write JPEG. Only GD is inspectable (host builds ship
	 * without webp/avif routinely); other drivers bring their own
	 * formats and are trusted — a failing generation 404s instead.
	 */
	protected function previewSupported(string $mime): bool
	{
		if ($this->kirby->option('thumbs.driver', 'gd') !== 'gd') {
			return true;
		}

		if (function_exists('gd_info') === false) {
			return false;
		}

		$info = gd_info();

		// previews are always written as JPEG
		if (($info['JPEG Support'] ?? false) !== true) {
			return false;
		}

		return match ($mime) {
			'image/jpeg' => true,
			'image/png'  => ($info['PNG Support'] ?? false) === true,
			'image/gif'  => ($info['GIF Read Support'] ?? false) === true,
			'image/webp' => ($info['WebP Support'] ?? false) === true,
			'image/avif' => ($info['AVIF Support'] ?? false) === true,
			default      => false,
		};
	}

	/**
	 * Binary response for the preview request route: a JPEG
	 * thumbnail fitted into the PREVIEW_SIZE box with its aspect
	 * ratio preserved, generated lazily and cached until the item
	 * leaves the trash. Not cropped — the list's square cells crop
	 * via CSS (cover), while the details dialog shows the native
	 * format. JPEG deliberately — every server-side GD build can
	 * write it, whatever the source format was.
	 */
	public function preview(string $id): Response
	{
		$id = $this->validateId($id);

		try {
			// sniff: re-validate the actual payload bytes before
			// they are fed to the thumb driver — the listing only
			// checked the mime recorded at trash time
			$source = $this->previewSource($this->item($id), sniff: true);
		} catch (Throwable) {
			$source = null;
		}

		if ($source === null) {
			throw $this->notFound();
		}

		// `-fit` distinguishes the aspect-preserving thumbs from the
		// square crops cached by plugin versions up to 0.5.0
		$thumb = $this->previewRoot() . '/' . $id . '-fit.jpg';

		// trash payloads are immutable, so an existing thumb stays valid
		if (is_file($thumb) === false) {
			try {
				$this->kirby->thumb($source, $thumb, [
					'width'  => static::PREVIEW_SIZE,
					'height' => static::PREVIEW_SIZE,
					'format' => 'jpg',
				]);
			} catch (Throwable) {
				// a failed generation may leave a partial file at the
				// final path, which every later request would happily
				// serve — remove it so the next request retries
				F::remove($thumb);
				throw $this->notFound();
			}
		}

		return Response::file($thumb, [
			// private: the endpoint sits behind the access permission
			'headers' => ['Cache-Control' => 'private, max-age=86400'],
		]);
	}

	/**
	 * Custom row height for the trash table, or null for Kirby's
	 * standard. Piggybacks on the `previews` option: booleans only
	 * switch previews, while a number (treated as px) or a CSS
	 * length string additionally scales the rows — and with them
	 * the preview thumbnails. Strictly validated: the value ends
	 * up in a style attribute, so anything but a plain positive
	 * px/rem/em length is discarded.
	 */
	public function rowHeight(): string|null
	{
		$option = $this->kirby->option('sigtrygg-space.kirby-trash.previews', true);

		if (is_int($option) === true || is_float($option) === true) {
			return $option > 0 ? $option . 'px' : null;
		}

		if (
			is_string($option) === true &&
			preg_match('/^(\d+(?:\.\d+)?)(px|rem|em)$/', $option, $match) === 1 &&
			(float)$match[1] > 0
		) {
			return $option;
		}

		return null;
	}

	/**
	 * Where the preview thumbnails live: beneath the cache root —
	 * private (unlike media/) and disposable, losing a thumb only
	 * costs a regeneration
	 */
	public function previewRoot(): string
	{
		return $this->kirby->root('cache') . '/sigtrygg-space/kirby-trash/previews';
	}

	protected function removePreview(string $id): void
	{
		F::remove($this->previewRoot() . '/' . $id . '-fit.jpg');
		// square crops cached by plugin versions up to 0.5.0
		F::remove($this->previewRoot() . '/' . $id . '.jpg');
	}

	/**
	 * The native aspect ratio of an item's preview image as a CSS
	 * `aspect-ratio` value ("W/H"), or null when there is no
	 * preview or the dimensions cannot be read. The details dialog
	 * sizes its preview frame with it, so the image keeps its
	 * format instead of being letterboxed into a fixed ratio.
	 */
	public function previewRatio(string $id): string|null
	{
		try {
			$source = $this->previewSource($this->item($id));

			if ($source === null) {
				return null;
			}

			// suppressed: getimagesize() reports unreadable or corrupt
			// files as warnings, not exceptions — @ plus the false
			// check below turns them into the null fallback
			$size = @getimagesize($source);
		} catch (Throwable) {
			return null;
		}

		if (is_array($size) === false || $size[0] < 1 || $size[1] < 1) {
			return null;
		}

		return $size[0] . '/' . $size[1];
	}

	protected function notFound(): NotFoundException
	{
		return new NotFoundException(
			key: 'sigtrygg-space.kirby-trash.notFound',
			fallback: 'The trash item could not be found'
		);
	}

	protected function createId(string $name): string
	{
		$slug = Str::slug($name);
		$slug = $slug === '' ? 'item' : Str::short($slug, 40, '');

		return $slug . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
	}

	protected function validateId(string $id): string
	{
		if ($id === '' || $id !== basename($id) || str_contains($id, '..') === true) {
			throw $this->notFound();
		}

		return $id;
	}

	/**
	 * Writes the item metadata, appending the fields
	 * shared by all item types
	 */
	protected function writeMeta(string $itemRoot, array $meta): void
	{
		Data::write($itemRoot . '/meta.json', [
			'version'   => 1,
			...$meta,
			'size'      => Dir::size($itemRoot . '/data') ?: 0,
			'deletedAt' => date('c'),
			'deletedBy' => $this->kirby->user()?->email(),
		], 'json');

		$this->flushIndex();
	}

	/**
	 * Upgrades item metadata written by older plugin versions to
	 * the current shape, in one place for all read paths.
	 * Pre-1 metas stored the file name in `filename` instead
	 * of `relativePath`.
	 */
	protected function normalizeMeta(array $meta): array
	{
		$meta['relativePath'] ??= $meta['filename'] ?? basename($meta['id'] ?? '');

		return $meta;
	}

	/**
	 * Resolves the current root directory the item has to be
	 * restored into. Parents are looked up freshly (UUID first,
	 * then id), so renamed parents are handled correctly.
	 */
	protected function resolveParentRoot(array $meta): string
	{
		if (($meta['parent'] ?? null) === null) {
			return $this->kirby->root('content');
		}

		$parent = null;
		$uuid   = $meta['parentUuid'] ?? null;

		// meta.json is user-editable: anything but a page UUID string
		// falls back to the id lookup below (Uuid::is() is false for
		// other schemes and when UUIDs are disabled, Uuid::for() then
		// returns null). Only Kirby's own exceptions are caught — a
		// Throwable catch would hide a changed core signature behind
		// the silent fallback, as it did on the Kirby 6 line in 1.0.1
		if (is_string($uuid) === true && Uuid::is($uuid, 'page') === true) {
			try {
				$model  = Uuid::for($uuid)?->model();
				$parent = $model instanceof Page ? $model : null;
			} catch (Exception) {
				$parent = null;
			}
		}

		$parent ??= $this->kirby->page($meta['parent']);

		if ($parent instanceof Page === false) {
			throw new NotFoundException(
				key: 'sigtrygg-space.kirby-trash.missingParent',
				data: ['parent' => $meta['parent']],
				fallback: 'The original parent page "{parent}" does not exist anymore'
			);
		}

		return $parent->root();
	}

	/**
	 * UUID of the given model as a `page://…`/`file://…` string,
	 * or `null` when UUIDs are disabled or none is stored.
	 *
	 * For the model that is being deleted the stored UUID is read
	 * without generating a missing one — generating would write into
	 * content that is removed moments later. For surviving parents
	 * `$generate` mints a missing UUID on purpose, so restoring
	 * still works after the parent has been renamed.
	 *
	 * Never throws: this runs inside deletion-blocking hooks, and a
	 * broken UUID must not prevent deletions site-wide.
	 */
	protected function uuidOf(Page|File|null $model, bool $generate = false): string|null
	{
		if ($model === null) {
			return null;
		}

		try {
			if ($generate === true) {
				return $model->uuid()?->toString();
			}

			$uuid = Uuid::for($model); // null when UUIDs are disabled

			if ($uuid === null) {
				return null;
			}

			$id = $uuid::retrieveId($model);

			if ($id === null || $id === '') {
				return null;
			}

			return ($model instanceof Page ? 'page' : 'file') . '://' . $id;
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * Restored content bypasses Kirby's model actions,
	 * so caches have to be flushed manually
	 */
	protected function flushCaches(): void
	{
		foreach (['pages', 'uuid'] as $cache) {
			try {
				$this->kirby->cache($cache)->flush();
			} catch (Throwable) {
				// cache not available/enabled — nothing to flush
			}
		}
	}
}
