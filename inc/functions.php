<?php
/**
 * Shared helpers: escaping, ISBN handling, metadata lookup, schema.
 * This file has no side effects, so the installer can load it too.
 */
declare(strict_types=1);

const APP_NAME    = 'BookShelfAware';
const APP_VERSION = '0.8.0';
const SCHEMA_VERSION = 3;

const LOCATION_KINDS = [
    'place' => ['label' => 'Place / home',     'short' => 'Home'],
    'room'  => ['label' => 'Room',             'short' => 'Room'],
    'shelf' => ['label' => 'Shelf / bookcase', 'short' => 'Shelf'],
    'box'   => ['label' => 'Box',              'short' => 'Box'],
    'other' => ['label' => 'Other',            'short' => 'Place'],
];

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function kind_name(?string $kind): string
{
    return LOCATION_KINDS[$kind ?? 'other']['short'] ?? 'Place';
}

/* ------------------------------------------------------------------ */
/* ISBN / barcode handling                                             */
/* ------------------------------------------------------------------ */

function isbn10_valid(string $s): bool
{
    if (!preg_match('/^\d{9}[\dX]$/', $s)) {
        return false;
    }
    $sum = 0;
    for ($i = 0; $i < 10; $i++) {
        $v = $s[$i] === 'X' ? 10 : (int)$s[$i];
        $sum += $v * (10 - $i);
    }
    return $sum % 11 === 0;
}

function isbn13_valid(string $s): bool
{
    if (!preg_match('/^\d{13}$/', $s)) {
        return false;
    }
    $sum = 0;
    for ($i = 0; $i < 12; $i++) {
        $sum += (int)$s[$i] * ($i % 2 ? 3 : 1);
    }
    return (10 - $sum % 10) % 10 === (int)$s[12];
}

function isbn10_to_13(string $isbn10): string
{
    $base = '978' . substr($isbn10, 0, 9);
    $sum = 0;
    for ($i = 0; $i < 12; $i++) {
        $sum += (int)$base[$i] * ($i % 2 ? 3 : 1);
    }
    return $base . ((10 - $sum % 10) % 10);
}

function isbn13_to_10(string $isbn13): ?string
{
    if (strncmp($isbn13, '978', 3) !== 0) {
        return null; // 979 ISBNs have no ISBN-10 form
    }
    $base = substr($isbn13, 3, 9);
    $sum = 0;
    for ($i = 0; $i < 9; $i++) {
        $sum += (int)$base[$i] * (10 - $i);
    }
    $check = (11 - $sum % 11) % 11;
    return $base . ($check === 10 ? 'X' : (string)$check);
}

/**
 * Turn whatever was scanned or typed into a normalised code.
 * Returns raw (trimmed input), isbn13 / isbn10 (or null) and is_isbn.
 */
function parse_code(string $input): array
{
    $raw = trim($input);
    $clean = strtoupper(preg_replace('/[^0-9Xx]/', '', $raw) ?? '');
    $isbn13 = null;
    $isbn10 = null;

    // Book barcodes sometimes come with a 2 or 5 digit price add-on.
    if (in_array(strlen($clean), [15, 18], true) && isbn13_valid(substr($clean, 0, 13))) {
        $clean = substr($clean, 0, 13);
    }

    if (strlen($clean) === 13 && isbn13_valid($clean) && preg_match('/^97[89]/', $clean)) {
        $isbn13 = $clean;
        $isbn10 = isbn13_to_10($clean);
    } elseif (strlen($clean) === 10 && isbn10_valid($clean)) {
        $isbn10 = $clean;
        $isbn13 = isbn10_to_13($clean);
    }

    return [
        'raw'     => $raw,
        'isbn13'  => $isbn13,
        'isbn10'  => $isbn10,
        'is_isbn' => $isbn13 !== null,
    ];
}

/* ------------------------------------------------------------------ */
/* Book metadata lookup (Open Library, then Google Books)              */
/* ------------------------------------------------------------------ */

function http_get_json(string $url, int $timeout = 8): ?array
{
    $ua = 'HomeBookLibrary/' . APP_VERSION . ' (self-hosted)';
    $body = null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res !== false && $code >= 200 && $code < 300) {
            $body = $res;
        }
    } elseif (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => [
            'timeout' => $timeout,
            'header'  => "User-Agent: $ua\r\nAccept: application/json\r\n",
        ]]);
        $res = @file_get_contents($url, false, $ctx);
        if ($res !== false) {
            $body = $res;
        }
    }
    if ($body === null) {
        return null;
    }
    $data = json_decode($body, true);
    return is_array($data) ? $data : null;
}

function lookup_openlibrary(string $isbn13): ?array
{
    $key = 'ISBN:' . $isbn13;
    $data = http_get_json('https://openlibrary.org/api/books?format=json&jscmd=data&bibkeys=' . urlencode($key));
    return $data ? parse_openlibrary($data, $key) : null;
}

function parse_openlibrary(array $data, string $key): ?array
{
    if (empty($data[$key]['title'])) {
        return null;
    }
    $b = $data[$key];
    $authors = array_filter(array_map(fn($a) => $a['name'] ?? '', $b['authors'] ?? []));
    $publishers = array_filter(array_map(fn($p) => $p['name'] ?? '', $b['publishers'] ?? []));
    return [
        'title'       => (string)$b['title'],
        'subtitle'    => (string)($b['subtitle'] ?? ''),
        'authors'     => implode(', ', $authors),
        'publisher'   => implode(', ', $publishers),
        'published'   => (string)($b['publish_date'] ?? ''),
        'pages'       => isset($b['number_of_pages']) ? (int)$b['number_of_pages'] : null,
        'cover_url'   => (string)($b['cover']['medium'] ?? $b['cover']['large'] ?? ''),
        'description' => is_string($b['notes'] ?? null) ? $b['notes'] : '',
        'source'      => 'Open Library',
    ];
}

function lookup_google(string $isbn13, string $apiKey = ''): ?array
{
    $url = 'https://www.googleapis.com/books/v1/volumes?q=isbn:' . urlencode($isbn13);
    if ($apiKey !== '') {
        $url .= '&key=' . urlencode($apiKey);
    }
    $data = http_get_json($url);
    return $data ? parse_google($data) : null;
}

function parse_google(array $data): ?array
{
    $v = $data['items'][0]['volumeInfo'] ?? null;
    if (!$v || empty($v['title'])) {
        return null;
    }
    $cover = (string)($v['imageLinks']['thumbnail'] ?? $v['imageLinks']['smallThumbnail'] ?? '');
    $cover = preg_replace('#^http://#', 'https://', $cover);
    return [
        'title'       => (string)$v['title'],
        'subtitle'    => (string)($v['subtitle'] ?? ''),
        'authors'     => implode(', ', $v['authors'] ?? []),
        'publisher'   => (string)($v['publisher'] ?? ''),
        'published'   => (string)($v['publishedDate'] ?? ''),
        'pages'       => isset($v['pageCount']) ? (int)$v['pageCount'] : null,
        'cover_url'   => $cover,
        'description' => (string)($v['description'] ?? ''),
        'source'      => 'Google Books',
    ];
}

/** Look a book up online. Open Library first, Google Books fills any gaps. */
function fetch_book_metadata(string $isbn13, array $config = []): ?array
{
    $ol = lookup_openlibrary($isbn13);
    if ($ol && $ol['authors'] !== '' && $ol['cover_url'] !== '' && $ol['description'] !== '') {
        return $ol;
    }
    $g = lookup_google($isbn13, (string)($config['google_books_api_key'] ?? ''));
    if (!$ol) {
        return $g;
    }
    if ($g) {
        foreach ($ol as $k => $v) {
            if (($v === '' || $v === null) && !empty($g[$k])) {
                $ol[$k] = $g[$k];
            }
        }
        $ol['source'] = 'Open Library + Google Books';
    }
    return $ol;
}

/* ------------------------------------------------------------------ */
/* Database schema                                                     */
/* ------------------------------------------------------------------ */

function schema_sql(string $driver): array
{
    if ($driver === 'mysql') {
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        return [
            "CREATE TABLE IF NOT EXISTS app_meta (
                name VARCHAR(64) NOT NULL PRIMARY KEY,
                value TEXT NULL
            ) $t",
            "CREATE TABLE IF NOT EXISTS users (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(100) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                created_at DATETIME NOT NULL
            ) $t",
            "CREATE TABLE IF NOT EXISTS locations (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                parent_id INT UNSIGNED NULL,
                name VARCHAR(150) NOT NULL,
                kind VARCHAR(20) NOT NULL DEFAULT 'other',
                notes TEXT NULL,
                created_at DATETIME NOT NULL,
                INDEX idx_loc_parent (parent_id),
                CONSTRAINT fk_loc_parent FOREIGN KEY (parent_id) REFERENCES locations(id) ON DELETE SET NULL
            ) $t",
            "CREATE TABLE IF NOT EXISTS books (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                isbn13 VARCHAR(13) NULL,
                isbn10 VARCHAR(10) NULL,
                barcode VARCHAR(64) NULL,
                title VARCHAR(500) NOT NULL,
                subtitle VARCHAR(500) NULL,
                authors VARCHAR(500) NULL,
                publisher VARCHAR(255) NULL,
                published VARCHAR(50) NULL,
                pages INT NULL,
                cover_url VARCHAR(500) NULL,
                description TEXT NULL,
                location_id INT UNSIGNED NULL,
                notes TEXT NULL,
                language VARCHAR(50) NULL,
                publish_place VARCHAR(255) NULL,
                physical_format VARCHAR(50) NULL,
                author_info TEXT NULL,
                ol_status VARCHAR(20) NULL,
                cover_photo_id INT UNSIGNED NULL,
                details_photo_id INT UNSIGNED NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                INDEX idx_books_isbn13 (isbn13),
                INDEX idx_books_isbn10 (isbn10),
                INDEX idx_books_barcode (barcode),
                INDEX idx_books_title (title(100)),
                INDEX idx_books_location (location_id),
                CONSTRAINT fk_books_location FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE SET NULL
            ) $t",
            // Every book ever scanned or added, kept even after it leaves the library.
            "CREATE TABLE IF NOT EXISTS catalog (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                isbn13 VARCHAR(13) NULL,
                isbn10 VARCHAR(10) NULL,
                barcode VARCHAR(64) NULL,
                title VARCHAR(500) NOT NULL,
                subtitle VARCHAR(500) NULL,
                authors VARCHAR(500) NULL,
                publisher VARCHAR(255) NULL,
                published VARCHAR(50) NULL,
                pages INT NULL,
                cover_url VARCHAR(500) NULL,
                description TEXT NULL,
                source VARCHAR(50) NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uq_catalog_isbn13 (isbn13),
                INDEX idx_catalog_isbn10 (isbn10),
                INDEX idx_catalog_barcode (barcode),
                INDEX idx_catalog_title (title(100))
            ) $t",
            // Photos you take of a book (cover, title page), kept in the database so backups include them.
            "CREATE TABLE IF NOT EXISTS book_photos (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                book_id INT UNSIGNED NOT NULL,
                kind VARCHAR(20) NOT NULL,
                mime VARCHAR(30) NOT NULL,
                width INT NULL,
                height INT NULL,
                bytes MEDIUMBLOB NOT NULL,
                created_at DATETIME NOT NULL,
                INDEX idx_photos_book (book_id)
            ) $t",
        ];
    }

    return [
        "CREATE TABLE IF NOT EXISTS app_meta (name TEXT PRIMARY KEY, value TEXT)",
        "CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            created_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS locations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            parent_id INTEGER NULL REFERENCES locations(id) ON DELETE SET NULL,
            name TEXT NOT NULL,
            kind TEXT NOT NULL DEFAULT 'other',
            notes TEXT NULL,
            created_at TEXT NOT NULL
        )",
        "CREATE INDEX IF NOT EXISTS idx_loc_parent ON locations(parent_id)",
        "CREATE TABLE IF NOT EXISTS books (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            isbn13 TEXT NULL,
            isbn10 TEXT NULL,
            barcode TEXT NULL,
            title TEXT NOT NULL,
            subtitle TEXT NULL,
            authors TEXT NULL,
            publisher TEXT NULL,
            published TEXT NULL,
            pages INTEGER NULL,
            cover_url TEXT NULL,
            description TEXT NULL,
            location_id INTEGER NULL REFERENCES locations(id) ON DELETE SET NULL,
            notes TEXT NULL,
            language TEXT NULL,
            publish_place TEXT NULL,
            physical_format TEXT NULL,
            author_info TEXT NULL,
            ol_status TEXT NULL,
            cover_photo_id INTEGER NULL,
            details_photo_id INTEGER NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )",
        "CREATE INDEX IF NOT EXISTS idx_books_isbn13 ON books(isbn13)",
        "CREATE INDEX IF NOT EXISTS idx_books_isbn10 ON books(isbn10)",
        "CREATE INDEX IF NOT EXISTS idx_books_barcode ON books(barcode)",
        "CREATE INDEX IF NOT EXISTS idx_books_title ON books(title)",
        "CREATE INDEX IF NOT EXISTS idx_books_location ON books(location_id)",
        "CREATE TABLE IF NOT EXISTS catalog (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            isbn13 TEXT NULL UNIQUE,
            isbn10 TEXT NULL,
            barcode TEXT NULL,
            title TEXT NOT NULL,
            subtitle TEXT NULL,
            authors TEXT NULL,
            publisher TEXT NULL,
            published TEXT NULL,
            pages INTEGER NULL,
            cover_url TEXT NULL,
            description TEXT NULL,
            source TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )",
        "CREATE INDEX IF NOT EXISTS idx_catalog_isbn10 ON catalog(isbn10)",
        "CREATE INDEX IF NOT EXISTS idx_catalog_barcode ON catalog(barcode)",
        "CREATE INDEX IF NOT EXISTS idx_catalog_title ON catalog(title)",
        "CREATE TABLE IF NOT EXISTS book_photos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            book_id INTEGER NOT NULL,
            kind TEXT NOT NULL,
            mime TEXT NOT NULL,
            width INTEGER NULL,
            height INTEGER NULL,
            bytes BLOB NOT NULL,
            created_at TEXT NOT NULL
        )",
        "CREATE INDEX IF NOT EXISTS idx_photos_book ON book_photos(book_id)",
    ];
}

/** Columns added to books in schema v3, for upgrading older databases. */
const BOOKS_V3_COLUMNS = [
    'language'         => ['VARCHAR(50) NULL', 'TEXT NULL'],
    'publish_place'    => ['VARCHAR(255) NULL', 'TEXT NULL'],
    'physical_format'  => ['VARCHAR(50) NULL', 'TEXT NULL'],
    'author_info'      => ['TEXT NULL', 'TEXT NULL'],
    'ol_status'        => ['VARCHAR(20) NULL', 'TEXT NULL'],
    'cover_photo_id'   => ['INT UNSIGNED NULL', 'INTEGER NULL'],
    'details_photo_id' => ['INT UNSIGNED NULL', 'INTEGER NULL'],
];

/** What Open Library asks for when adding a book: the must-haves first, then what helps. */
const OPEN_LIBRARY_NEEDS = [
    'title'     => ['Title', true],
    'authors'   => ['Author', true],
    'publisher' => ['Publisher', true],
    'published' => ['Publish date', true],
    'isbn'      => ['ISBN', false],
    'pages'     => ['Number of pages', false],
    'language'  => ['Language', false],
    'cover'     => ['Cover photo', false],
];

/**
 * Settings from environment variables, used when running in Docker.
 * Returns null when BOOKLIB_DB_DRIVER is not set (normal config.php mode).
 */
function env_config(): ?array
{
    $driver = getenv('BOOKLIB_DB_DRIVER');
    if (!$driver) {
        return null;
    }
    if ($driver === 'sqlite') {
        $db = ['driver' => 'sqlite', 'path' => getenv('BOOKLIB_DB_PATH') ?: dirname(__DIR__) . '/data/library.sqlite'];
    } else {
        $db = [
            'driver' => 'mysql',
            'host'   => getenv('BOOKLIB_DB_HOST') ?: 'localhost',
            'port'   => (int)(getenv('BOOKLIB_DB_PORT') ?: 3306),
            'name'   => getenv('BOOKLIB_DB_NAME') ?: 'booklib',
            'user'   => getenv('BOOKLIB_DB_USER') ?: 'booklib',
            'pass'   => getenv('BOOKLIB_DB_PASS') ?: '',
        ];
    }
    return [
        'site_name' => getenv('BOOKLIB_SITE_NAME') ?: APP_NAME,
        'timezone'  => getenv('TZ') ?: 'UTC',
        'db'        => $db,
        'google_books_api_key' => getenv('BOOKLIB_GOOGLE_BOOKS_API_KEY') ?: '',
        'from_env'  => true,
    ];
}

/** True once the tables exist and a login has been created. */
function has_users(PDO $pdo): bool
{
    try {
        return (bool)$pdo->query('SELECT 1 FROM users LIMIT 1')->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function make_pdo(array $db): PDO
{
    if (($db['driver'] ?? '') === 'sqlite') {
        $pdo = new PDO('sqlite:' . $db['path']);
        $pdo->exec('PRAGMA foreign_keys = ON');
    } else {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $db['host'] ?? 'localhost',
            (int)($db['port'] ?? 3306),
            $db['name'] ?? ''
        );
        $pdo = new PDO($dsn, $db['user'] ?? '', $db['pass'] ?? '');
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
}
