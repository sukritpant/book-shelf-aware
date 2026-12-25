<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require_login();

$locs = locations_all();

function valid_parent(?int $parent, ?int $self = null): ?int
{
    $locs = locations_all();
    if ($parent === null || !isset($locs[$parent])) {
        return null;
    }
    if ($self !== null && in_array($parent, location_descendants($self), true)) {
        return null; // can't put a location inside itself
    }
    return $parent;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $name = trim((string)($_POST['name'] ?? ''));
    $kind = isset(LOCATION_KINDS[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'other';
    $notes = trim((string)($_POST['notes'] ?? '')) ?: null;
    $parent = ctype_digit((string)($_POST['parent_id'] ?? '')) ? (int)$_POST['parent_id'] : null;
    $id = ctype_digit((string)($_POST['id'] ?? '')) ? (int)$_POST['id'] : null;

    if ($action === 'create') {
        if ($name === '') {
            flash('Give the location a name.', 'error');
        } else {
            db()->prepare('INSERT INTO locations (parent_id, name, kind, notes, created_at) VALUES (?,?,?,?,?)')
                ->execute([valid_parent($parent), mb_substr($name, 0, 150), $kind, $notes, now()]);
            flash("Added “{$name}”.");
        }
        redirect('locations.php');
    }

    if ($action === 'update' && $id !== null && isset($locs[$id])) {
        if ($name === '') {
            flash('Give the location a name.', 'error');
            redirect('locations.php?edit=' . $id);
        }
        db()->prepare('UPDATE locations SET parent_id = ?, name = ?, kind = ?, notes = ? WHERE id = ?')
            ->execute([valid_parent($parent, $id), mb_substr($name, 0, 150), $kind, $notes, $id]);
        flash("Saved “{$name}”.");
        redirect('locations.php');
    }

    if ($action === 'delete' && $id !== null && isset($locs[$id])) {
        // Anything inside moves up one level so nothing gets lost.
        $up = $locs[$id]['parent_id'];
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE books SET location_id = ?, updated_at = ? WHERE location_id = ?')->execute([$up, now(), $id]);
        $pdo->prepare('UPDATE locations SET parent_id = ? WHERE parent_id = ?')->execute([$up, $id]);
        $pdo->prepare('DELETE FROM locations WHERE id = ?')->execute([$id]);
        $pdo->commit();
        $where = $up !== null ? '“' . $locs[$up]['name'] . '”' : 'the top level';
        flash("Deleted “{$locs[$id]['name']}”. Anything that was in it moved to {$where}.");
        redirect('locations.php');
    }
    redirect('locations.php');
}

// Book counts per location (direct), then roll up to totals.
$direct = [];
foreach (db()->query('SELECT location_id, COUNT(*) AS n FROM books WHERE location_id IS NOT NULL GROUP BY location_id') as $r) {
    $direct[(int)$r['location_id']] = (int)$r['n'];
}
$unplaced = (int)db()->query('SELECT COUNT(*) FROM books WHERE location_id IS NULL')->fetchColumn();
$tree = locations_tree();
$total = [];
foreach ($tree as $t) {
    $total[$t['id']] = 0;
    foreach (location_descendants($t['id']) as $d) {
        $total[$t['id']] += $direct[$d] ?? 0;
    }
}

$editId = ctype_digit((string)($_GET['edit'] ?? '')) ? (int)$_GET['edit'] : null;
$edit = $editId !== null ? ($locs[$editId] ?? null) : null;
$addInside = ctype_digit((string)($_GET['parent'] ?? '')) ? (int)$_GET['parent'] : null;

page_header('Locations', 'locations');
?>
<h1>Locations</h1>
<p class="muted">Set up where books can live: a home, its rooms, the shelves in a room, the boxes on a shelf. Nest them as deep as you like.</p>

<?php if ($edit): ?>
<section class="panel">
  <h2>Edit <?= e($edit['name']) ?></h2>
  <form method="post" class="grid-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="update">
    <input type="hidden" name="id" value="<?= $edit['id'] ?>">
    <label>Name <input name="name" required maxlength="150" value="<?= e($edit['name']) ?>"></label>
    <label>Type
      <select name="kind">
        <?php foreach (LOCATION_KINDS as $k => $kd): ?>
          <option value="<?= $k ?>"<?= $edit['kind'] === $k ? ' selected' : '' ?>><?= e($kd['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Inside
      <select name="parent_id">
        <option value="">— Top level —</option>
        <?= location_options($edit['parent_id'], false, $edit['id']) ?>
      </select>
    </label>
    <label class="wide">Notes <textarea name="notes" rows="2"><?= e($edit['notes']) ?></textarea></label>
    <div class="actions wide">
      <button type="submit" class="btn primary">Save</button>
      <a class="btn" href="locations.php">Cancel</a>
    </div>
  </form>
  <form method="post" class="danger-zone" onsubmit="return confirm('Delete this location? Books and locations inside it move up one level.');">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="id" value="<?= $edit['id'] ?>">
    <button type="submit" class="btn danger">Delete location</button>
    <span class="muted">Books and locations inside it move up one level. No books are deleted.</span>
  </form>
</section>
<?php endif; ?>


<section class="listing">
  <h2>Your locations</h2>
  <?php if (!$tree): ?>
    <p class="muted">No locations yet. Start with your home, then add rooms inside it.</p>
  <?php else: ?>
  <ul class="tree">
    <?php foreach ($tree as $t): $l = $t['loc']; ?>
      <li style="--depth: <?= $t['depth'] ?>">
        <span class="tree-name"><a href="books.php?location=<?= $l['id'] ?>"><?= e($l['name']) ?></a> <span class="kind"><?= e(kind_name($l['kind'])) ?></span></span>
        <span class="count num" title="<?= $direct[$l['id']] ?? 0 ?> directly here, <?= $total[$l['id']] ?> including everything inside"><?= $total[$l['id']] ?> book<?= $total[$l['id']] === 1 ? '' : 's' ?></span>
        <span class="tree-actions">
          <a href="locations.php?parent=<?= $l['id'] ?>">Add inside</a>
          <a href="locations.php?edit=<?= $l['id'] ?>">Edit</a>
        </span>
        <?php if (!empty($l['notes'])): ?><div class="tree-notes muted"><?= e($l['notes']) ?></div><?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if ($unplaced): ?>
    <p class="after-list"><a href="books.php?location=none"><?= $unplaced ?> book<?= $unplaced === 1 ? ' is' : 's are' ?> not stored anywhere yet</a></p>
  <?php endif; ?>
</section>

<section class="panel panel-after">
  <h2>Add a location</h2>
  <form method="post" class="grid-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <label>Name <input name="name" required maxlength="150" placeholder="e.g. Living room, Shelf 3, Box 12" <?= $addInside !== null ? 'autofocus' : '' ?>></label>
    <label>Type
      <select name="kind">
        <?php foreach (LOCATION_KINDS as $k => $kd): ?>
          <option value="<?= $k ?>"><?= e($kd['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Inside
      <select name="parent_id">
        <option value="">— Top level —</option>
        <?= location_options($addInside, false) ?>
      </select>
    </label>
    <label class="wide">Notes <input name="notes" placeholder="Optional, e.g. ‘blue plastic box, under the bed’"></label>
    <div class="actions wide"><button type="submit" class="btn primary">Add location</button></div>
  </form>
</section>
<?php page_footer(); ?>
