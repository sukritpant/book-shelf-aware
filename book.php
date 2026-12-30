<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        // PHP drops the whole form when the upload is bigger than it allows.
        flash('The photos were too large to upload. Try smaller ones.', 'error');
        redirect($_SERVER['REQUEST_URI'] ?? 'books.php');
    }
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
            $msg = 'Saved.';
        } else {
            $id = book_insert($b);
            $msg = "Added “{$b['title']}”" . ($b['location_id'] !== null ? ' to ' . location_path($b['location_id']) : '') . '.';
        }
        book_set_ol_todo($id, !empty($_POST['ol_todo']));
        foreach (array_keys(PHOTO_KINDS) as $kind) {
            if (!empty($_POST["remove_{$kind}_photo"])) {
                photo_remove($id, $kind);
            }
            if ($err = photo_store($id, $kind, $_FILES["{$kind}_photo"] ?? [])) {
                flash(($kind === 'cover' ? 'Cover photo: ' : 'Title page photo: ') . $err, 'error');
            }
        }
        flash($msg);
        redirect(($_POST['from'] ?? '') === 'scan' ? 'scan.php' : "book.php?id=$id");
    }
    redirect('books.php');
}

$book = null;
$isNew = isset($_GET['new']);
$matches = [];
$lookupNote = '';
$notOnline = false;   // nothing found on the internet: suggest adding it to Open Library
$from = ($_GET['from'] ?? '') === 'scan' ? 'scan' : '';

if ($isNew) {
    $book = array_fill_keys(BOOK_FIELDS, null);
    $book['title'] = mb_substr(trim((string)($_GET['title'] ?? '')), 0, 500) ?: null;
    $loc = (string)($_GET['loc'] ?? '');
    $book['location_id'] = ctype_digit($loc) && isset(locations_all()[(int)$loc]) ? (int)$loc : null;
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
        // The scanner already looked this one up and found nothing, so don't ask the internet again.
        $meta = isset($_GET['nf']) ? null : metadata_for_code($code);
        if ($meta) {
            foreach ($meta as $k => $v) {
                if (array_key_exists($k, $book)) {
                    $book[$k] = $v;
                }
            }
            $lookupNote = 'Details filled in from ' . $meta['source'] . '. Check them and save.';
        } elseif ($code['is_isbn']) {
            $lookupNote = 'This ISBN isn’t in Open Library or Google Books.';
            $notOnline = true;
        } else {
            $lookupNote = 'This barcode isn’t an ISBN, so there are no details online.';
            $notOnline = true;
        }
    } else {
        $notOnline = true;   // a book typed in by hand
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
$olTodo = $isNew ? $notOnline : ($book['ol_status'] ?? null) === 'todo';
$olNote = '<span class="h-note">Open Library needs this</span>';
$photos = [];
if (!$isNew) {
    foreach (PHOTO_KINDS as $kind => $col) {
        if (!empty($book[$col])) {
            $photos[$kind] = 'photo.php?id=' . (int)$book[$col];
        }
    }
}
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
  <?php if ($notOnline): ?>
    <div class="ol-ask">
      <p><strong>Not online yet.</strong> Fill in what you can and take a photo of the cover and the title page. The book will be tagged “For Open Library” so you can add it there later.</p>
      <p class="muted">Open Library needs the title, author, publisher and publish date. The ISBN, page count, language and a cover photo help too.</p>
    </div>
  <?php endif; ?>
<?php else: ?>
  <div class="book-head">
    <?= cover_img(book_cover_src($book), 'cover big') ?>
    <div>
      <?php if ($olTodo): ?><p class="result-state"><span class="tag tag--out">For Open Library</span></p><?php endif; ?>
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
        <?php if ($book['publish_place']): ?><div><dt>Place</dt><dd><?= e($book['publish_place']) ?></dd></div><?php endif; ?>
        <?php if ($book['pages']): ?><div><dt>Pages</dt><dd class="num"><?= (int)$book['pages'] ?></dd></div><?php endif; ?>
        <?php if ($book['language']): ?><div><dt>Language</dt><dd><?= e($book['language']) ?></dd></div><?php endif; ?>
        <?php if ($book['physical_format']): ?><div><dt>Format</dt><dd><?= e($book['physical_format']) ?></dd></div><?php endif; ?>
      </dl>
      <?php if (isset($photos['details'])): ?>
        <p class="small"><a href="<?= e($photos['details']) ?>" target="_blank" rel="noopener">See the title page photo</a></p>
      <?php endif; ?>
      <?php if ($olTodo): [$olMust, $olNice] = ol_missing($book); ?>
        <p class="ol-missing small">
          <?php if ($olMust): ?>Open Library still needs: <?= e(implode(', ', $olMust)) ?>.<?php else: ?>Ready for Open Library.<?php endif; ?>
          <?php if ($olNice): ?><span class="muted">Would help: <?= e(implode(', ', $olNice)) ?>.</span><?php endif; ?>
        </p>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($book['author_info']): ?>
    <details class="disclosure"><summary>About the author</summary><p><?= nl2br(e($book['author_info'])) ?></p></details>
  <?php endif; ?>
  <?php if ($book['description']): ?>
    <details class="disclosure"><summary>Description</summary><p><?= nl2br(e(strip_tags($book['description']))) ?></p></details>
  <?php endif; ?>
<?php endif; ?>

<section class="panel">
  <h2><?= $isNew ? 'Details' : 'Edit details' ?></h2>
  <form method="post" class="grid-form" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <?php if (!$isNew): ?><input type="hidden" name="id" value="<?= (int)$book['id'] ?>"><?php endif; ?>
    <?php if ($from): ?><input type="hidden" name="from" value="<?= e($from) ?>"><?php endif; ?>
    <label class="wide">Title <?= $olTodo ? $olNote : '' ?><input name="title" required maxlength="500" value="<?= e($book['title']) ?>"></label>
    <label class="wide">Subtitle <input name="subtitle" maxlength="500" value="<?= e($book['subtitle']) ?>"></label>
    <label class="wide">Author(s) <?= $olTodo ? $olNote : '' ?><input name="authors" maxlength="500" value="<?= e($book['authors']) ?>" placeholder="Separate several authors with commas"></label>
    <label class="wide">About the author <textarea name="author_info" rows="2" placeholder="Born, died, other spellings of the name: anything that tells this author apart"><?= e($book['author_info']) ?></textarea></label>
    <label class="wide">Stored in
      <select name="location_id"><?= location_options($locId) ?></select>
    </label>

    <fieldset class="wide photo-set">
      <legend>Photos</legend>
      <?php foreach (['cover' => ['Cover', 'The front cover'], 'details' => ['Title page', 'The page with the author, publisher and year']] as $kind => [$label, $hint]): ?>
        <div class="photo-field">
          <div class="photo-preview" data-preview="<?= $kind ?>">
            <?php if (isset($photos[$kind])): ?><img src="<?= e($photos[$kind]) ?>" alt="<?= e($label) ?> photo"><?php endif; ?>
          </div>
          <div class="photo-controls">
            <label class="btn photo-pick"><?= (isset($photos[$kind]) ? 'Replace ' : 'Add ') . strtolower($label) . ' photo' ?>
              <input type="file" name="<?= $kind ?>_photo" accept="image/*" data-photo="<?= $kind ?>">
            </label>
            <span class="muted small"><?= e($hint) ?></span>
            <?php if (isset($photos[$kind])): ?>
              <label class="check small"><input type="checkbox" name="remove_<?= $kind ?>_photo" value="1"> Remove this photo</label>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </fieldset>

    <label>ISBN-13 <input name="isbn13" maxlength="17" inputmode="numeric" value="<?= e($book['isbn13']) ?>"></label>
    <label>ISBN-10 <input name="isbn10" maxlength="13" value="<?= e($book['isbn10']) ?>"></label>
    <label>Barcode <input name="barcode" maxlength="64" value="<?= e($book['barcode']) ?>"></label>
    <label>Publisher <?= $olTodo ? $olNote : '' ?><input name="publisher" maxlength="255" value="<?= e($book['publisher']) ?>"></label>
    <label>Published <?= $olTodo ? $olNote : '' ?><input name="published" maxlength="50" value="<?= e($book['published']) ?>" placeholder="Year, or the full date"></label>
    <label>Place of publication <input name="publish_place" maxlength="255" value="<?= e($book['publish_place']) ?>" placeholder="e.g. Kathmandu"></label>
    <label>Pages <input name="pages" inputmode="numeric" value="<?= e($book['pages'] !== null ? (string)$book['pages'] : '') ?>"></label>
    <label>Language <input name="language" maxlength="50" list="languages" value="<?= e($book['language']) ?>"></label>
    <label>Format
      <select name="physical_format">
        <option value="">Not sure</option>
        <?php foreach (['Paperback', 'Hardcover', 'Mass market paperback', 'Spiral-bound', 'Pamphlet', 'Other'] as $fmt): ?>
          <option<?= $book['physical_format'] === $fmt ? ' selected' : '' ?>><?= $fmt ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <datalist id="languages">
      <?php foreach (['English', 'Nepali', 'Hindi', 'Maithili', 'Newari', 'Sanskrit', 'Bengali', 'Urdu', 'Tibetan', 'French', 'German', 'Spanish', 'Japanese', 'Chinese'] as $lang): ?>
        <option value="<?= $lang ?>">
      <?php endforeach; ?>
    </datalist>
    <label class="wide">Cover image URL <input name="cover_url" maxlength="500" value="<?= e($book['cover_url']) ?>"></label>
    <label class="wide">Notes <textarea name="notes" rows="2"><?= e($book['notes']) ?></textarea></label>
    <label class="wide">Description <textarea name="description" rows="4"><?= e($book['description']) ?></textarea></label>
    <label class="check wide"><input type="checkbox" name="ol_todo" value="1"<?= $olTodo ? ' checked' : '' ?>> For Open Library: this book isn’t online yet, so keep it on the list to add there</label>
    <div class="actions wide">
      <button type="submit" class="btn primary"><?= $isNew ? 'Add to library' : 'Save' ?></button>
      <a class="btn" href="<?= $from === 'scan' ? 'scan.php' : 'books.php' ?>">Cancel</a>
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
<?php page_footer(['assets/photos.js']); ?>
