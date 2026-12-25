<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';

// Only allow redirects to a page of this app after login.
$next = (string)($_GET['next'] ?? $_POST['next'] ?? '');
$nextFile = basename((string)parse_url($next, PHP_URL_PATH));
$nextQuery = (string)parse_url($next, PHP_URL_QUERY);
if (!preg_match('/^[a-z0-9_-]+\.php$/i', $nextFile) || in_array($nextFile, ['login.php', 'logout.php', 'api.php'], true)) {
    $nextFile = 'index.php';
    $nextQuery = '';
}
$next = $nextFile . ($nextQuery !== '' ? '?' . $nextQuery : '');

if (current_user()) {
    redirect($next);
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $st = db()->prepare('SELECT * FROM users WHERE username = ?');
    $st->execute([$username]);
    $u = $st->fetch();
    if ($u && password_verify($password, $u['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => (int)$u['id'], 'username' => $u['username']];
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
        }
        redirect($next);
    }
    sleep(1); // slow down password guessing
    $error = 'Wrong username or password.';
}

page_header('Log in');
?>
<section class="panel narrow">
  <h1>Log in</h1>
  <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">
    <label>Username <input name="username" required autocomplete="username" autofocus></label>
    <label>Password <input name="password" type="password" required autocomplete="current-password"></label>
    <button type="submit" class="btn primary">Log in</button>
  </form>
</section>
<?php page_footer(); ?>
