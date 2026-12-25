<?php
/**
 * One-time web installer. Creates the database tables, your login,
 * and config.php. It refuses to run again once config.php exists.
 */
declare(strict_types=1);
require __DIR__ . '/inc/functions.php';

$root = __DIR__;
$configPath = $root . '/config.php';
session_name('booklib_install');
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$env = is_file($configPath) ? null : env_config();
if ($env) {
    // Docker: the database is set by environment variables, only the login is asked for.
    try {
        $installed = has_users(make_pdo($env['db']));
    } catch (Throwable $ex) {
        $installed = false;
    }
} else {
    $installed = is_file($configPath);
}
$errors = [];
$configText = null;
$done = false;

$checks = [
    'PHP 8.0 or newer'            => version_compare(PHP_VERSION, '8.0.0', '>='),
    'PDO MySQL or PDO SQLite'     => extension_loaded('pdo_mysql') || extension_loaded('pdo_sqlite'),
    'cURL or allow_url_fopen (for looking books up online)' => function_exists('curl_init') || (bool)ini_get('allow_url_fopen'),
    'mbstring'                    => extension_loaded('mbstring'),
];

$in = [
    'site_name' => 'BookShelfAware',
    'timezone'  => date_default_timezone_get(),
    'driver'    => extension_loaded('pdo_mysql') ? 'mysql' : 'sqlite',
    'db_host'   => 'localhost',
    'db_port'   => '3306',
    'db_name'   => '',
    'db_user'   => '',
    'username'  => '',
];

if (!$installed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $errors[] = 'Your session expired. Reload the page and try again.';
    }
    foreach ($in as $k => $v) {
        $in[$k] = trim((string)($_POST[$k] ?? $v));
    }
    $dbPass = (string)($_POST['db_pass'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    $password2 = (string)($_POST['password2'] ?? '');

    if (!in_array($in['timezone'], timezone_identifiers_list(), true)) {
        $errors[] = 'Pick a valid time zone.';
    }
    if ($in['username'] === '') {
        $errors[] = 'Choose a username.';
    }
    if (strlen($password) < 8) {
        $errors[] = 'The password must be at least 8 characters.';
    }
    if ($password !== $password2) {
        $errors[] = 'The two passwords do not match.';
    }

    if ($env) {
        $db = $env['db'];
        $in['site_name'] = $env['site_name'];
        $in['timezone'] = $env['timezone'];
        if ($db['driver'] === 'sqlite' && !is_writable(dirname($db['path']))) {
            $errors[] = 'The database folder ' . dirname($db['path']) . ' is not writable.';
        }
    } elseif ($in['driver'] === 'sqlite') {
        $db = ['driver' => 'sqlite', 'path' => $root . '/data/library.sqlite'];
        if (!is_writable($root . '/data')) {
            $errors[] = 'The data/ folder is not writable. In DirectAdmin’s File Manager set its permissions to 755 (or 775).';
        }
    } else {
        $in['driver'] = 'mysql';
        $db = [
            'driver' => 'mysql',
            'host'   => $in['db_host'] ?: 'localhost',
            'port'   => (int)($in['db_port'] ?: 3306),
            'name'   => $in['db_name'],
            'user'   => $in['db_user'],
            'pass'   => $dbPass,
        ];
        if ($db['name'] === '' || $db['user'] === '') {
            $errors[] = 'Fill in the database name and user.';
        }
    }

    if (!$errors) {
        try {
            $pdo = make_pdo($db);
            foreach (schema_sql($db['driver']) as $sql) {
                $pdo->exec($sql);
            }
            $hasUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
            if ($hasUsers) {
                // Re-installing over an existing database: keep the books, replace the login.
                $pdo->prepare('DELETE FROM users')->execute();
            }
            $pdo->prepare('INSERT INTO users (username, password_hash, created_at) VALUES (?,?,?)')
                ->execute([$in['username'], password_hash($password, PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
            $pdo->prepare('DELETE FROM app_meta WHERE name = ?')->execute(['schema_version']);
            $pdo->prepare('INSERT INTO app_meta (name, value) VALUES (?, ?)')->execute(['schema_version', (string)SCHEMA_VERSION]);

            $config = [
                'site_name' => $in['site_name'] ?: 'BookShelfAware',
                'timezone'  => $in['timezone'],
                'db'        => $db,
                // Optional: a Google Books API key raises the lookup limit. Leave empty to go without.
                'google_books_api_key' => '',
            ];
            if ($env) {
                $done = true;
            } else {
            $configText = "<?php\n// Created by install.php on " . date('Y-m-d H:i') . "\nreturn " . var_export($config, true) . ";\n";
            if (@file_put_contents($configPath, $configText, LOCK_EX) !== false) {
                @chmod($configPath, 0640);
                $done = true;
                $configText = null;
            }
            }
        } catch (Throwable $ex) {
            $errors[] = 'Database error: ' . $ex->getMessage();
        }
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Install · BookShelfAware</title>
<link rel="icon" href="assets/icon.svg?v=<?= APP_VERSION ?>" type="image/svg+xml">
<link rel="stylesheet" href="assets/tokens.css?v=<?= APP_VERSION ?>">
<link rel="stylesheet" href="assets/base.css?v=<?= APP_VERSION ?>">
<link rel="stylesheet" href="assets/app.css?v=<?= APP_VERSION ?>">
</head>
<body>
<header class="topbar"><div class="topbar-in"><span class="brand"><img class="brand-logo" src="assets/icon.svg?v=<?= APP_VERSION ?>" alt="" width="28" height="28">BookShelfAware: install</span></div></header>
<main>
<?php if ($installed): ?>
  <section class="panel narrow">
    <h1>Already installed</h1>
    <?php if ($env): ?>
    <p>Your login is already set up, so the installer is switched off. <a href="index.php">Go to your library</a>.</p>
    <?php else: ?>
    <p>config.php exists, so the installer is switched off. <a href="index.php">Go to your library</a>.</p>
    <p class="muted">To start over, delete config.php (your database stays) and open this page again. You can also delete install.php now.</p>
    <?php endif; ?>
  </section>
<?php elseif ($done): ?>
  <section class="panel narrow">
    <h1>All set</h1>
    <p>Your library is ready.<?php if (!$env): ?> For safety, delete <code>install.php</code> from the server now (it is already locked).<?php endif; ?></p>
    <p><a class="btn primary" href="login.php">Log in</a></p>
  </section>
<?php elseif ($configText !== null): ?>
  <section class="panel">
    <h1>Almost done</h1>
    <p>The database is set up, but this folder isn’t writable so I couldn’t save <code>config.php</code>.
       Create a file called <code>config.php</code> next to <code>index.php</code> with exactly this content, then <a href="login.php">log in</a>.</p>
    <textarea rows="16" readonly class="mono"><?= e($configText) ?></textarea>
  </section>
<?php else: ?>
  <section class="panel">
    <h1>Set up your library</h1>
    <ul class="checks">
      <?php foreach ($checks as $label => $ok): ?>
        <li class="<?= $ok ? 'ok' : 'bad' ?>"><span class="tag <?= $ok ? 'tag--in' : 'tag--out' ?>"><?= $ok ? 'OK' : 'Missing' ?></span> <?= e($label) ?></li>
      <?php endforeach; ?>
    </ul>
    <?php foreach ($errors as $err): ?>
      <div class="flash flash-error"><?= e($err) ?></div>
    <?php endforeach; ?>

    <form method="post" class="grid-form">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <?php if (!$env): ?>
      <h2 class="wide">Library</h2>
      <label>Name <input name="site_name" value="<?= e($in['site_name']) ?>"></label>
      <label>Time zone <input name="timezone" value="<?= e($in['timezone']) ?>" list="tzlist">
        <datalist id="tzlist"><?php foreach (timezone_identifiers_list() as $tz): ?><option value="<?= e($tz) ?>"><?php endforeach; ?></datalist>
      </label>

      <h2 class="wide">Database</h2>
      <div class="wide row">
        <label class="check"><input type="radio" name="driver" value="mysql" <?= $in['driver'] === 'mysql' ? 'checked' : '' ?> <?= extension_loaded('pdo_mysql') ? '' : 'disabled' ?>> MySQL / MariaDB (recommended on DirectAdmin)</label>
        <label class="check"><input type="radio" name="driver" value="sqlite" <?= $in['driver'] === 'sqlite' ? 'checked' : '' ?> <?= extension_loaded('pdo_sqlite') ? '' : 'disabled' ?>> SQLite (a single file, no database server)</label>
      </div>
      <label>Host <input name="db_host" value="<?= e($in['db_host']) ?>"></label>
      <label>Port <input name="db_port" value="<?= e($in['db_port']) ?>" inputmode="numeric"></label>
      <label>Database name <input name="db_name" value="<?= e($in['db_name']) ?>" placeholder="e.g. myuser_books"></label>
      <label>Database user <input name="db_user" value="<?= e($in['db_user']) ?>" placeholder="e.g. myuser_books"></label>
      <label class="wide">Database password <input name="db_pass" type="password" autocomplete="off"></label>
      <p class="muted small wide">With SQLite the four database fields are ignored. The file is kept in <code>data/</code>.</p>
      <?php else: ?>
      <p class="muted wide">Running in Docker: the database is already set up from <code>docker-compose.yml</code>. Just choose your login.</p>
      <?php endif; ?>

      <h2 class="wide">Your login</h2>
      <label>Username <input name="username" required value="<?= e($in['username']) ?>" autocomplete="username"></label>
      <span></span>
      <label>Password <input name="password" type="password" required minlength="8" autocomplete="new-password"></label>
      <label>Password again <input name="password2" type="password" required minlength="8" autocomplete="new-password"></label>
      <div class="actions wide"><button type="submit" class="btn primary">Install</button></div>
    </form>
  </section>
<?php endif; ?>
</main>
</body>
</html>
