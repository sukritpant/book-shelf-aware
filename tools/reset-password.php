<?php
/**
 * Set a new login password from the command line.
 *   Docker:   docker compose exec app php tools/reset-password.php
 *   Server:   php tools/reset-password.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/inc/functions.php';

$configFile = dirname(__DIR__) . '/config.php';
$config = is_file($configFile) ? require $configFile : env_config();
if (!$config) {
    fwrite(STDERR, "No config.php and no BOOKLIB_ environment variables found.\n");
    exit(1);
}
$pdo = make_pdo($config['db']);
$users = $pdo->query('SELECT id, username FROM users ORDER BY id')->fetchAll();
if (!$users) {
    fwrite(STDERR, "No login exists yet. Open install.php in your browser to create one.\n");
    exit(1);
}
$u = $users[0];
echo "Login: {$u['username']}\n";
echo 'New username (Enter keeps "' . $u['username'] . '"): ';
$name = trim((string)fgets(STDIN));
echo 'New password (at least 8 characters, shown as you type): ';
$pass = trim((string)fgets(STDIN));
if (strlen($pass) < 8) {
    fwrite(STDERR, "Too short, nothing changed.\n");
    exit(1);
}
$pdo->prepare('UPDATE users SET username = ?, password_hash = ? WHERE id = ?')
    ->execute([$name !== '' ? $name : $u['username'], password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
echo "Done. Log in with the new password.\n";
