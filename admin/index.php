<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';

if (current_admin() !== null) {
    header('Location: dashboard.php');
    exit;
}

$db   = db();
$has  = (int) $db->query('SELECT COUNT(*) FROM admin_users')->fetchColumn() > 0;
$err  = null;
$ok   = null;

if (is_post()) {
    csrf_check();
    $username = trim($_POST['username'] ?? '');
    $password = (string) ($_POST['password'] ?? '');

    if (!$has) {
        /* First run: create the initial admin account. */
        $name    = trim($_POST['name'] ?? '');
        $email   = trim($_POST['email'] ?? '');
        $confirm = (string) ($_POST['password2'] ?? '');
        if ($name === '' || $username === '' || $email === '' || $password === '') {
            $err = 'All fields are required.';
        } elseif (strlen($password) < 8) {
            $err = 'Password must be at least 8 characters.';
        } elseif ($password !== $confirm) {
            $err = 'Passwords do not match.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err = 'Please enter a valid email address.';
        } else {
            try {
                $st = $db->prepare('INSERT INTO admin_users (name, username, email, password_hash) VALUES (?, ?, ?, ?)');
                $st->execute([$name, $username, $email, password_hash($password, PASSWORD_DEFAULT)]);
            } catch (Throwable $t) {
                $err = 'Could not create account: ' . (strpos($t->getMessage(), 'Duplicate') !== false ? 'username already exists.' : 'database error.');
            }
            if ($err === null) {
                $ok = 'Admin account created. You can now sign in.';
                $has = true;
            }
        }
    }

    if ($has && $err === null) {
        $st = $db->prepare('SELECT * FROM admin_users WHERE username = ?');
        $st->execute([$username]);
        $row = $st->fetch();
        if ($row && password_verify($password, $row['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin'] = ['id' => (int) $row['id'], 'name' => $row['name'], 'username' => $row['username']];
            $db->prepare('UPDATE admin_users SET last_login = NOW() WHERE id = ?')->execute([(int) $row['id']]);
            header('Location: dashboard.php');
            exit;
        }
        $err = 'Invalid username or password.';
    }
}

$mode = !$has ? 'setup' : 'login';
echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
echo '<title>' . ($mode === 'setup' ? 'Create Admin Account' : 'Admin Sign In') . ' · TruckPaper Admin</title>';
echo '<style>' . admin_css() . '</style></head><body>';
echo '<header class="topbar"><div class="wrap frow"><a class="brand" href="/admin/">TruckPaper <span>Admin</span></a>'
    . '<div class="spacer"></div><a class="golink" href="/" target="_blank">View site ↗</a></div></header>';
echo '<div class="authcard">';
if ($mode === 'setup') {
    echo '<h1>Create admin account</h1><p class="sub">First run — set up the person who will manage listings.</p>';
} else {
    echo '<h1>Admin sign in</h1><p class="sub">Restricted area for site administrators.</p>';
}
if ($err)  echo '<p class="errline">' . e($err) . '</p>';
if ($ok)   echo '<p class="okline">' . e($ok) . '</p>';

echo '<form method="post" action="' . e($_SERVER['REQUEST_URI']) . '">' . csrf_field();
if ($mode === 'setup') {
    echo '<div class="field"><label>Full name</label><input type="text" name="name" value="' . e($_POST['name'] ?? '') . '" required autofocus></div>';
    echo '<div class="field"><label>Email</label><input type="email" name="email" value="' . e($_POST['email'] ?? '') . '" required></div>';
}
echo '<div class="field"><label>Username</label><input type="text" name="username" value="' . e($_POST['username'] ?? '') . '" required' . ($mode === 'login' ? ' autofocus' : '') . '></div>';
echo '<div class="field"><label>Password</label><input type="password" name="password" required></div>';
if ($mode === 'setup') {
    echo '<div class="field"><label>Confirm password</label><input type="password" name="password2" required></div>';
}
echo '<button class="btn" type="submit">' . ($mode === 'setup' ? 'Create account' : 'Sign in') . '</button>';
echo '</form>';
echo '</div></body></html>';