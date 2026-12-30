<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require_login();

$bookCount = (int)db()->query('SELECT COUNT(*) FROM books')->fetchColumn();
$locCount = count(locations_all());
$unplaced = (int)db()->query('SELECT COUNT(*) FROM books WHERE location_id IS NULL')->fetchColumn();
$recent = db()->query('SELECT * FROM books ORDER BY created_at DESC, id DESC LIMIT 8')->fetchAll();

page_header('Home');
?>
<section class="home-head">
  <div class="home-find">
    <h1>Find a book</h1>
    <form method="get" action="books.php" class="search">
      <input type="search" name="q" placeholder="Title, author, ISBN or barcode" aria-label="Find a book by title, author, ISBN or barcode" autofocus data-suggest>
      <button class="btn" type="submit">Search</button>
    </form>
    <p class="home-or"><a class="btn primary" href="scan.php">Scan books</a> <button type="button" class="btn" id="installBtn" hidden>Install as an app</button></p>
    <p class="install-hint muted small" id="installHint" hidden>To use this as an app, tap Share, then Add to Home Screen.</p>
  </div>
  <div class="tiles">
    <a class="tile" href="books.php"><span class="tile-label">Book<?= $bookCount === 1 ? '' : 's' ?></span><span class="tile-num num"><?= $bookCount ?></span></a>
    <a class="tile" href="locations.php"><span class="tile-label">Location<?= $locCount === 1 ? '' : 's' ?></span><span class="tile-num num"><?= $locCount ?></span></a>
    <?php if ($unplaced): ?>
    <a class="tile warn" href="books.php?location=none"><span class="tile-label">Not stored yet</span><span class="tile-num num"><?= $unplaced ?></span></a>
    <?php endif; ?>
  </div>
</section>

<?php if ($locCount === 0): ?>
  <div class="panel">
    <h2>Start here</h2>
    <p>First <a href="locations.php">set up your locations</a>: your home, its rooms, then the shelves and boxes inside them. Then open <a href="scan.php">Scan</a> on your phone and start scanning.</p>
  </div>
<?php endif; ?>

<?php if ($recent): ?>
<section class="listing">
  <h2>Recently added</h2>
  <ul class="book-list">
    <?php foreach ($recent as $b): ?>
      <li>
        <a href="book.php?id=<?= (int)$b['id'] ?>"><?= cover_img(book_cover_src($b), 'cover small') ?></a>
        <div class="book-info">
          <div class="title"><a href="book.php?id=<?= (int)$b['id'] ?>"><?= e($b['title']) ?></a></div>
          <div class="muted"><?= e($b['authors']) ?></div>
          <div class="where"><?= location_link($b['location_id'] !== null ? (int)$b['location_id'] : null) ?></div>
        </div>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<?php page_footer(['assets/suggest.js']); ?>
