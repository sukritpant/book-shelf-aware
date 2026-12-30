<?php
/**
 * Small JSON API used by the scan page.
 *   GET  api.php?action=lookup&code=9780140449136
 *   GET  api.php?action=search&q=dostoyevsky
 *   GET  api.php?action=locations
 *   POST api.php?action=add_book       (JSON body: book fields)
 *   POST api.php?action=move_book      (JSON body: id, location_id)
 *   POST api.php?action=delete_book    (JSON body: id)
 *   POST api.php?action=add_location   (JSON body: name, kind, parent_id)
 * POST requests need the X-CSRF-Token header.
 */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require_login(true);

$action = (string)($_GET['action'] ?? '');

function locations_payload(): array
{
    return array_map(fn($t) => [
        'id'    => $t['id'],
        'name'  => $t['loc']['name'],
        'kind'  => $t['loc']['kind'],
        'depth' => $t['depth'],
        'path'  => $t['path'],
    ], locations_tree());
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if ($action === 'lookup') {
            $code = parse_code((string)($_GET['code'] ?? ''));
            if ($code['raw'] === '') {
                json_out(['error' => 'No code given'], 400);
            }
            $existing = array_map('book_public', books_find_by_code($code));
            $meta = $existing ? null : metadata_for_code($code);
            json_out(['code' => $code, 'in_library' => $existing, 'metadata' => $meta]);
        }
        if ($action === 'search') {
            $q = trim((string)($_GET['q'] ?? ''));
            if (mb_strlen($q) < 2) {
                json_out(['library' => [], 'catalog' => []]);
            }
            [$where, $args] = book_search_where($q);
            $st = db()->prepare("SELECT * FROM books WHERE $where ORDER BY title LIMIT 20");
            $st->execute($args);
            json_out([
                'authors' => authors_matching($q),
                'library' => array_map('book_public', $st->fetchAll()),
                'catalog' => array_map('catalog_public', catalog_search($q)),
            ]);
        }
        if ($action === 'locations') {
            json_out(['locations' => locations_payload()]);
        }
        json_out(['error' => 'Unknown action'], 404);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_out(['error' => 'Method not allowed'], 405);
    }
    csrf_check();
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) {
        $in = $_POST;
    }

    switch ($action) {
        case 'add_book':
            $b = book_from_input($in);
            if ($b['title'] === null) {
                json_out(['error' => 'A title is needed'], 422);
            }
            $id = book_insert($b);
            if (!empty($in['ol_todo'])) {
                book_set_ol_todo($id, true);
            }
            json_out(['ok' => true, 'book' => book_public(book_get($id))]);

        case 'move_book':
            $id = (int)($in['id'] ?? 0);
            if (!book_get($id)) {
                json_out(['error' => 'Book not found'], 404);
            }
            $loc = isset($in['location_id']) && $in['location_id'] !== '' && $in['location_id'] !== null
                ? (int)$in['location_id'] : null;
            if ($loc !== null && !isset(locations_all()[$loc])) {
                json_out(['error' => 'Location not found'], 404);
            }
            book_move($id, $loc);
            json_out(['ok' => true, 'book' => book_public(book_get($id))]);

        case 'delete_book':
            $id = (int)($in['id'] ?? 0);
            if (!book_get($id)) {
                json_out(['error' => 'Book not found'], 404);
            }
            book_delete($id);
            json_out(['ok' => true]);

        case 'add_location':
            $name = trim((string)($in['name'] ?? ''));
            if ($name === '') {
                json_out(['error' => 'A name is needed'], 422);
            }
            $kind = isset(LOCATION_KINDS[$in['kind'] ?? '']) ? $in['kind'] : 'other';
            $parent = isset($in['parent_id']) && $in['parent_id'] !== '' ? (int)$in['parent_id'] : null;
            if ($parent !== null && !isset(locations_all()[$parent])) {
                $parent = null;
            }
            db()->prepare('INSERT INTO locations (parent_id, name, kind, notes, created_at) VALUES (?,?,?,?,?)')
                ->execute([$parent, mb_substr($name, 0, 150), $kind, null, now()]);
            $newId = (int)db()->lastInsertId();
            locations_all(true);
            json_out(['ok' => true, 'id' => $newId, 'locations' => locations_payload()]);
    }
    json_out(['error' => 'Unknown action'], 404);
} catch (Throwable $ex) {
    error_log('[book-library] ' . $ex->getMessage());
    json_out(['error' => 'Server error. Check the PHP error log.'], 500);
}
