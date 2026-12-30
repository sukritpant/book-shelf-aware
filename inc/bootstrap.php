<?php
/**
 * Loaded by every page except the installer.
 * Reads config, starts the session, connects to the database.
 */
declare(strict_types=1);

require_once __DIR__ . '/functions.php';

define('APP_ROOT', dirname(__DIR__));

if (is_file(APP_ROOT . '/config.php')) {
    $GLOBALS['CONFIG'] = require APP_ROOT . '/config.php';
} elseif ($envConfig = env_config()) {
    // Docker: settings come from environment variables. Until a login
    // exists, send everyone to the installer to create it.
    $GLOBALS['CONFIG'] = $envConfig;
    try {
        $pdo = make_pdo($envConfig['db']);
    } catch (Throwable $ex) {
        error_log('[book-library] database not reachable: ' . $ex->getMessage());
        http_response_code(503);
        header('Retry-After: 10');
        exit('The database is not reachable yet. If you just started the containers, wait a few seconds and reload.');
    }
    if (!has_users($pdo)) {
        header('Location: install.php');
        exit;
    }
} else {
    header('Location: install.php');
    exit;
}
date_default_timezone_set($GLOBALS['CONFIG']['timezone'] ?? 'UTC');

$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('booklib');
session_set_cookie_params([
    'lifetime' => 60 * 60 * 24 * 30,
    'path'     => '/',
    'secure'   => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

function config(?string $key = null, $default = null)
{
    if ($key === null) {
        return $GLOBALS['CONFIG'];
    }
    return $GLOBALS['CONFIG'][$key] ?? $default;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = make_pdo(config('db'));
        db_migrate($pdo);
    }
    return $pdo;
}

/** Bring an older database up to date. Cheap when nothing needs doing. */
function db_migrate(PDO $pdo): void
{
    try {
        $version = (int)$pdo->query("SELECT value FROM app_meta WHERE name = 'schema_version'")->fetchColumn();
    } catch (Throwable $ex) {
        return; // not installed yet
    }
    if ($version >= SCHEMA_VERSION) {
        return;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    foreach (schema_sql($driver) as $sql) {
        $pdo->exec($sql);
    }
    if ($version < 3) {
        // New in v3: Open Library details, photos and the "For Open Library" tag.
        foreach (BOOKS_V3_COLUMNS as $col => [$mysqlType, $sqliteType]) {
            try {
                $pdo->exec("ALTER TABLE books ADD COLUMN $col " . ($driver === 'mysql' ? $mysqlType : $sqliteType));
            } catch (Throwable $ex) {
                // Already there.
            }
        }
        // Books with no details from the internet at all were most likely typed in by hand.
        $pdo->exec("UPDATE books SET ol_status = 'todo' WHERE ol_status IS NULL AND cover_url IS NULL
            AND publisher IS NULL AND description IS NULL AND pages IS NULL");
    }
    if ($version < 2) {
        // New in v2: the catalogue. Fill it with the books already in the library.
        foreach ($pdo->query('SELECT * FROM books ORDER BY id')->fetchAll() as $b) {
            catalog_remember($b, 'your library', $pdo);
        }
    }
    $pdo->prepare('DELETE FROM app_meta WHERE name = ?')->execute(['schema_version']);
    $pdo->prepare('INSERT INTO app_meta (name, value) VALUES (?, ?)')->execute(['schema_version', (string)SCHEMA_VERSION]);
}

function site_name(): string
{
    return (string)config('site_name', APP_NAME);
}

/* ------------------------------------------------------------------ */
/* Auth, CSRF, flash messages                                          */
/* ------------------------------------------------------------------ */

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function require_login(bool $json = false): void
{
    if (current_user()) {
        return;
    }
    if ($json) {
        json_out(['error' => 'Not logged in'], 401);
    }
    $next = $_SERVER['REQUEST_URI'] ?? '';
    header('Location: login.php' . ($next ? '?next=' . urlencode($next) : ''));
    exit;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(400);
        exit('Your session expired. Go back, reload the page and try again.');
    }
}

function flash(string $msg, string $type = 'ok'): void
{
    $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ------------------------------------------------------------------ */
/* Locations                                                           */
/* ------------------------------------------------------------------ */

/** All locations keyed by id. Small table, so we load it once per request. */
function locations_all(bool $refresh = false): array
{
    static $cache = null;
    if ($cache === null || $refresh) {
        $cache = [];
        foreach (db()->query('SELECT * FROM locations ORDER BY name') as $row) {
            $row['id'] = (int)$row['id'];
            $row['parent_id'] = $row['parent_id'] !== null ? (int)$row['parent_id'] : null;
            $cache[$row['id']] = $row;
        }
    }
    return $cache;
}

function location_chain(?int $id): array
{
    $locs = locations_all();
    $chain = [];
    $seen = [];
    while ($id !== null && isset($locs[$id]) && !isset($seen[$id])) {
        $seen[$id] = true;
        array_unshift($chain, $locs[$id]);
        $id = $locs[$id]['parent_id'];
    }
    return $chain;
}

function location_path(?int $id, string $sep = ' › '): string
{
    if ($id === null) {
        return '';
    }
    return implode($sep, array_map(fn($l) => $l['name'], location_chain($id)));
}

/** Locations in tree order: [['id'=>..,'depth'=>..,'path'=>..,'loc'=>row], ...] */
function locations_tree(): array
{
    $locs = locations_all();
    $children = [];
    foreach ($locs as $l) {
        $p = ($l['parent_id'] !== null && isset($locs[$l['parent_id']])) ? $l['parent_id'] : 0;
        $children[$p][] = $l['id'];
    }
    $out = [];
    $walk = function (int $parent, int $depth) use (&$walk, &$out, $children, $locs) {
        foreach ($children[$parent] ?? [] as $id) {
            if (isset($out[$id])) {
                continue;
            }
            $out[$id] = ['id' => $id, 'depth' => $depth, 'path' => location_path($id), 'loc' => $locs[$id]];
            $walk($id, $depth + 1);
        }
    };
    $walk(0, 0);
    return array_values($out);
}

function location_descendants(int $id): array
{
    $locs = locations_all();
    $ids = [$id];
    $queue = [$id];
    while ($queue) {
        $cur = array_shift($queue);
        foreach ($locs as $l) {
            if ($l['parent_id'] === $cur && !in_array($l['id'], $ids, true)) {
                $ids[] = $l['id'];
                $queue[] = $l['id'];
            }
        }
    }
    return $ids;
}

function location_options(?int $selected, bool $allowNone = true, ?int $exclude = null): string
{
    $html = $allowNone ? '<option value="">— Not stored anywhere yet —</option>' : '';
    $skip = $exclude !== null ? location_descendants($exclude) : [];
    foreach (locations_tree() as $t) {
        if (in_array($t['id'], $skip, true)) {
            continue;
        }
        $label = str_repeat("\u{2003}", $t['depth']) . $t['loc']['name'];
        $sel = $selected === $t['id'] ? ' selected' : '';
        $html .= '<option value="' . $t['id'] . '"' . $sel . ' data-path="' . e($t['path']) . '">' . e($label) . '</option>';
    }
    return $html;
}

/* ------------------------------------------------------------------ */
/* Books                                                               */
/* ------------------------------------------------------------------ */

const BOOK_FIELDS = ['isbn13', 'isbn10', 'barcode', 'title', 'subtitle', 'authors', 'publisher',
    'published', 'pages', 'cover_url', 'description', 'location_id', 'notes',
    'language', 'publish_place', 'physical_format', 'author_info'];

function book_get(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM books WHERE id = ?');
    $st->execute([$id]);
    $b = $st->fetch();
    return $b ?: null;
}

/** Books already in the library that match a scanned code. */
function books_find_by_code(array $code): array
{
    $where = [];
    $args = [];
    if ($code['isbn13']) {
        $where[] = 'isbn13 = ?';
        $args[] = $code['isbn13'];
    }
    if ($code['isbn10']) {
        $where[] = 'isbn10 = ?';
        $args[] = $code['isbn10'];
    }
    if ($code['raw'] !== '') {
        $where[] = 'barcode = ?';
        $args[] = $code['raw'];
    }
    if (!$where) {
        return [];
    }
    $st = db()->prepare('SELECT * FROM books WHERE ' . implode(' OR ', $where) . ' ORDER BY id');
    $st->execute($args);
    return $st->fetchAll();
}

/** Clean user input into a row ready to save. */
function book_from_input(array $in): array
{
    $b = [];
    foreach (BOOK_FIELDS as $f) {
        $v = isset($in[$f]) && is_scalar($in[$f]) ? trim((string)$in[$f]) : '';
        $b[$f] = $v === '' ? null : $v;
    }
    $b['pages'] = $b['pages'] !== null && ctype_digit($b['pages']) ? (int)$b['pages'] : null;
    $b['location_id'] = $b['location_id'] !== null && ctype_digit($b['location_id'])
        && isset(locations_all()[(int)$b['location_id']]) ? (int)$b['location_id'] : null;
    if ($b['cover_url'] !== null && !preg_match('#^https?://#i', $b['cover_url'])) {
        $b['cover_url'] = null;
    }
    // Keep ISBN columns consistent whichever one was typed.
    $code = parse_code($b['isbn13'] ?? $b['isbn10'] ?? $b['barcode'] ?? '');
    if ($code['is_isbn']) {
        $b['isbn13'] = $code['isbn13'];
        $b['isbn10'] = $code['isbn10'];
    } else {
        $b['isbn13'] = $b['isbn13'] && isbn13_valid($b['isbn13']) ? $b['isbn13'] : null;
        $b['isbn10'] = $b['isbn10'] && isbn10_valid(strtoupper($b['isbn10'])) ? strtoupper($b['isbn10']) : null;
    }
    foreach (['title' => 500, 'subtitle' => 500, 'authors' => 500, 'publisher' => 255,
                 'published' => 50, 'cover_url' => 500, 'barcode' => 64, 'language' => 50,
                 'publish_place' => 255, 'physical_format' => 50, 'author_info' => 5000] as $f => $max) {
        if ($b[$f] !== null) {
            $b[$f] = mb_substr($b[$f], 0, $max);
        }
    }
    return $b;
}

function book_insert(array $b): int
{
    $b['created_at'] = $b['updated_at'] = now();
    $cols = array_keys($b);
    $sql = 'INSERT INTO books (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
    db()->prepare($sql)->execute(array_values($b));
    $id = (int)db()->lastInsertId();
    catalog_remember($b, 'your library');
    return $id;
}

function book_update(int $id, array $b): void
{
    $b['updated_at'] = now();
    $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($b)));
    $args = array_values($b);
    $args[] = $id;
    db()->prepare("UPDATE books SET $set WHERE id = ?")->execute($args);
    catalog_remember($b, 'your library');
}

/** WHERE clause for searching books by title, author, ISBN or barcode. */
function book_search_where(string $q, string $alias = ''): array
{
    $p = $alias !== '' ? $alias . '.' : '';
    $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
    $parts = [];
    $args = [];
    foreach (['title', 'subtitle', 'authors', 'publisher', 'isbn13', 'isbn10', 'barcode'] as $col) {
        $parts[] = "$p$col LIKE ? ESCAPE '!'";
        $args[] = $like;
    }
    $code = parse_code($q);
    if ($code['is_isbn']) {
        $parts[] = "{$p}isbn13 = ?";
        $args[] = $code['isbn13'];
    }
    return ['(' . implode(' OR ', $parts) . ')', $args];
}

/* ------------------------------------------------------------------ */
/* Catalogue: every book ever scanned or added, so a book is only      */
/* ever looked up online once, and can be found by name later.         */
/* ------------------------------------------------------------------ */

const CATALOG_FIELDS = ['isbn13', 'isbn10', 'barcode', 'title', 'subtitle', 'authors', 'publisher',
    'published', 'pages', 'cover_url', 'description'];

function catalog_get(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM catalog WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function catalog_find(array $code, ?PDO $pdo = null): ?array
{
    $pdo = $pdo ?? db();
    $tries = [];
    if ($code['isbn13']) {
        $tries[] = ['isbn13 = ?', $code['isbn13']];
    }
    if ($code['isbn10']) {
        $tries[] = ['isbn10 = ?', $code['isbn10']];
    }
    if (($code['raw'] ?? '') !== '') {
        $tries[] = ['barcode = ?', $code['raw']];
    }
    foreach ($tries as [$where, $arg]) {
        $st = $pdo->prepare("SELECT * FROM catalog WHERE $where ORDER BY id LIMIT 1");
        $st->execute([$arg]);
        if ($row = $st->fetch()) {
            return $row;
        }
    }
    return null;
}

/** Add a book to the catalogue, or refresh it. Only filled-in values overwrite. */
function catalog_remember(array $b, string $source, ?PDO $pdo = null): void
{
    $pdo = $pdo ?? db();
    if (empty($b['title'])) {
        return;
    }
    $row = [];
    foreach (CATALOG_FIELDS as $f) {
        $v = $b[$f] ?? null;
        $row[$f] = ($v === '' || $v === null) ? null : (string)$v;
    }
    $row['pages'] = $row['pages'] !== null && ctype_digit($row['pages']) ? (int)$row['pages'] : null;

    if ($row['isbn13']) {
        $st = $pdo->prepare('SELECT id FROM catalog WHERE isbn13 = ?');
        $st->execute([$row['isbn13']]);
    } elseif ($row['barcode']) {
        $st = $pdo->prepare('SELECT id FROM catalog WHERE isbn13 IS NULL AND barcode = ?');
        $st->execute([$row['barcode']]);
    } else {
        $st = $pdo->prepare('SELECT id FROM catalog WHERE isbn13 IS NULL AND barcode IS NULL AND title = ?');
        $st->execute([$row['title']]);
    }
    $id = $st->fetchColumn();

    if ($id) {
        $set = array_filter($row, fn($v) => $v !== null);
        $set['source'] = $source;
        $set['updated_at'] = now();
        $sql = 'UPDATE catalog SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set))) . ' WHERE id = ?';
        $pdo->prepare($sql)->execute([...array_values($set), (int)$id]);
    } else {
        $row['source'] = $source;
        $row['created_at'] = $row['updated_at'] = now();
        $cols = array_keys($row);
        $pdo->prepare('INSERT INTO catalog (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($row));
    }
}

/** Catalogue books matching a search that are not in the library right now. */
function catalog_search(string $q, int $limit = 20): array
{
    [$where, $args] = book_search_where($q, 'c');
    $sql = "SELECT c.* FROM catalog c WHERE $where AND NOT EXISTS (
                SELECT 1 FROM books b WHERE
                    (c.isbn13 IS NOT NULL AND b.isbn13 = c.isbn13)
                 OR (c.isbn13 IS NULL AND c.barcode IS NOT NULL AND b.barcode = c.barcode)
                 OR (c.isbn13 IS NULL AND c.barcode IS NULL AND b.title = c.title))
            ORDER BY c.title LIMIT " . (int)$limit;
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

/**
 * Details for a scanned code: from a copy in the library, then the catalogue,
 * and only then online. Online results are saved to the catalogue.
 */
function metadata_for_code(array $code): ?array
{
    $pick = function (array $row, string $source): array {
        $m = [];
        foreach (['title', 'subtitle', 'authors', 'publisher', 'published', 'pages', 'cover_url', 'description'] as $f) {
            $m[$f] = $row[$f] ?? null;
        }
        $m['pages'] = $m['pages'] !== null ? (int)$m['pages'] : null;
        $m['source'] = $source;
        return $m;
    };
    if ($books = books_find_by_code($code)) {
        return $pick($books[0], 'your library');
    }
    if ($row = catalog_find($code)) {
        return $pick($row, 'books you scanned before');
    }
    if (!$code['is_isbn']) {
        return null;
    }
    $meta = fetch_book_metadata($code['isbn13'], config());
    if ($meta) {
        catalog_remember($meta + ['isbn13' => $code['isbn13'], 'isbn10' => $code['isbn10'], 'barcode' => $code['raw']], $meta['source']);
    }
    return $meta;
}

/** Author names containing the search text, with how many of your books they wrote. */
function authors_matching(string $q, int $limit = 4): array
{
    $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
    $counts = [];
    $names = [];
    foreach (['books', 'catalog'] as $table) {
        $st = db()->prepare("SELECT authors FROM $table WHERE authors LIKE ? ESCAPE '!' LIMIT 200");
        $st->execute([$like]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $authors) {
            foreach (preg_split('/\s*[,;&]\s*|\s+and\s+/u', (string)$authors) as $name) {
                $name = trim($name);
                if ($name === '' || mb_stripos($name, $q) === false) {
                    continue;
                }
                $key = mb_strtolower($name);
                $names[$key] = $names[$key] ?? $name;
                if ($table === 'books') {
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                } else {
                    $counts[$key] = $counts[$key] ?? 0;
                }
            }
        }
    }
    arsort($counts);
    $out = [];
    foreach (array_slice($counts, 0, $limit, true) as $key => $n) {
        $out[] = ['name' => $names[$key], 'books' => $n];
    }
    return $out;
}

function catalog_public(array $c): array
{
    return [
        'id'          => (int)$c['id'],
        'isbn13'      => $c['isbn13'],
        'isbn10'      => $c['isbn10'],
        'barcode'     => $c['barcode'],
        'title'       => $c['title'],
        'subtitle'    => $c['subtitle'],
        'authors'     => $c['authors'],
        'publisher'   => $c['publisher'],
        'published'   => $c['published'],
        'pages'       => $c['pages'] !== null ? (int)$c['pages'] : null,
        'cover_url'   => $c['cover_url'],
        'description' => $c['description'],
    ];
}

function book_move(int $id, ?int $locationId): void
{
    db()->prepare('UPDATE books SET location_id = ?, updated_at = ? WHERE id = ?')->execute([$locationId, now(), $id]);
}

function book_delete(int $id): void
{
    db()->prepare('DELETE FROM books WHERE id = ?')->execute([$id]);
    db()->prepare('DELETE FROM book_photos WHERE book_id = ?')->execute([$id]);
}

/** Tag a book for adding to Open Library later, or take the tag off. */
function book_set_ol_todo(int $id, bool $todo): void
{
    db()->prepare('UPDATE books SET ol_status = ? WHERE id = ?')->execute([$todo ? 'todo' : null, $id]);
}

/** The cover to show: your own photo first, then the one found online. */
function book_cover_src(array $b): ?string
{
    if (!empty($b['cover_photo_id'])) {
        return 'photo.php?id=' . (int)$b['cover_photo_id'];
    }
    return $b['cover_url'] ?? null;
}

/** Labels of what Open Library still needs for this book. [missing must-haves, missing nice-to-haves] */
function ol_missing(array $b): array
{
    $have = [
        'title'     => !empty($b['title']),
        'authors'   => !empty($b['authors']),
        'publisher' => !empty($b['publisher']),
        'published' => !empty($b['published']),
        'isbn'      => !empty($b['isbn13']) || !empty($b['isbn10']),
        'pages'     => !empty($b['pages']),
        'language'  => !empty($b['language']),
        'cover'     => !empty($b['cover_photo_id']) || !empty($b['cover_url']),
    ];
    $must = $nice = [];
    foreach (OPEN_LIBRARY_NEEDS as $k => [$label, $required]) {
        if (!$have[$k]) {
            if ($required) {
                $must[] = $label;
            } else {
                $nice[] = $label;
            }
        }
    }
    return [$must, $nice];
}

/* ------------------------------------------------------------------ */
/* Photos                                                              */
/* ------------------------------------------------------------------ */

const PHOTO_KINDS = ['cover' => 'cover_photo_id', 'details' => 'details_photo_id'];
const PHOTO_MAX_BYTES = 8 * 1024 * 1024;

/**
 * Save an uploaded photo (an entry from $_FILES) for a book, replacing the old one.
 * Returns null when it worked, or a message saying what went wrong.
 */
function photo_store(int $bookId, string $kind, array $file): ?string
{
    if (!isset(PHOTO_KINDS[$kind])) {
        return 'Unknown kind of photo.';
    }
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return 'That photo is too large.';
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
        return 'The photo did not upload. Try again.';
    }
    if ((int)$file['size'] > PHOTO_MAX_BYTES) {
        return 'That photo is too large.';
    }
    $info = @getimagesize((string)$file['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
    if (!$info || !isset($types[$info[2]])) {
        return 'Use a JPEG, PNG or WebP photo.';
    }
    $bytes = (string)file_get_contents((string)$file['tmp_name']);
    $col = PHOTO_KINDS[$kind];

    $pdo = db();
    $st = $pdo->prepare('INSERT INTO book_photos (book_id, kind, mime, width, height, bytes, created_at) VALUES (?,?,?,?,?,?,?)');
    $st->bindValue(1, $bookId, PDO::PARAM_INT);
    $st->bindValue(2, $kind);
    $st->bindValue(3, $types[$info[2]]);
    $st->bindValue(4, (int)$info[0], PDO::PARAM_INT);
    $st->bindValue(5, (int)$info[1], PDO::PARAM_INT);
    $st->bindValue(6, $bytes, PDO::PARAM_LOB);
    $st->bindValue(7, now());
    $st->execute();
    $photoId = (int)$pdo->lastInsertId();

    photo_remove($bookId, $kind);
    $pdo->prepare("UPDATE books SET $col = ? WHERE id = ?")->execute([$photoId, $bookId]);
    return null;
}

/** Delete a book's photo of one kind. */
function photo_remove(int $bookId, string $kind): void
{
    $col = PHOTO_KINDS[$kind] ?? null;
    if ($col === null) {
        return;
    }
    $st = db()->prepare("SELECT $col FROM books WHERE id = ?");
    $st->execute([$bookId]);
    $old = $st->fetchColumn();
    if ($old) {
        db()->prepare('DELETE FROM book_photos WHERE id = ?')->execute([(int)$old]);
    }
    db()->prepare("UPDATE books SET $col = NULL WHERE id = ?")->execute([$bookId]);
}

/** Shape a book row for the JSON API. */
function book_public(array $b): array
{
    $loc = $b['location_id'] !== null ? (int)$b['location_id'] : null;
    return [
        'id'            => (int)$b['id'],
        'title'         => $b['title'],
        'subtitle'      => $b['subtitle'],
        'authors'       => $b['authors'],
        'isbn13'        => $b['isbn13'],
        'isbn10'        => $b['isbn10'],
        'barcode'       => $b['barcode'],
        'cover_url'     => book_cover_src($b),
        'ol_status'     => $b['ol_status'] ?? null,
        'location_id'   => $loc,
        'location_path' => location_path($loc),
        'notes'         => $b['notes'],
    ];
}
