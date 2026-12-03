<?php
// index.php
declare(strict_types=1);
session_start();
require __DIR__ . '/db.php';

$error = '';
$email = '';

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Preserve logout / session-expiry notice so it can be shown on the dashboard after re-login
if ($flash) {
    $_SESSION['logout_notice'] = $flash['text'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['em'] ?? '');
    $pw    = $_POST['pw'] ?? '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid email address.';
    } elseif (strlen($pw) < 6) {
        $error = 'Your password needs at least 6 characters.';
    } else {
        try {
            $stmt = $pdo->prepare('SELECT id, full_name, password, role FROM users WHERE email = ? LIMIT 1');
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user && password_verify($pw, $user['password'])) {
                $_SESSION['user'] = [
                    'id'        => (int)$user['id'],
                    'full_name' => $user['full_name'],
                    'email'     => $email,
                    'role'      => $user['role'],
                ];
                $_SESSION['flash'] = ['type' => 'success', 'text' => 'Welcome back, ' . $user['full_name']
                                      . '! You are signed in as ' . $user['role'] . '.'];

                // Route by role to the PHP guards that serve the HTML dashboards
                // Normalise so 'Super Admin', 'super_admin', 'SUPER_ADMIN' etc. all match
                $roleKey = strtolower(str_replace([' ', '-'], '_', trim((string)$user['role'])));
                if ($roleKey === 'super_admin') {
                    $target = 'super_admin/dashboard.php';
                } elseif ($roleKey === 'admin') {
                    $target = 'admin/index.php';
                } else {
                    $target = 'cashier/index.php';
                }
                header('Location: ' . $target);
                exit;
            } else {
                $error = 'Invalid email or password.';
            }
        } catch (PDOException $e) {
            $error = 'Sign-in failed. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<!-- Favicon -->
<link rel="icon" type="image/png" href="assets/favicon.png">
<title>Sign in · Crab Kidz Market ZW</title>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:wght@500;700;800&family=Figtree:wght@400;500;600&display=swap" rel="stylesheet">
<style>
:root{--orange:#F26B0F;--strong:#C74A00;--tint:#FFE8D4;--bg:#F6F3F0;--ink:#241A13;--muted:#6F6259;--line:#E0D8D1;--bad:#B3261E;--good:#1F7A4D;
--display:'Bricolage Grotesque','Trebuchet MS',system-ui,sans-serif;--body:'Figtree',system-ui,-apple-system,'Segoe UI',sans-serif;
box-sizing:border-box;padding-top:env(safe-area-inset-top,0px);padding-bottom:env(safe-area-inset-bottom,0px)}
*,*::before,*::after{box-sizing:inherit}
html{scroll-padding-top:env(safe-area-inset-top,0px)}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 var(--body);min-height:100vh}
h1,h2{font-family:var(--display);margin:0;letter-spacing:-.02em}
button,input{font:inherit;color:inherit}
:focus-visible{outline:3px solid var(--orange);outline-offset:2px}
.wrap{display:grid;grid-template-columns:1.05fr 1fr;min-height:100vh}
.hero{background:var(--orange);color:#1E0F03;padding:40px clamp(24px,5vw,64px);display:flex;flex-direction:column;justify-content:space-between;position:relative;overflow:hidden}
.brand{display:flex;align-items:center;gap:10px;font:800 28px var(--display)}
.brand svg{width:44px;height:44px}
.hero h2{font-size:clamp(34px,4.6vw,58px);font-weight:800;line-height:1.05;max-width:11ch;position:relative;z-index:1}
.hero p{max-width:34ch;font-weight:500;margin:14px 0 0;position:relative;z-index:1}
.hero .big{position:absolute;right:-70px;bottom:-60px;width:340px;opacity:.14}
.hero ul{list-style:none;margin:0;padding:0;display:flex;gap:10px;flex-wrap:wrap;position:relative;z-index:1}
.hero li{background:rgba(30,15,3,.12);padding:6px 14px;border-radius:999px;font-weight:600;font-size:14px}
.panel{display:flex;align-items:center;justify-content:center;padding:32px 20px}
.box{width:100%;max-width:400px}
.box h1{font-size:34px;font-weight:800}
.lead{color:var(--muted);margin:6px 0 24px}
.fl{display:flex;flex-direction:column;gap:6px;font-weight:600;font-size:15px;margin-bottom:16px}
.in{position:relative}
input[type=email],input[type=password],input[type=text]{width:100%;border:1.5px solid var(--line);background:#fff;border-radius:12px;padding:12px 14px;font-weight:400}
input:focus{border-color:var(--orange)}
input[aria-invalid=true]{border-color:var(--bad)}
.in input{padding-right:70px}
.eye{position:absolute;right:6px;top:50%;transform:translateY(-50%);background:none;border:0;color:var(--strong);font-weight:600;padding:6px 10px;cursor:pointer;border-radius:8px}
.seg{display:grid;grid-template-columns:1fr 1fr;background:#EAE4DF;border-radius:12px;padding:4px;margin-bottom:20px}
.seg button{border:0;background:none;padding:10px;border-radius:9px;font-weight:600;color:var(--muted);cursor:pointer}
.seg button[aria-pressed=true]{background:#fff;color:var(--ink);box-shadow:0 1px 3px rgba(36,26,19,.15)}
.row{display:flex;justify-content:space-between;align-items:center;gap:10px;margin:2px 0 20px;font-size:15px}
.row label{display:flex;align-items:center;gap:8px;cursor:pointer}
.row input{width:18px;height:18px;accent-color:var(--strong)}
.row a{color:var(--strong);font-weight:600}
.go{width:100%;border:0;background:var(--strong);color:#fff;font-weight:700;font-size:17px;padding:14px;border-radius:12px;cursor:pointer}
.go:hover{filter:brightness(1.1)}
.go:disabled{opacity:.6;cursor:wait}
.err{color:var(--bad);font-size:14px;font-weight:600;min-height:1.4em;margin:-8px 0 10px}
.ok{background:#DDF3E6;color:var(--good);border-radius:12px;padding:14px 16px;font-weight:600;margin-top:16px}
.foot{text-align:center;color:var(--muted);font-size:14px;margin-top:24px}
.reg{text-align:center;margin:18px 0 0;font-size:15px}.reg a{color:var(--strong);font-weight:600}
@media(max-width:820px){.wrap{grid-template-columns:1fr}.hero{padding:22px 20px;min-height:0;gap:14px}.hero h2{font-size:30px;max-width:none}.hero p,.hero ul,.hero .big{display:none}.panel{align-items:flex-start;padding-top:28px}}
</style>
</head>
<body>
<div class="wrap">
  <aside class="hero">
    <div class="brand"><svg viewBox="0 0 40 40" fill="none" aria-hidden="true"><circle cx="20" cy="24" r="11" fill="#1E0F03"/><path d="M9 17C5 15 4 9 8 6c1 4 4 5 6 6M31 17c4-2 5-8 1-11-1 4-4 5-6 6" stroke="#1E0F03" stroke-width="3" stroke-linecap="round"/><circle cx="16" cy="22" r="2" fill="#F26B0F"/><circle cx="24" cy="22" r="2" fill="#F26B0F"/></svg>crabkidz</div>
    <div><h2>Little feet, big sales.</h2><p>Sign in to run the till, check stock and keep every receipt and invoice in one place.</p></div>
    <ul><li>Sales</li><li>Stock</li><li>Receipts</li><li>Invoices</li></ul>
    <svg class="big" viewBox="0 0 40 40" fill="none" aria-hidden="true"><circle cx="20" cy="24" r="11" fill="#1E0F03"/><path d="M9 17C5 15 4 9 8 6c1 4 4 5 6 6M31 17c4-2 5-8 1-11-1 4-4 5-6 6" stroke="#1E0F03" stroke-width="3" stroke-linecap="round"/></svg>
  </aside>
  <main class="panel">
    <div class="box">
      <h1>Welcome back</h1>
      <p class="lead">Sign in to your Crabkidz POS.</p>

      <?php if ($flash): ?>
        <div class="ok" role="status" style="margin-top:0;margin-bottom:16px"><?= htmlspecialchars($flash['text']) ?></div>
      <?php endif; ?>

      <form id="fm" method="post" action="index.php" novalidate>
        <label class="fl" for="em">Email
          <input id="em" name="em" type="email" autocomplete="username" inputmode="email"
                 placeholder="you@crabkidz.com"
                 value="<?= htmlspecialchars($email, ENT_QUOTES) ?>">
        </label>
        <label class="fl" for="pw">Password
          <span class="in">
            <input id="pw" name="pw" type="password" autocomplete="current-password" placeholder="Enter your password">
            <button type="button" class="eye" id="eye" aria-label="Show password">Show</button>
          </span>
        </label>

        <?php if ($error): ?>
          <p class="err" role="alert" style="min-height:auto"><?= htmlspecialchars($error) ?></p>
        <?php endif; ?>

        <div class="row">
          <label><input type="checkbox" id="rm">Remember me</label>
          <a href="mailto:o.masaraure@gmail.com?subject=Crabkidz%20password%20reset%20request&body=Hi%2C%0A%0APlease%20reset%20the%20password%20for%20my%20Crabkidz%20POS%20account.%0A%0AThank%20you." id="fg" target="_top">Reset password</a>
        </div>
        <button class="go" id="go" type="submit">Sign in</button>
      </form>

      <p class="foot">Trouble signing in? Ask your store admin to reset your access.</p>
    </div>
  </main>
</div>
<script>
var $=function(i){return document.getElementById(i)};
try{var s=localStorage.getItem('ck-email');if(s){$('em').value=s;$('rm').checked=true}}catch(e){}
$('eye').addEventListener('click',function(){var p=$('pw'),h=p.type==='password';p.type=h?'text':'password';this.textContent=h?'Hide':'Show';this.setAttribute('aria-label',h?'Hide password':'Show password')});
$('fg').addEventListener('click',function(){var v=$('em').value.trim();this.href='mailto:o.masaraure@gmail.com?subject='+encodeURIComponent('Crabkidz password reset request')+'&body='+encodeURIComponent('Hi,\n\nPlease reset the password for my Crabkidz POS account'+(v?' ('+v+')':'')+'.\n\nThank you.')});
$('fm').addEventListener('submit',function(){try{if($('rm').checked)localStorage.setItem('ck-email',$('em').value);else localStorage.removeItem('ck-email')}catch(e){}});
</script>
</body>
</html>