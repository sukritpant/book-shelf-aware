<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $id = ctype_digit((string)($_POST['id'] ?? '')) ? (int)$_POST['id'] : null;

    if ($action === 'delete' && $id && ($b = book_get($id))) {
        book_delete($id);
        flash("Removed “{$b['title']}” from your library.");
        redirect('books.php');
    }
    if ($action === 'save') {
        $b = book_from_input($_POST);
        if ($b['title'] === null) {
            flash('A title is needed.', 'error');
            redirect($id ? "book.php?id=$id" : 'book.php?new=1');
        }
        if ($id && book_get($id)) {
            book_update($id, $b);
            flash('Saved.');
        } else {
            $id = book_insert($b);
            flash("Added “{$b['title']}”.");
        }
        redirect("book.php?id=$id");
    }
    redirect('books.php');
}

$book = null;
$isNew = isset($_GET['new']);
$matches = [];
$lookupNote = '';

if ($isNew) {
    $book = array_fill_keys(BOOK_FIELDS, null);
    $code = parse_code((string)($_GET['code'] ?? ''));
    $fromCatalog = ctype_digit((string)($_GET['catalog'] ?? '')) ? catalog_get((int)$_GET['catalog']) : null;
    if ($fromCatalog) {
        // "Add" on a book scanned before: copy its details.
        foreach (CATALOG_FIELDS as $f) {
            $book[$f] = $fromCatalog[$f];
        }
        $lookupNote = 'Details copied from books you scanned before. Choose where it goes and save.';
    } elseif ($code['raw'] !== '') {
        $matches = books_find_by_code($code);
        $book['barcode'] = $code['raw'];
        $book['isbn13'] = $code['isbn13'];
        $book['isbn10'] = $code['isbn10'];
        if ($meta = metadata_for_code($code)) {
            foreach ($meta as $k => $v) {
                if (array_key_exists($k, $book)) {
                    $book[$k] = $v;
                }
            }
            $lookupNote = 'Details filled in from ' . $meta['source'] . '. Check them and save.';
        } elseif ($code['is_isbn']) {
            $lookupNote = 'This ISBN was not found online. Type the details in.';
        }
    }
} else {
    $id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
    $book = book_get($id);
    if (!$book) {
        http_response_code(404);
        page_header('Not found');
        echo '<h1>Book not found</h1><p><a href="books.php">Back to your books</a></p>';
        page_footer();
        exit;
    }
}

$locId = $book['location_id'] !== null ? (int)$book['location_id'] : null;
page_header($isNew ? 'Add a book' : $book['title'], $isNew ? 'add' : 'books');
?>
<?php if ($isNew): ?>
  <h1>Add a book</h1>
  <form method="get" class="scan-form">
    <input type="hidden" name="new" value="1">
    <input name="code" placeholder="ISBN or barcode (optional) to fill in details" aria-label="ISBN or barcode" value="<?= e($_GET['code'] ?? '') ?>" inputmode="numeric">
    <button class="btn" type="submit">Look up</button>
  </form>
  <?php if ($matches): ?>
    <div class="flash flash-warn">
      You already have this book:
      <?php foreach ($matches as $m): ?>
        <div><a href="book.php?id=<?= (int)$m['id'] ?>"><?= e($m['title']) ?></a> in <?= location_link($m['location_id'] !== null ? (int)$m['location_id'] : null) ?></div>
      <?php endforeach; ?>
      Saving below adds another copy.
    </div>
  <?php endif; ?>
  <?php if ($lookupNote): ?><p class="muted"><?= e($lookupNote) ?></p><?php endif; ?>
<?php else: ?>
  <div class="book-head">
    <?= cover_img($book['cover_url'], 'cover big') ?>
    <div>
      <h1><?= e($book['title']) ?></h1>
      <?php if ($book['subtitle']): ?><p class="subtitle"><?= e($book['subtitle']) ?></p><?php endif; ?>
      <p><?= e($book['authors']) ?></p>
      <div class="shelfmark">
        <span class="shelfmark-label">Belongs in</span>
        <span class="shelfmark-place"><?= location_link($locId) ?></span>
      </div>
      <dl class="facts">
        <?php if ($book['isbn13']): ?><div><dt>ISBN</dt><dd class="num"><?= e($book['isbn13']) ?></dd></div><?php endif; ?>
        <?php if ($book['publisher']): ?><div><dt>Publisher</dt><dd><?= e($book['publisher']) ?></dd></div><?php endif; ?>
        <?php if ($book['published']): ?><div><dt>Published</dt><dd><?= e($book['published']) ?></dd></div><?php endif; ?>
        <?php if ($book['pages']): ?><div><dt>Pages</dt><dd class="num"><?= (int)$book['pages'] ?></dd></div><?php endif; ?>
      </dl>
    </div>
  </div>
  <?php if ($book['description']): ?>
    <details class="disclosure"><summary>Description</summary><p><?= nl2br(e(strip_tags($book['description']))) ?></p></details>
  <?php endif; ?>
<?php endif; ?>

<section class="panel">
  <h2><?= $isNew ? 'Details' : 'Edit details' ?></h2>
  <form method="post" class="grid-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <?php if (!$isNew): ?><input type="hidden" name="id" value="<?= (int)$book['id'] ?>"><?php endif; ?>
    <label class="wide">Title <input name="title" required maxlength="500" value="<?= e($book['title']) ?>"></label>
    <label class="wide">Subtitle <input name="subtitle" maxlength="500" value="<?= e($book['subtitle']) ?>"></label>
    <label class="wide">Author(s) <input name="authors" maxlength="500" value="<?= e($book['authors']) ?>"></label>
    <label class="wide">Stored in
      <select name="location_id"><?= location_options($locId) ?></select>
    </label>
    <label>ISBN-13 <input name="isbn13" maxlength="17" inputmode="numeric" value="<?= e($book['isbn13']) ?>"></label>
    <label>ISBN-10 <input name="isbn10" maxlength="13" value="<?= e($book['isbn10']) ?>"></label>
    <label>Barcode <input name="barcode" maxlength="64" value="<?= e($book['barcode']) ?>"></label>
    <label>Publisher <input name="publisher" maxlength="255" value="<?= e($book['publisher']) ?>"></label>
    <label>Published <input name="published" maxlength="50" value="<?= e($book['published']) ?>"></label>
    <label>Pages <input name="pages" inputmode="numeric" value="<?= e($book['pages'] !== null ? (string)$book['pages'] : '') ?>"></label>
    <label class="wide">Cover image URL <input name="cover_url" maxlength="500" value="<?= e($book['cover_url']) ?>"></label>
    <label class="wide">Notes <textarea name="notes" rows="2"><?= e($book['notes']) ?></textarea></label>
    <label class="wide">Description <textarea name="description" rows="4"><?= e($book['description']) ?></textarea></label>
    <div class="actions wide">
      <button type="submit" class="btn primary"><?= $isNew ? 'Add to library' : 'Save' ?></button>
      <a class="btn" href="books.php">Cancel</a>
    </div>
  </form>
  <?php if (!$isNew): ?>
  <form method="post" class="danger-zone" onsubmit="return confirm('Remove this book from your library?');">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="id" value="<?= (int)$book['id'] ?>">
    <button type="submit" class="btn danger">Remove from library</button>
  </form>
  <?php endif; ?>
</section>
<?php page_footer(); ?>
