<?php
/**
 * Set a new password for an account, from the server's command line.
 *
 *   php database/set-password.php admin@medi-o.lk
 *
 * It asks for the new password twice (typing is hidden where the terminal
 * allows it). Use this to replace the published demo passwords on a live site.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/config.php';

$email = strtolower(trim($argv[1] ?? ''));
if ($email === '') exit("Usage: php database/set-password.php <email>\n");
$user = q_one('SELECT id, name, role FROM users WHERE email = ?', [$email]);
if (!$user) exit("No account with the email $email\n");

function ask_hidden(string $prompt): string
{
    echo $prompt;
    $hide = DIRECTORY_SEPARATOR === '/' && @shell_exec('stty -g 2>/dev/null');
    if ($hide) shell_exec('stty -echo');
    $line = rtrim((string)fgets(STDIN), "\r\n");
    if ($hide) { shell_exec('stty echo'); echo "\n"; }
    return $line;
}

$p1 = ask_hidden("New password for {$user['name']} ({$user['role']}): ");
if (strlen($p1) < 8) exit("Too short - use at least 8 characters. Nothing changed.\n");
if (in_array($p1, ['Admin@123', 'Pharma@123', 'Demo@123'], true)) exit("That is one of the published demo passwords. Nothing changed.\n");
$p2 = ask_hidden('Type it again: ');
if ($p1 !== $p2) exit("The two entries do not match. Nothing changed.\n");

q('UPDATE users SET password_hash = ?, reset_token = NULL, reset_expires = NULL WHERE id = ?',
    [password_hash($p1, PASSWORD_BCRYPT), $user['id']]);
q('DELETE FROM login_attempts WHERE ident_hash = ?', [hash('sha256', $email)]);
echo "Password updated for $email.\n";
