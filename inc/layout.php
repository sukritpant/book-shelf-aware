<?php
declare(strict_types=1);

function page_header(string $title, string $active = ''): void
{
    $user = current_user();
    $nav = [
        'scan'      => ['scan.php', 'Scan'],
        'books'     => ['books.php', 'Books'],
        'locations' => ['locations.php', 'Locations'],
        'add'       => ['book.php?new=1', 'Add a book'],
    ];
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="description" content="Your home book library: scan a book to see which shelf or box it belongs in.">
<meta name="theme-color" content="#fdfdfb">
<title><?= e($title) ?> · <?= e(site_name()) ?></title>
<link rel="icon" href="assets/icon.svg?v=<?= APP_VERSION ?>" type="image/svg+xml">
<link rel="manifest" href="manifest.webmanifest">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="BookShelfAware">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link rel="preload" href="assets/fonts/epilogue-latin.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="assets/tokens.css?v=<?= APP_VERSION ?>">
<link rel="stylesheet" href="assets/base.css?v=<?= APP_VERSION ?>">
<link rel="stylesheet" href="assets/app.css?v=<?= APP_VERSION ?>">
</head>
<body>
<header class="topbar">
  <div class="topbar-in">
    <a class="brand" href="index.php" aria-label="<?= e(site_name()) ?>, home"><img class="brand-logo" src="assets/icon.svg?v=<?= APP_VERSION ?>" alt="" width="28" height="28"><?= e(site_name()) ?></a>
    <?php if ($user): ?>
    <nav aria-label="Main">
      <?php foreach ($nav as $key => [$href, $label]): ?>
        <a href="<?= e($href) ?>"<?= $active === $key ? ' class="active" aria-current="page"' : '' ?>><?= e($label) ?></a>
      <?php endforeach; ?>
      <form method="post" action="logout.php" class="inline">
        <?= csrf_field() ?><button class="linkish" type="submit">Log out</button>
      </form>
    </nav>
    <?php endif; ?>
  </div>
</header>
<main>
<?php foreach (take_flashes() as $f): ?>
  <div class="flash flash-<?= e($f['type']) ?>" role="status"><?= e($f['msg']) ?></div>
<?php endforeach;
}

function page_footer(array $scripts = []): void
{
    ?>
</main>
<footer class="foot"><?= e(APP_NAME) ?>, version <?= APP_VERSION ?></footer>
<?php foreach (array_merge($scripts, ['assets/pwa.js']) as $s): ?>
<script src="<?= e($s) ?>?v=<?= APP_VERSION ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}

function cover_img(?string $url, string $class = 'cover'): string
{
    if (!$url) {
        return '<div class="' . e($class) . ' cover-empty" aria-hidden="true"></div>';
    }
    return '<img class="' . e($class) . '" src="' . e($url) . '" alt="" loading="lazy" referrerpolicy="no-referrer">';
}

function location_link(?int $id): string
{
    if ($id === null) {
        return '<span class="tag tag--out">Not stored yet</span>';
    }
    $parts = [];
    foreach (location_chain($id) as $l) {
        $parts[] = '<a href="books.php?location=' . $l['id'] . '">' . e($l['name']) . '</a>';
    }
    return '<span class="locpath">' . implode(' <span class="sep" aria-hidden="true">›</span> ', $parts) . '</span>';
}
