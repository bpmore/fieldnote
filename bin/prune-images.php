<?php

/**
 * Orphaned-image sweeper. CLI only.
 *
 *   php bin/prune-images.php            report orphans (dry run)
 *   php bin/prune-images.php --delete   remove them
 *
 * Finds two kinds of garbage left behind before image replacement learned
 * to clean up after itself:
 *   - image records no post references
 *   - files under public/uploads/ no image record references and no text uses
 *
 * Records and files referenced by ANY post (draft or published) are never
 * touched. That includes images used inside the writing: platform imports
 * store those as files with no image record, so a missing record alone does
 * not mean a file is unused.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

// SleekDB triggers implicit-nullable deprecations on PHP 8.4 (same
// suppression bootstrap.php applies).
error_reporting(E_ALL & ~E_DEPRECATED);

require dirname(__DIR__) . '/vendor/autoload.php';

use SleekDB\Store;

$root = dirname(__DIR__);
// Same env overrides bootstrap.php honours, so this can be pointed at a
// disposable instance. Without them the only way to exercise a destructive
// sweeper was to run it against the real install, which is why it had none.
$dataDir   = getenv('FN_DATA_DIR') ?: $root . '/data';
$dbDir     = $dataDir . '/siteDatabase';
$uploadDir = getenv('FN_UPLOAD_DIR') ?: $root . '/public/uploads';
$delete    = in_array('--delete', $argv, true);

if (!is_dir($dbDir . '/images')) {
    echo "No image store found — nothing to prune.\n";
    exit(0);
}

// No query cache: this script deletes files, so it decides from the posts on
// disk rather than from a cached answer about them.
$dbOptions  = ['timeout' => false, 'auto_cache' => false];
$blogStore  = new Store('blog', $dbDir, $dbOptions);
$imageStore = new Store('images', $dbDir, $dbOptions);

// Resolve a stored path (relative to uploads/, or absolute pre-migration).
$resolve = static function (string $path) use ($uploadDir): string {
    if ($path === '') {
        return '';
    }
    return str_starts_with($path, '/') ? $path : $uploadDir . '/' . $path;
};

// Is a resolved path somewhere this script is allowed to delete?
//
// A pre-migration record stores an absolute path, and nothing constrains where
// it points: a record carried over from an old install, or hand-edited, could
// name a file anywhere on disk, and --delete would unlink it. The record is
// still an orphan and still worth reporting — but deleting a file outside the
// uploads directory is not this script's business.
$insideUploads = static function (string $path) use ($uploadDir): bool {
    if ($path === '') {
        return false;
    }
    $realUploads = realpath($uploadDir);
    $realTarget  = realpath($path);
    if ($realUploads === false || $realTarget === false) {
        return false;
    }
    return str_starts_with($realTarget, rtrim($realUploads, '/') . '/');
};
$skippedOutside = [];

$posts = $blogStore->findAll();
$pages = is_dir($dbDir . '/pages') ? (new Store('pages', $dbDir, $dbOptions))->findAll() : [];

// Everything the owner has written, as one string: post and page bodies, their
// revisions (a restore brings the image back with the text), and the settings,
// whose OpenGraph image and header code can name an upload too.
$written = '';
$sources = [$posts, $pages, (new Fieldnote\Config($dataDir))->load()];
array_walk_recursive($sources, static function (mixed $value) use (&$written): void {
    if (is_string($value)) {
        $written .= $value . "\n";
    }
});

// Matched on the bare filename, not the URL, so a moved basePath or a full
// https:// address still counts. ImageHandler names are random, so the only
// way to be wrong is to keep a file, never to delete one.
$inUse = static function (string $path) use ($written): bool {
    $name = basename($path);
    return $name !== ''
        && (str_contains($written, $name) || str_contains($written, rawurlencode($name)));
};

$referencedIds = [];
foreach ($posts as $post) {
    if (isset($post['image']) && is_numeric($post['image'])) {
        $referencedIds[(int) $post['image']] = true;
    }
}

$orphanRecords = []; // [id, resolvedPath]
$keptFiles     = []; // realpath => true, files owned by referenced records
foreach ($imageStore->findAll() as $record) {
    $id   = (int) $record['_id'];
    $path = $resolve((string) ($record['path'] ?? ''));
    if (!isset($referencedIds[$id])) {
        $orphanRecords[] = [$id, $path];
    } elseif ($path !== '' && ($real = realpath($path)) !== false) {
        $keptFiles[$real] = true;
    }
}

// Files owned by orphan records get removed with their record; exclude them
// from the recordless-file list so nothing is reported (or deleted) twice.
$orphanRecordFiles = [];
foreach ($orphanRecords as [, $path]) {
    if ($path !== '' && ($real = realpath($path)) !== false) {
        $orphanRecordFiles[$real] = true;
    }
}

$orphanFiles = [];
if (is_dir($uploadDir)) {
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iter as $file) {
        // Only file types ImageHandler writes; leaves .htaccess/.gitkeep
        // and anything an admin placed there by hand alone.
        if (!$file->isFile() || !in_array(strtolower($file->getExtension()), ['jpg', 'png', 'gif'], true)) {
            continue;
        }
        $real = $file->getRealPath();
        if (!isset($keptFiles[$real]) && !isset($orphanRecordFiles[$real]) && !$inUse($real)) {
            $orphanFiles[] = $real;
        }
    }
}

if ($orphanRecords === [] && $orphanFiles === []) {
    echo "Clean: every image record is referenced by a post and every upload is in use.\n";
    exit(0);
}

foreach ($orphanRecords as [$id, $path]) {
    printf("record #%d (no post references it)%s\n", $id, $path !== '' ? ' + ' . $path : '');
    if ($delete) {
        if ($path !== '' && is_file($path) && !$inUse($path)) {
            if ($insideUploads($path)) {
                @unlink($path);
            } else {
                $skippedOutside[] = $path;
            }
        }
        // The record goes either way: it is an orphan whatever its file is.
        $imageStore->deleteById($id);
    }
}
foreach ($orphanFiles as $path) {
    printf("file %s (nothing uses it)\n", $path);
    if ($delete) {
        // These come from walking the uploads tree, so they are inside it by
        // construction; checked anyway rather than assumed.
        if ($insideUploads($path)) {
            @unlink($path);
        } else {
            $skippedOutside[] = $path;
        }
    }
}

printf(
    "\n%d orphan record(s), %d orphan file(s) %s.\n",
    count($orphanRecords),
    count($orphanFiles),
    $delete ? 'deleted' : 'found — re-run with --delete to remove'
);
if ($skippedOutside !== []) {
    printf(
        "%d file(s) left alone: they sit outside %s and are not this script's to delete.\n",
        count($skippedOutside),
        $uploadDir
    );
    foreach ($skippedOutside as $path) {
        printf("  kept %s\n", $path);
    }
}
exit(0);
