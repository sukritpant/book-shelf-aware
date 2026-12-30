<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require_login();

$q = trim((string)($_GET['q'] ?? ''));
$locParam = (string)($_GET['location'] ?? '');
$sort = (string)($_GET['sort'] ?? 'title');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;

$where = [];
$args = [];

if ($q !== '') {
    // Search title, author, ISBN, barcode and notes. An ISBN typed with dashes still matches.
    [$searchSql, $searchArgs] = book_search_where($q);
    $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
    $where[] = '(' . $searchSql . " OR notes LIKE ? ESCAPE '!')";
    array_push($args, ...$searchArgs, ...[$like]);
}

$olOnly = ($_GET['ol'] ?? '') === 'todo';
if ($olOnly) {
    $where[] = "ol_status = 'todo'";
}

$locTitle = '';
if ($locParam === 'none') {
    $where[] = 'location_id IS NULL';
    $locTitle = 'Not stored anywhere yet';
} elseif (ctype_digit($locParam) && isset(locations_all()[(int)$locParam])) {
    $ids = location_descendants((int)$locParam);
    $where[] = 'location_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    array_push($args, ...$ids);
    $locTitle = location_path((int)$locParam);
}

$orderBy = [
    'title'   => 'title ASC',
    'author'  => 'authors ASC, title ASC',
    'newest'  => 'created_at DESC, id DESC',
    'updated' => 'updated_at DESC, id DESC',
][$sort] ?? 'title ASC';

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// Move several books at once: the ticked ones, or every book this search matches.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'move') {
    csrf_check();
    $back = books_url(['page' => null]);
    $dest = (string)($_POST['to'] ?? '');
    if ($dest !== 'none' && !(ctype_digit($dest) && isset(locations_all()[(int)$dest]))) {
        flash('Pick where the books should go.', 'error');
        redirect($back);
    }
    $destId = $dest === 'none' ? null : (int)$dest;
    if (($_POST['scope'] ?? '') === 'all') {
        $st = db()->prepare("UPDATE books SET location_id = ?, updated_at = ? $whereSql");
        $st->execute(array_merge([$destId, now()], $args));
    } else {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), fn($i) => $i > 0)));
        if (!$ids) {
            flash('Tick at least one book to move.', 'error');
            redirect($back);
        }
        $st = db()->prepare('UPDATE books SET location_id = ?, updated_at = ? WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute(array_merge([$destId, now()], $ids));
    }
    $n = $st->rowCount();
    $placeName = $destId === null ? 'Not stored anywhere yet' : location_path($destId);
    flash('Moved ' . $n . ' book' . ($n === 1 ? '' : 's') . ' to ' . $placeName . '.');
    redirect($back);
}

// CSV export of the current search.
if (($_GET['export'] ?? '') === 'csv') {
    $st = db()->prepare("SELECT * FROM books $whereSql ORDER BY $orderBy");
    $st->execute($args);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="books-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads UTF-8
    fputcsv($out, ['id', 'title', 'subtitle', 'authors', 'about the author', 'isbn13', 'isbn10', 'barcode', 'publisher', 'published',
        'place of publication', 'pages', 'language', 'format', 'location', 'for open library', 'notes', 'added']);
    while ($b = $st->fetch()) {
        fputcsv($out, [$b['id'], $b['title'], $b['subtitle'], $b['authors'], $b['author_info'], $b['isbn13'], $b['isbn10'], $b['barcode'],
            $b['publisher'], $b['published'], $b['publish_place'], $b['pages'], $b['language'], $b['physical_format'],
            location_path($b['location_id'] !== null ? (int)$b['location_id'] : null), $b['ol_status'] === 'todo' ? 'yes' : '',
            $b['notes'], $b['created_at']]);
    }
    exit;
}

$count = db()->prepare("SELECT COUNT(*) FROM books $whereSql");
$count->execute($args);
$total = (int)$count->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;

$st = db()->prepare("SELECT * FROM books $whereSql ORDER BY $orderBy LIMIT $perPage OFFSET $offset");
$st->execute($args);
$books = $st->fetchAll();

$olCount = (int)db()->query("SELECT COUNT(*) FROM books WHERE ol_status = 'todo'")->fetchColumn();

// Books scanned before that are no longer (or not yet) in the library.
$seenBefore = ($q !== '' && $page === 1 && $locParam === '') ? catalog_search($q) : [];

function books_url(array $change): string
{
    $params = array_merge($_GET, $change);
    $params = array_filter($params, fn($v) => $v !== '' && $v !== null);
    return 'books.php' . ($params ? '?' . http_build_query($params) : '');
}

page_header('Books', 'books');
?>
<h1><?= $olOnly ? 'For Open Library' : ($locTitle !== '' ? e($locTitle) : 'Your books') ?></h1>
<?php if ($olOnly): ?>
  <p class="muted">Books that aren’t in Open Library or Google Books yet. Each one shows what Open Library still needs.</p>
<?php endif; ?>

<form method="get" class="search search-wide">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="Title, author, ISBN or barcode" aria-label="Search title, author, ISBN or barcode" autofocus data-suggest>
  <select name="location" aria-label="Location">
    <option value="">Anywhere</option>
    <option value="none"<?= $locParam === 'none' ? ' selected' : '' ?>>Not stored anywhere yet</option>
    <?= location_options(ctype_digit($locParam) ? (int)$locParam : null, false) ?>
  </select>
  <select name="sort" aria-label="Sort">
    <option value="title"<?= $sort === 'title' ? ' selected' : '' ?>>Title A–Z</option>
    <option value="author"<?= $sort === 'author' ? ' selected' : '' ?>>Author A–Z</option>
    <option value="newest"<?= $sort === 'newest' ? ' selected' : '' ?>>Recently added</option>
    <option value="updated"<?= $sort === 'updated' ? ' selected' : '' ?>>Recently changed</option>
  </select>
  <?php if ($olOnly): ?><input type="hidden" name="ol" value="todo"><?php endif; ?>
  <button class="btn primary" type="submit">Search</button>
</form>

<p class="list-meta">
  <span><span class="num"><?= $total ?></span> book<?= $total === 1 ? '' : 's' ?><?= $q !== '' ? ' matching “' . e($q) . '”' : '' ?></span>
  <span class="list-links">
    <?php if ($olOnly): ?>
      <a href="<?= e(books_url(['ol' => null, 'page' => null])) ?>">Show all books</a>
    <?php elseif ($olCount > 0): ?>
      <a href="<?= e(books_url(['ol' => 'todo', 'page' => null])) ?>"><?= $olCount ?> for Open Library</a>
    <?php endif; ?>
    <a href="<?= e(books_url(['export' => 'csv', 'page' => null])) ?>">Download as CSV</a>
  </span>
</p>

<?php if (!$books): ?>
  <div class="empty">
    <?php if ($q !== '' && $seenBefore): ?>
      Nothing in your library matches, but you've scanned these before (below).
    <?php elseif ($q !== ''): ?>
      Nothing matches. <a href="book.php?new=1&code=<?= e(urlencode($q)) ?>">Add it as a new book?</a>
    <?php else: ?>
      No books here yet. <a href="scan.php">Start scanning</a>.
    <?php endif; ?>
  </div>
<?php else: ?>
  <form method="post" action="<?= e(books_url(['page' => null])) ?>" class="bulk" id="bulk" data-total="<?= $total ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="move">
  <label class="bulk-all"><input type="checkbox" id="bulkAll"> Select all on this page</label>
  <ul class="book-list book-list--pick">
    <?php foreach ($books as $b): ?>
      <li>
        <input type="checkbox" class="pick" name="ids[]" value="<?= (int)$b['id'] ?>" aria-label="Select <?= e($b['title']) ?>">
        <a href="book.php?id=<?= (int)$b['id'] ?>"><?= cover_img(book_cover_src($b), 'cover small') ?></a>
        <div class="book-info">
          <div class="title"><a href="book.php?id=<?= (int)$b['id'] ?>"><?= e($b['title']) ?></a></div>
          <div class="muted"><?= e($b['authors']) ?></div>
          <div class="where"><?= location_link($b['location_id'] !== null ? (int)$b['location_id'] : null) ?></div>
          <?php if ($b['ol_status'] === 'todo'): ?>
            <div class="ol-line"><span class="tag tag--out">For Open Library</span>
              <?php if ($olOnly && ($miss = ol_missing($b)[0])): ?><span class="muted small">Needs <?= e(strtolower(implode(', ', $miss))) ?></span><?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
  </ul>
  <div class="move-bar" id="moveBar" hidden>
    <div class="move-bar-in">
      <span class="move-count" id="moveCount" aria-live="polite">0 selected</span>
      <?php if ($total > count($books)): ?>
        <label class="move-scope"><input type="checkbox" name="scope" value="all" id="moveScope"> All <?= $total ?> matching books</label>
      <?php endif; ?>
      <select name="to" aria-label="Move to" required>
        <option value="" disabled selected>Move to…</option>
        <?= str_replace('<option value="">', '<option value="none">', location_options(null, true)) ?>
      </select>
      <button class="btn primary" type="submit">Move</button>
      <button class="btn" type="button" id="moveClear">Clear</button>
    </div>
  </div>
  </form>
  <?php if ($pages > 1): ?>
    <nav class="pager">
      <?php if ($page > 1): ?><a class="btn" href="<?= e(books_url(['page' => $page - 1])) ?>">Previous page</a><?php endif; ?>
      <span class="num">Page <?= $page ?> of <?= $pages ?></span>
      <?php if ($page < $pages): ?><a class="btn" href="<?= e(books_url(['page' => $page + 1])) ?>">Next page</a><?php endif; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>

<?php if ($seenBefore): ?>
<section class="listing">
  <h2>Scanned before, not in your library</h2>
  <ul class="book-list">
    <?php foreach ($seenBefore as $c): ?>
      <li>
        <?= cover_img($c['cover_url'], 'cover small') ?>
        <div class="book-info">
          <div class="title"><?= e($c['title']) ?></div>
          <div class="muted"><?= e($c['authors']) ?></div>
          <div class="where"><span class="tag tag--out">Not in your library</span></div>
        </div>
        <a class="btn" href="book.php?new=1&catalog=<?= (int)$c['id'] ?>">Add</a>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<?php page_footer(['assets/suggest.js', 'assets/bulk.js']); ?>
