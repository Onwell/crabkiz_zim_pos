<?php
// admin/users.php — User management: list, create, edit roles, activate/deactivate users.
declare(strict_types=1);
require __DIR__ . '/admin_guard.php';

$isSuperAdmin = strtolower(str_replace([' ', '-'], '_', trim((string)($_SESSION['user']['role'] ?? '')))) === 'super_admin';

$logoutNotice = $_SESSION['logout_notice'] ?? null;
unset($_SESSION['logout_notice']);

$user      = $_SESSION['user'];
$userName  = $user['full_name'] ?? 'Admin';
$initials  = strtoupper(
    substr($userName, 0, 1).
    (strpos(trim($userName), ' ') !== false
        ? substr(strrchr(trim($userName), ' '), 1, 1)
        : '')
);

function crabkidz_db(): PDO
{
    static $conn = null;
    if ($conn instanceof PDO) return $conn;
    require __DIR__ . '/../db.php';
    $conn = $pdo;
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    // Ensure schema & backfill legacy/unassigned values once
    try {
        $cols = $conn->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('created_by', $cols, true)) {
            $conn->exec("ALTER TABLE users ADD COLUMN created_by INT NULL DEFAULT NULL");
        }
        if (!in_array('role', $cols, true)) {
            $conn->exec("ALTER TABLE users ADD COLUMN role VARCHAR(32) NOT NULL DEFAULT 'cashier'");
        }

        // Normalize blank/unassigned roles to 'cashier'
        $conn->exec("
            UPDATE users
               SET role = 'cashier'
             WHERE role IS NULL
                OR TRIM(role) = ''
                OR LOWER(REPLACE(REPLACE(TRIM(role), ' ', '_'), '-', '_')) NOT IN ('cashier', 'admin', 'super_admin')
        ");

        // Find a valid fallback creator (current session user if valid, else earliest admin/user)
        $sessionUid = (int)($_SESSION['user']['id'] ?? 0);
        $fallbackId = null;
        if ($sessionUid > 0) {
            $chkMe = $conn->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
            $chkMe->execute([$sessionUid]);
            $foundMe = $chkMe->fetchColumn();
            if ($foundMe !== false) {
                $fallbackId = (int)$foundMe;
            }
        }
        if ($fallbackId === null) {
            $firstUser = $conn->query("
                SELECT id FROM users
                 ORDER BY CASE LOWER(role)
                    WHEN 'super_admin' THEN 1
                    WHEN 'admin' THEN 2
                    ELSE 3
                  END, id ASC
                 LIMIT 1
            ")->fetchColumn();
            if ($firstUser !== false) {
                $fallbackId = (int)$firstUser;
            }
        }

        if ($fallbackId !== null) {
            $fixCreator = $conn->prepare("
                UPDATE users u
                   LEFT JOIN users c ON c.id = u.created_by
                   SET u.created_by = ?
                 WHERE u.created_by IS NULL
                    OR u.created_by = 0
                    OR c.id IS NULL
            ");
            $fixCreator->execute([$fallbackId]);
        }
    } catch (Throwable $e) {
        error_log('Users schema/backfill check failed: ' . $e->getMessage());
    }

    return $conn;
}

require_once __DIR__ . '/../log_activity.php';

function esc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid request.']);
        exit;
    }
    $action = $in['action'] ?? '';
    $pdo    = crabkidz_db();
    $me     = (int)($_SESSION['user']['id'] ?? 0);

    if ($action === 'create_user') {
        $name  = trim((string)($in['full_name'] ?? ''));
        $email = trim((string)($in['email'] ?? ''));
        $pass  = (string)($in['password'] ?? '');
        $role  = trim((string)($in['role'] ?? 'cashier'));

        if ($name === '' || $email === '' || $pass === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Full name, email and password are required.']);
            exit;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Enter a valid email address.']);
            exit;
        }
        if (strlen($pass) < 6) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Password needs at least 6 characters.']);
            exit;
        }
        $allowed = ['cashier', 'admin', 'super_admin'];
        if (!in_array($role, $allowed, true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid role.']);
            exit;
        }
        if (!$isSuperAdmin && $role === 'super_admin') {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Only a Super Admin can create a Super Admin account.']);
            exit;
        }

        $chk = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1');
        $chk->execute([$email]);
        if ($chk->fetch()) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'An account with that email already exists.']);
            exit;
        }

        $hash = password_hash($pass, PASSWORD_DEFAULT);
        $ins  = $pdo->prepare('INSERT INTO users (full_name, email, password, role, is_active, created_by) VALUES (?, ?, ?, ?, 1, ?)');
        try {
            $ins->execute([$name, $email, $hash, $role, $me]);
            $newId = (int)$pdo->lastInsertId();
            log_activity($pdo, $user, 'Created user', "Created account #{$newId} ({$name}) as {$role}.");
            echo json_encode(['ok' => true, 'id' => $newId]);
        } catch (Throwable $e) {
            error_log('Create user failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Could not create the account. Please try again.']);
        }
        exit;
    }

    // ---- Update a user's role ----
    if ($action === 'update_role') {
        $uid = isset($in['user_id']) && is_numeric($in['user_id']) ? (int)$in['user_id'] : 0;
        $role = trim((string)($in['role'] ?? ''));
        if ($uid < 1 || !in_array($role, ['cashier', 'admin', 'super_admin'], true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid request.']);
            exit;
        }
        if ($uid === $me) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'You cannot change your own role.']);
            exit;
        }
        if (!$isSuperAdmin && $role === 'super_admin') {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Only a Super Admin can assign the Super Admin role.']);
            exit;
        }
        if ($role !== 'super_admin') {
            $cnt = $pdo->query('SELECT COUNT(*) FROM users WHERE LOWER(role) = LOWER("super_admin") AND is_active = 1')->fetchColumn();
            $target = $pdo->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
            $target->execute([$uid]);
            $t = $target->fetch();
            if ($t && strtolower((string)$t['role']) === 'super_admin' && (int)$cnt <= 1) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Cannot demote the last active Super Admin.']);
                exit;
            }
        }
        try {
            $upd = $pdo->prepare('UPDATE users SET role = ? WHERE id = ?');
            $upd->execute([$role, $uid]);
            $nm = $pdo->prepare('SELECT full_name FROM users WHERE id = ? LIMIT 1');
            $nm->execute([$uid]);
            $tName = (string)($nm->fetchColumn() ?? 'User');
            log_activity($pdo, $user, 'Changed user role', "Set {$tName} (#{$uid}) to {$role}.");
            echo json_encode(['ok' => true]);
        } catch (Throwable $e) {
            error_log('Update role failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Could not update the role. Please try again.']);
        }
        exit;
    }

    // ---- Toggle active status ----
    if ($action === 'toggle_active') {
        $uid = isset($in['user_id']) && is_numeric($in['user_id']) ? (int)$in['user_id'] : 0;
        if ($uid < 1) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid request.']);
            exit;
        }
        if ($uid === $me) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'You cannot deactivate your own account.']);
            exit;
        }
        $cur = $pdo->prepare('SELECT is_active, full_name, role FROM users WHERE id = ? LIMIT 1');
        $cur->execute([$uid]);
        $row = $cur->fetch();
        if (!$row) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'User not found.']);
            exit;
        }
        $newActive = ((int)$row['is_active'] === 1) ? 0 : 1;
        try {
            $upd = $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?');
            $upd->execute([$newActive, $uid]);
            $verb = $newActive === 1 ? 'activated' : 'deactivated';
            log_activity($pdo, $user, "User {$verb}", "{$verb} account #{$uid} ({$row['full_name']}).");
            echo json_encode(['ok' => true, 'is_active' => $newActive]);
        } catch (Throwable $e) {
            error_log('Toggle active failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Could not update the account status. Please try again.']);
        }
        exit;
    }

    // ---- Delete a user ----
    if ($action === 'delete_user') {
        $uid = isset($in['user_id']) && is_numeric($in['user_id']) ? (int)$in['user_id'] : 0;
        if ($uid < 1) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid request.']);
            exit;
        }
        if ($uid === $me) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'You cannot delete your own account.']);
            exit;
        }
        $cur = $pdo->prepare('SELECT full_name, role FROM users WHERE id = ? LIMIT 1');
        $cur->execute([$uid]);
        $row = $cur->fetch();
        if (!$row) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'User not found.']);
            exit;
        }
        try {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
            log_activity($pdo, $user, 'Deleted user', "Deleted account #{$uid} ({$row['full_name']}).");
            echo json_encode(['ok' => true]);
        } catch (Throwable $e) {
            error_log('Delete user failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Could not delete the account. Please try again.']);
        }
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
    exit;
}

/* ---------- Load users list ---------- */
$users  = [];
$error  = '';
$search = trim((string)($_GET['q'] ?? ''));
try {
    $pdo = crabkidz_db();
    $where  = '';
    $params = [];
    if ($search !== '') {
        $where  = 'WHERE u.full_name LIKE ? OR u.email LIKE ? OR u.role LIKE ?';
        $like   = '%' . $search . '%';
        $params = [$like, $like, $like];
    }
    $stmt = $pdo->prepare(
        "SELECT u.id, u.full_name, u.email, u.role, u.is_active, u.created_at,
                u.created_by, creator.full_name AS created_by_name
           FROM users u
           LEFT JOIN users creator ON creator.id = u.created_by
           $where
          ORDER BY u.is_active DESC, u.role, u.full_name"
    );
    $stmt->execute($params);
    $users = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('Users list read failed: ' . $e->getMessage());
    $error = 'Could not load the user list.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<link rel="icon" type="image/png" href="../assets/favicon.png">
<title>Crab Kidz Market ZW | Users</title>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:wght@500;700;800&family=Figtree:wght@400;500;600&display=swap" rel="stylesheet">
<style>
:root{--orange:#F26B0F;--strong:#C74A00;--tint:#FFE8D4;--bg:#F6F3F0;--surface:#fff;--ink:#241A13;--muted:#6F6259;--line:#E8E1DB;--good:#1F7A4D;--goodbg:#DDF3E6;--bad:#B3261E;--badbg:#FBE0DD;
--display:'Bricolage Grotesque','Trebuchet MS',system-ui,sans-serif;--body:'Figtree',system-ui,-apple-system,'Segoe UI',sans-serif;
box-sizing:border-box;padding-top:env(safe-area-inset-top,0px);padding-bottom:env(safe-area-inset-bottom,0px)}
*,*::before,*::after{box-sizing:inherit}
html{scroll-padding-top:env(safe-area-inset-top,0px)}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 var(--body)}
h1,h2,h3{font-family:var(--display);margin:0;letter-spacing:-.01em}
button,input,select{font:inherit;color:inherit}button{cursor:pointer}
:focus-visible{outline:3px solid var(--orange);outline-offset:2px}
.app{display:grid;grid-template-columns:232px 1fr;min-height:100vh}
.side{background:var(--orange);color:#1E0F03;padding:22px 16px;display:flex;flex-direction:column;gap:26px;position:sticky;top:0;height:100vh}
.brand{display:flex;align-items:center;gap:10px;font:800 24px var(--display)}
.brand svg{width:34px;height:34px}
nav{display:flex;flex-direction:column;gap:4px}
nav a{display:flex;align-items:center;gap:10px;padding:10px 12px;border-radius:10px;color:#1E0F03;text-decoration:none;font-weight:600}
nav a:hover{background:rgba(255,255,255,.25)}
nav a[aria-current=page]{background:#1E0F03;color:#FFE8D4}
nav svg{width:20px;height:20px;flex:none}
.who{margin-top:auto;font-size:14px;display:flex;gap:10px;align-items:center}
.avatar{width:38px;height:38px;border-radius:50%;background:#1E0F03;color:#FFE8D4;display:grid;place-items:center;font-weight:700}
.signout{margin-top:10px;display:inline-flex;align-items:center;gap:8px;padding:9px 14px;border-radius:10px;font:600 13.5px/1 var(--body);color:#FFE8D4;background:rgba(30,15,3,.85);border:1.5px solid rgba(30,15,3,.85);cursor:pointer;transition:background .15s ease,color .15s ease,transform .05s ease;}
.signout:hover{background:#1E0F03;border-color:#1E0F03;color:#FFF2E3}
.signout:active{transform:translateY(1px)}
.signout svg{flex:none}
main{padding:28px clamp(16px,3vw,40px) 48px;min-width:0}
.top{display:flex;flex-wrap:wrap;gap:14px;justify-content:space-between;align-items:flex-end;margin-bottom:22px}
.top h1{font-size:clamp(26px,4vw,36px);font-weight:800}
.top p{margin:4px 0 0;color:var(--muted)}
.btn{border:1px solid var(--line);background:var(--surface);padding:10px 16px;border-radius:10px;font-weight:600;text-decoration:none;display:inline-flex;align-items:center;gap:8px;color:var(--ink)}
.btn.primary{background:var(--strong);border-color:var(--strong);color:#fff}
.btn.primary:hover{filter:brightness(1.1)}
.btn:disabled{opacity:.45;cursor:not-allowed}
.btn.sm{padding:6px 10px;font-size:13px;border-radius:8px}
.card{background:var(--surface);border:1px solid var(--line);border-radius:14px;padding:20px;min-width:0;margin-bottom:18px}
.card h2{font-size:19px;font-weight:700}
.sub{color:var(--muted);font-size:14px;margin:2px 0 16px}
.tools{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}
.tools input{border:1px solid var(--line);background:var(--surface);border-radius:10px;padding:9px 12px;min-width:0;flex:1;min-width:160px}
.tw{overflow-x:auto}
table{width:100%;border-collapse:collapse;min-width:560px}
th{text-align:left;font-weight:600;color:var(--muted);font-size:14px;padding:8px 10px;border-bottom:1px solid var(--line)}
td{padding:11px 10px;border-bottom:1px solid var(--line);font-variant-numeric:tabular-nums;vertical-align:top}
tr:last-child td{border-bottom:0}
.r{text-align:right}
.pill{display:inline-block;padding:3px 10px;border-radius:999px;font-size:13px;font-weight:600;background:var(--goodbg);color:var(--good);white-space:nowrap}
.pill.low{background:var(--tint);color:var(--strong)}
.pill.out{background:var(--badbg);color:var(--bad)}
.pill.info{background:#E3EEFB;color:#1F5FA8}
.pill.warn{background:#FBE9D6;color:#8A4B12}
.empty{text-align:center;padding:32px 16px;color:var(--muted)}
.empty svg{width:48px;height:48px;color:var(--line);margin-bottom:10px}
.mono{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13px;color:var(--muted);white-space:nowrap}
.toast{position:fixed;left:50%;bottom:calc(20px + env(safe-area-inset-bottom,0px));transform:translateX(-50%);background:#1E0F03;color:#FFE8D4;padding:12px 18px;border-radius:12px;font-weight:600;opacity:0;pointer-events:none;transition:opacity .2s;z-index:20;max-width:90vw}
.toast.on{opacity:1}
@media(max-width:980px){.app{grid-template-columns:1fr}}
@media(max-width:760px){
  html,body{width:100%;max-width:100%;overflow-x:hidden}
  .app{display:block;width:100%;min-height:100vh}
  .side{position:sticky;top:0;height:auto;width:100%;display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:8px;padding:10px 12px;overflow:visible;z-index:10}
  .brand{font-size:21px;gap:8px;min-width:0}
  .brand span{display:inline}
  .brand svg{width:30px;height:30px;flex:none}
  nav{grid-column:1/-1;grid-row:2;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));align-items:stretch;gap:6px;width:100%;min-width:0;overflow:visible;padding:4px 0 2px}
  nav a{display:flex;min-width:0;justify-content:center;align-items:center;gap:6px;padding:8px 5px;font-size:12px;white-space:nowrap;border-radius:8px;background:rgba(255,255,255,.14)}
  nav a span{display:inline;overflow:hidden;text-overflow:ellipsis}
  nav svg{width:16px;height:16px;flex:none}
  .who{display:none}
  .signout{grid-column:2;grid-row:1;display:inline-flex;align-items:center;gap:7px;margin:0;padding:9px 11px;white-space:nowrap}
  .signout span{display:inline}
  main{width:100%;min-width:0;padding:20px 14px 36px}
  .top{align-items:flex-start;gap:12px}
  .top>div{min-width:0;flex:1}
  .top h1{font-size:clamp(24px,6vw,32px);overflow-wrap:anywhere}
  .card{padding:16px;min-width:0}
  .tools{width:100%;min-width:0}
  .tools input[type=search]{flex:1 1 100%;min-width:0;width:100%}
  .tw{width:100%;max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
  .tw table{min-width:560px}
  .toast{width:max-content;max-width:calc(100vw - 28px);text-align:center}
}
@media(max-width:420px){
  main{padding:16px 10px 30px}
  .side{padding:9px 10px}
  .brand{font-size:19px}
  .signout{padding:8px 9px;font-size:12px}
  nav{grid-template-columns:repeat(4,minmax(0,1fr));gap:5px}
  nav a{padding:7px 3px;font-size:11px;gap:4px}
  .card{padding:13px}
}
@media(prefers-reduced-motion:reduce){.toast{transition:none}}
/* Centred confirmation modal */
.confirm-overlay{position:fixed;inset:0;background:rgba(0,0,0,.45);display:none;align-items:center;justify-content:center;z-index:100;backdrop-filter:blur(2px)}
.confirm-modal{background:var(--surface);border:1px solid var(--line);border-radius:14px;padding:24px 28px;max-width:400px;width:90%;text-align:center;box-shadow:0 20px 40px rgba(0,0,0,.25);animation:confirmPop .2s ease}
@keyframes confirmPop{from{opacity:0;transform:scale(.95)}to{opacity:1;transform:scale(1)}}
.confirm-modal h2{font-size:20px;margin:0 0 10px;letter-spacing:-.01em}
.confirm-modal p{color:var(--muted);font-size:15px;margin:0 0 20px}
.confirm-actions{display:flex;gap:10px;justify-content:center}
.confirm-actions button{flex:1;padding:10px 16px;border-radius:10px;font-weight:600;border:1px solid var(--line);background:var(--surface);cursor:pointer}
.confirm-actions button.cancel{color:var(--ink)}
.confirm-actions button.confirm{background:var(--bad);border-color:var(--bad);color:#fff}
.confirm-actions button.confirm:hover{filter:brightness(1.1)}

/* Add-user modal */
.user-modal{position:fixed;inset:0;background:rgba(0,0,0,.45);display:none;align-items:center;justify-content:center;z-index:100;backdrop-filter:blur(2px);padding:16px}
.user-modal.on{display:flex}
.uaper{background:var(--surface);border:1px solid var(--line);border-radius:14px;padding:24px 28px;max-width:440px;width:100%;box-shadow:0 20px 40px rgba(0,0,0,.25);animation:confirmPop .2s ease}
.uaper h3{font-size:20px;margin:0 0 6px}
.uaper .sub{margin:0 0 18px}
.form-stack{display:flex;flex-direction:column;gap:12px}
.form-stack label{display:flex;flex-direction:column;gap:5px;font-size:13.5px;font-weight:600;color:var(--ink)}
.form-stack input,.form-stack select{border:1px solid var(--line);background:var(--surface);border-radius:10px;padding:9px 12px;font-size:15px;font-weight:400}
.form-stack input:focus,.form-stack select:focus{outline:2px solid var(--orange);outline-offset:0;border-color:var(--orange)}
.form-stack .actions{display:flex;gap:10px;justify-content:flex-end;margin-top:6px}
.neg{color:var(--bad);font-weight:600}
</style>
</head>
<body>
<div class="app">
<aside class="side">
  <div class="brand"><svg viewBox="0 0 40 40" fill="none" aria-hidden="true"><circle cx="20" cy="24" r="11" fill="#1E0F03"/><path d="M9 17C5 15 4 9 8 6c1 4 4 5 6 6M31 17c4-2 5-8 1-11-1 4-4 5-6 6" stroke="#1E0F03" stroke-width="3" stroke-linecap="round"/><circle cx="16" cy="22" r="2" fill="#F26B0F"/><circle cx="24" cy="22" r="2" fill="#F26B0F"/></svg><span>crabkidz</span></div>

  <nav id="nav" aria-label="Main">
    <a href="index.php#dashboard"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/></svg><span>Sales monitor</span></a>
    <a href="index.php#sales"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 6h15l-2 9H8L6 3H3M9 20h.01M18 20h.01"/></svg><span>Sales</span></a>
    <a href="index.php#receipts"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 3h14v18l-3-2-2 2-2-2-2 2-3 2zM9 8h6M9 12h6"/></svg><span>Receipts</span></a>
    <a href="index.php#upload"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4M7 9l5-5 5 5M4 20h16"/></svg><span>Upload stock</span></a>
    <a href="index.php#stocktake"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 4h6v3H9zM6 5H5v16h14V5h-1M9 14l2 2 4-4"/></svg><span>Stock take</span></a>
    <a href="index.php#notifications"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 0 1-3.46 0"/></svg><span>Notifications</span></a>
    <a href="index.php#backup"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-3-6.7M21 3v6h-6"/></svg><span>Backup</span></a>
    <a href="activity.php"<?php echo basename($_SERVER['PHP_SELF'] ?? '') === 'activity.php' ? ' aria-current="page"' : ''; ?>><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12h4l3-8 4 16 3-8h4"/></svg><span>Activity</span></a>
    <a href="users.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="5" r="2"/><path d="M12 17a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM7 22h10a2 2 0 0 0 2-2v-4H5v4a2 2 0 0 0 2 2z"/></svg><span>Users</span></a>
  </nav>

  <div class="who">
    <div class="avatar"><?= esc($initials ?: 'AM') ?></div>
    <div><b><?= esc($userName) ?></b><br><?= esc(ucfirst((string)($_SESSION['user']['role'] ?? 'Admin'))) ?></div>
  </div>
  <button type="button" class="signout" id="signoutBtn">
    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
    <span>Sign out</span>
  </button>
</aside>
<main>
  <div class="top">
    <div>
      <h1>Users</h1>
      <p>Manage store accounts, roles and access.</p>
    </div>
    <form method="get" action="users.php" style="display:flex;gap:10px;flex-wrap:wrap">
      <input type="search" name="q" value="<?= esc($search) ?>" placeholder="Search by name, email or role" aria-label="Search users" style="border:1px solid var(--line);background:var(--surface);border-radius:10px;padding:9px 12px;min-width:240px">
      <button class="btn primary" type="submit">Search</button>
      <?php if ($search !== ''): ?>
        <a class="btn" href="users.php">Clear</a>
      <?php endif; ?>
    </form>
  </div>

  <?php if ($error): ?>
    <div style="background:var(--badbg);color:var(--bad);border:1px solid var(--bad);border-radius:10px;padding:14px 16px;margin-bottom:16px;font-weight:600;font-size:14.5px"><?= esc($error) ?></div>
  <?php endif; ?>

  <?php if ($logoutNotice): ?>
    <div style="background:var(--badbg);color:var(--bad);border:1px solid var(--bad);border-radius:10px;padding:14px 16px;margin-bottom:16px;font-weight:600;font-size:14.5px">⚠ <?= esc($logoutNotice) ?></div>
  <?php endif; ?>

  <div class="card">
    <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:16px">
      <div style="flex:1;min-width:220px">
        <h2 style="margin:0 0 4px;font-size:18px">Add new user</h2>
        <p class="sub" style="margin:0">Create a store account and assign a role.</p>
      </div>
      <button type="button" class="btn primary" id="openAddUser" style="flex-shrink:0">+ Add user</button>
    </div>

    <div class="tw">
      <table>
        <thead>
          <tr>
            <th style="width:70px" class="r">#</th>
            <th style="width:190px">Name</th>
            <th style="width:220px">Email</th>
            <th style="width:130px">Role</th>
            <th style="width:100px">Status</th>
            <th style="width:190px">Created</th>
            <th style="width:190px">Created by</th>
            <th style="width:210px">Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php if (!$users): ?>
          <tr>
            <td colspan="8">
              <div class="empty">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="5" r="2"/><path d="M12 17a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM7 22h10a2 2 0 0 0 2-2v-4H5v4a2 2 0 0 0 2 2z"/></svg>
                <div><?= $search !== '' ? 'No users match your search.' : 'No users have been added yet.' ?></div>
              </div>
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($users as $u): ?>
            <?php
            $uid     = (int)$u['id'];
            $uName   = esc((string)$u['full_name']);
            $uEmail  = esc((string)$u['email']);
            $rawRole = strtolower(str_replace([' ', '-'], '_', trim((string)($u['role'] ?? ''))));
            $uKey    = in_array($rawRole, ['cashier', 'admin', 'super_admin'], true) ? $rawRole : 'cashier';
            $uRole   = ucwords(str_replace('_', ' ', $uKey));
            $isMe    = $uid === (int)($_SESSION['user']['id'] ?? 0);
            $isActive= (int)$u['is_active'] === 1;
            $rolePill = $uKey === 'super_admin' ? 'pill info' : ($uKey === 'admin' ? 'pill warn' : 'pill');
            $statusPill = $isActive ? 'pill' : 'pill out';
            $statusText = $isActive ? 'Active' : 'Inactive';
            $creatorLabel = trim((string)($u['created_by_name'] ?? ''));
            if ($creatorLabel === '') {
                $creatorLabel = $userName !== '' ? $userName : 'Admin';
            }
            ?>
            <tr>
              <td class="r mono"><?= $uid ?></td>
              <td><?= $uName ?></td>
              <td class="mono"><?= $uEmail ?></td>
              <td><span class="<?= $rolePill ?>"><?= esc($uRole) ?></span></td>
              <td><span class="<?= $statusPill ?>"><?= $statusText ?></span></td>
              <td><span class="mono"><?= !empty($u['created_at']) ? esc(date('d M Y, H:i', strtotime((string)$u['created_at']))) : '—' ?></span></td>
              <td><?= esc($creatorLabel) ?></td>
              <td>
                <div style="display:flex;gap:6px;flex-wrap:wrap">
                  <?php if (!$isMe): ?>
                    <button type="button" class="btn sm js-edit-role" data-id="<?= $uid ?>" data-name="<?= esc((string)$u['full_name']) ?>" data-role="<?= esc($uKey) ?>" title="Edit role">Role</button>
                    <button type="button" class="btn sm js-toggle-active" data-id="<?= $uid ?>" data-active="<?= $isActive ? '1' : '0' ?>" title="<?= $isActive ? 'Deactivate' : 'Activate' ?>"><?= $isActive ? 'Deactivate' : 'Activate' ?></button>
                    <button type="button" class="btn sm js-delete-user" data-id="<?= $uid ?>" data-name="<?= esc((string)$u['full_name']) ?>" style="color:var(--bad)" title="Delete">Delete</button>
                  <?php else: ?>
                    <span class="sub" style="font-size:12px">You</span>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</main>
</div>

<div class="toast" id="toast" role="status"></div>

<div class="confirm-overlay" id="confirmOverlay" aria-modal="true" role="dialog" aria-labelledby="confirmTitle">
  <div class="confirm-modal">
    <h2 id="confirmTitle">Confirm action</h2>
    <p id="confirmMsg">Are you sure?</p>
    <div class="confirm-actions">
      <button type="button" id="confirmCancel" class="cancel">Cancel</button>
      <button type="button" id="confirmYes" class="confirm">Confirm</button>
    </div>
  </div>
</div>

<div class="user-modal" id="addUserModal" role="dialog" aria-modal="true" aria-labelledby="addUserTitle">
  <div class="uaper">
    <h3 id="addUserTitle">Add new user</h3>
    <p class="sub">Fill in the details to create a new store account.</p>
    <form id="addUserForm" class="form-stack" novalidate>
      <label>Full name<input type="text" name="full_name" required autocomplete="name"></label>
      <label>Email<input type="email" name="email" required autocomplete="email"></label>
      <label>Password<input type="password" name="password" required minlength="6" autocomplete="new-password"></label>
      <label>Role<select name="role">
        <option value="cashier">Cashier</option>
        <option value="admin">Admin</option>
        <?php if ($isSuperAdmin): ?><option value="super_admin">Super Admin</option><?php endif; ?>
      </select></label>
      <p id="addUserErr" class="neg" role="alert" style="margin:2px 0;font-size:13px"></p>
      <div class="actions">
        <button type="button" class="btn" id="addUserCancel">Cancel</button>
        <button class="btn primary" type="submit">Create account</button>
      </div>
    </form>
  </div>
</div>

<div class="user-modal" id="roleModal" role="dialog" aria-modal="true" aria-labelledby="roleModalTitle">
  <div class="uaper">
    <h3 id="roleModalTitle">Update user role</h3>
    <p class="sub" id="roleModalUser">Select the access level for this account.</p>
    <form id="roleForm" class="form-stack">
      <input type="hidden" name="user_id" id="roleUserId">
      <label>Role<select name="role" id="roleSelect" required>
        <option value="cashier">Cashier</option>
        <option value="admin">Admin</option>
        <?php if ($isSuperAdmin): ?><option value="super_admin">Super Admin</option><?php endif; ?>
      </select></label>
      <p id="roleErr" class="neg" role="alert" style="margin:2px 0;font-size:13px"></p>
      <div class="actions">
        <button type="button" class="btn" id="roleCancel">Cancel</button>
        <button type="submit" class="btn primary">Save role</button>
      </div>
    </form>
  </div>
</div>
<script>
var CSRF = <?= json_encode(csrf_token()) ?>;
var me = <?= (int)($_SESSION['user']['id'] ?? 0) ?>;
var isSuperAdmin = <?= $isSuperAdmin ? 'true' : 'false' ?>;

function toast(m){var t=document.getElementById('toast');if(!t)return;t.textContent=m;t.classList.add('on');clearTimeout(toast.h);toast.h=setTimeout(function(){t.classList.remove('on')},2600)}

function postJson(body){
  return fetch(location.href.split('#')[0],{
    method:'POST',credentials:'same-origin',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body:JSON.stringify(body)
  }).then(function(r){return r.json().catch(function(){return {ok:false,error:'Invalid response from server.'}});})
    .then(function(j){if(j && j.code === 'session_expired'){location.reload();}return j;})
    .catch(function(){return {ok:false,error:'Could not reach the server.'}});
}

var confirmOverlay=document.getElementById('confirmOverlay');
var confirmMsg=document.getElementById('confirmMsg');
var confirmYes=document.getElementById('confirmYes');
var confirmCancel=document.getElementById('confirmCancel');
var pendingAction=null;

function openConfirm(msg, onYes){
  confirmMsg.textContent=msg;
  confirmOverlay.style.display='flex';
  pendingAction=onYes;
}
confirmYes.addEventListener('click',function(){
  confirmOverlay.style.display='none';
  if(pendingAction){pendingAction();pendingAction=null;}
});
confirmCancel.addEventListener('click',function(){
  confirmOverlay.style.display='none';
  pendingAction=null;
});
confirmOverlay.addEventListener('click',function(e){
  if(e.target===confirmOverlay){confirmOverlay.style.display='none';pendingAction=null;}
});

var addModal=document.getElementById('addUserModal');
var addForm=document.getElementById('addUserForm');
var addErr=document.getElementById('addUserErr');
document.getElementById('openAddUser').addEventListener('click',function(){
  addForm.reset();addErr.textContent='';addModal.classList.add('on');addForm.elements['full_name'].focus();
});
document.getElementById('addUserCancel').addEventListener('click',function(){addModal.classList.remove('on')});
addModal.addEventListener('click',function(e){if(e.target===addModal)addModal.classList.remove('on')});
addForm.addEventListener('submit',function(e){
  e.preventDefault();addErr.textContent='';
  var fd=new FormData(addForm);
  postJson({
    action:'create_user',
    full_name:fd.get('full_name'),
    email:fd.get('email'),
    password:fd.get('password'),
    role:fd.get('role')
  }).then(function(res){
    if(!res || !res.ok){addErr.textContent=(res&&res.error)||'Could not create the account.';return;}
    toast('Account created.');
    addModal.classList.remove('on');
    setTimeout(function(){location.reload();},400);
  });
});

var roleModal=document.getElementById('roleModal');
var roleForm=document.getElementById('roleForm');
var roleErr=document.getElementById('roleErr');
var roleSelect=document.getElementById('roleSelect');
var roleUserId=document.getElementById('roleUserId');
var roleModalUser=document.getElementById('roleModalUser');

function editUser(id,name,role){
  roleErr.textContent='';
  roleUserId.value=id;
  roleModalUser.textContent='Update access level for '+name+'.';
  roleSelect.value=['cashier','admin','super_admin'].includes(role)?role:'cashier';
  roleModal.classList.add('on');
  roleSelect.focus();
}
document.getElementById('roleCancel').addEventListener('click',function(){roleModal.classList.remove('on')});
roleModal.addEventListener('click',function(e){if(e.target===roleModal)roleModal.classList.remove('on')});
roleForm.addEventListener('submit',function(e){
  e.preventDefault();
  roleErr.textContent='';
  var selectedRole=roleSelect.value;
  if(!['cashier','admin','super_admin'].includes(selectedRole)){roleErr.textContent='Please select a valid role.';return;}
  if(!isSuperAdmin && selectedRole==='super_admin'){roleErr.textContent='Only a Super Admin can assign this role.';return;}
  postJson({action:'update_role',user_id:roleUserId.value,role:selectedRole}).then(function(res){
    if(!res || !res.ok){roleErr.textContent=(res&&res.error)||'Could not update the role.';return;}
    roleModal.classList.remove('on');
    toast('Role updated successfully.');
    setTimeout(function(){location.reload();},350);
  });
});

document.addEventListener('click',function(e){
  var edit=e.target.closest('.js-edit-role');
  if(edit){editUser(edit.dataset.id,edit.dataset.name,edit.dataset.role);return;}
  var toggle=e.target.closest('.js-toggle-active');
  if(toggle){toggleActive(Number(toggle.dataset.id),toggle.dataset.active==='1');return;}
  var del=e.target.closest('.js-delete-user');
  if(del){deleteUser(Number(del.dataset.id),del.dataset.name);}
});

function toggleActive(id,isActive){
  var verb=isActive?'deactivate':'activate';
  openConfirm('Are you sure you want to '+verb+' this user?',function(){
    postJson({action:'toggle_active',user_id:id}).then(function(res){
      if(!res || !res.ok){toast((res&&res.error)||'Could not update status.');return;}
      toast('User status updated.');
      setTimeout(function(){location.reload();},400);
    });
  });
}

function deleteUser(id,name){
  openConfirm('Delete user "'+name+'"? This cannot be undone.',function(){
    postJson({action:'delete_user',user_id:id}).then(function(res){
      if(!res || !res.ok){toast((res&&res.error)||'Could not delete the user.');return;}
      toast('User deleted.');
      setTimeout(function(){location.reload();},400);
    });
  });
}

document.getElementById('signoutBtn').addEventListener('click',function(){
  openConfirm('Are you sure you want to exit?',function(){
    var fd=new FormData();fd.append('action','signout');fd.append('csrf',CSRF);
    fetch('logout.php',{method:'POST',credentials:'same-origin',body:fd})
      .finally(function(){location.href='index.php';});
  });
});
</script>
</body>
</html>
```[cite: 2]

Save this over `admin/users.php` and reload the page—it updates the database rows directly so `Unassigned` and `Unknown / legacy` won't keep coming back.