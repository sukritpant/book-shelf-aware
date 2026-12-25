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

// CSV export of the current search.
if (($_GET['export'] ?? '') === 'csv') {
    $st = db()->prepare("SELECT * FROM books $whereSql ORDER BY $orderBy");
    $st->execute($args);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="books-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads UTF-8
    fputcsv($out, ['id', 'title', 'subtitle', 'authors', 'isbn13', 'isbn10', 'barcode', 'publisher', 'published', 'pages', 'location', 'notes', 'added']);
    while ($b = $st->fetch()) {
        fputcsv($out, [$b['id'], $b['title'], $b['subtitle'], $b['authors'], $b['isbn13'], $b['isbn10'], $b['barcode'],
            $b['publisher'], $b['published'], $b['pages'],
            location_path($b['location_id'] !== null ? (int)$b['location_id'] : null), $b['notes'], $b['created_at']]);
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
<h1><?= $locTitle !== '' ? e($locTitle) : 'Your books' ?></h1>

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
  <button class="btn primary" type="submit">Search</button>
</form>

<p class="list-meta">
  <span><span class="num"><?= $total ?></span> book<?= $total === 1 ? '' : 's' ?><?= $q !== '' ? ' matching “' . e($q) . '”' : '' ?></span>
  <a href="<?= e(books_url(['export' => 'csv', 'page' => null])) ?>">Download as CSV</a>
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
  <ul class="book-list">
    <?php foreach ($books as $b): ?>
      <li>
        <a href="book.php?id=<?= (int)$b['id'] ?>"><?= cover_img($b['cover_url'], 'cover small') ?></a>
        <div class="book-info">
          <div class="title"><a href="book.php?id=<?= (int)$b['id'] ?>"><?= e($b['title']) ?></a></div>
          <div class="muted"><?= e($b['authors']) ?></div>
          <div class="where"><?= location_link($b['location_id'] !== null ? (int)$b['location_id'] : null) ?></div>
        </div>
      </li>
    <?php endforeach; ?>
  </ul>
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
<?php page_footer(['assets/suggest.js']); ?>
