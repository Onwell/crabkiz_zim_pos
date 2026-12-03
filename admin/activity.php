<?php
// admin/activity.php — Activity log viewer (matches index.php layout)
declare(strict_types=1);
require __DIR__ . '/admin_guard.php';   // sign-in, Admin role, idle timeout, CSRF

// Read and clear the logout / session-expiry notice preserved from the login page
$logoutNotice = $_SESSION['logout_notice'] ?? null;
unset($_SESSION['logout_notice']);

// Pull signed-in user details for display
$user      = $_SESSION['user'];
$userName  = $user['full_name'] ?? 'Admin';
$initials  = strtoupper(
    substr($userName, 0, 1) .
    (strpos(trim($userName), ' ') !== false
        ? substr(strrchr(trim($userName), ' '), 1, 1)
        : '')
);

/* ---------- Database ---------- */
function crabkidz_db(): PDO
{
    static $conn = null;
    if ($conn instanceof PDO) return $conn;
    require __DIR__ . '/../db.php';
    $conn = $pdo;
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $conn;
}

/* ---------- Pagination + search ---------- */
$perPage = 25;
$page    = max(1, (int)($_GET['page'] ?? 1));
$q       = trim((string)($_GET['q'] ?? ''));
$offset  = ($page - 1) * $perPage;

$rows  = [];
$total = 0;
$error = '';

try {
    $pdo = crabkidz_db();

    $where  = '';
    $params = [];
    if ($q !== '') {
        $where  = 'WHERE a.action LIKE ? OR a.details LIKE ? OR a.user_name LIKE ?';
        $like   = '%' . $q . '%';
        $params = [$like, $like, $like];
    }

    // Total count
    $countSql = "SELECT COUNT(*) FROM activity_log a $where";
    $cstmt = $pdo->prepare($countSql);
    $cstmt->execute($params);
    $total = (int)$cstmt->fetchColumn();

    // Page rows
    $sql = "SELECT a.id, a.user_name, a.action, a.details, a.created_at
              FROM activity_log a
              $where
             ORDER BY a.id DESC
             LIMIT $perPage OFFSET $offset";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('Crabkidz activity read failed: ' . $e->getMessage());
    $error = 'Could not load the activity log.';
}

$totalPages = max(1, (int)ceil($total / $perPage));
$start      = $total > 0 ? $offset + 1 : 0;
$end        = min($offset + $perPage, $total);

function esc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pageUrl(int $p, string $q): string
{
    $qs = ['page' => $p];
    if ($q !== '') $qs['q'] = $q;
    return 'activity.php?' . http_build_query($qs);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<link rel="icon" type="image/png" href="../assets/favicon.png">
<title>Crab Kidz Market ZW | Activity Log</title>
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
.inv-pager{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-top:14px;padding-top:12px;border-top:1px solid var(--line)}
.inv-pager .pager-btns{display:flex;gap:8px;align-items:center}
.inv-pager .pager-pos{font-size:14px;font-weight:600;color:var(--muted);min-width:110px;text-align:center}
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
/* Centred sign-out confirmation modal */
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
</style>
</head>
<body>
<div class="app">
<aside class="side">
  <div class="brand"><svg viewBox="0 0 40 40" fill="none" aria-hidden="true"><circle cx="20" cy="24" r="11" fill="#1E0F03"/><path d="M9 17C5 15 4 9 8 6c1 4 4 5 6 6M31 17c4-2 5-8 1-11-1 4-4 5-6 6" stroke="#1E0F03" stroke-width="3" stroke-linecap="round"/><circle cx="16" cy="22" r="2" fill="#F26B0F"/><circle cx="24" cy="22" r="2" fill="#F26B0F"/></svg><span>crabkidz</span></div>

  <nav id="nav" aria-label="Main">
    <!-- Same 7 menu items as index.php; #dashboard etc. route back to index.php -->
    <a href="index.php#dashboard"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/></svg><span>Sales monitor</span></a>
    <a href="index.php#sales"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 6h15l-2 9H8L6 3H3M9 20h.01M18 20h.01"/></svg><span>Sales</span></a>
    <a href="index.php#receipts"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 3h14v18l-3-2-2 2-2-2-2 2-3 2zM9 8h6M9 12h6"/></svg><span>Receipts</span></a>
    <a href="index.php#upload"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4M7 9l5-5 5 5M4 20h16"/></svg><span>Upload stock</span></a>
    <a href="index.php#stocktake"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 4h6v3H9zM6 5H5v16h14V5h-1M9 14l2 2 4-4"/></svg><span>Stock take</span></a>
    <a href="index.php#notifications"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 0 1-3.46 0"/></svg><span>Notifications</span></a>
    <a href="index.php#backup"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-3-6.7M21 3v6h-6"/></svg><span>Backup</span></a>
    <!-- Activity = current page -->
    <a href="activity.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12h4l3-8 4 16 3-8h4"/></svg><span>Activity</span></a>
    <a href="users.php"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="5" r="2"/><path d="M12 17a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM7 22h10a2 2 0 0 0 2-2v-4H5v4a2 2 0 0 0 2 2z"/></svg><span>Users</span></a>
  </nav>

  <div class="who">
    <div class="avatar"><?= esc($initials ?: 'AM') ?></div>
    <div><b><?= esc($userName) ?></b><br>Store admin</div>
  </div>
  <button type="button" class="signout" id="signoutBtn">
    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
    <span>Sign out</span>
  </button>
</aside>

<main>
  <div class="top">
    <div>
      <h1>Activity log</h1>
      <p>Every action recorded by the admin dashboard — sign-ins, stock uploads, edits, deletes and stock takes.</p>
    </div>
    <form method="get" action="activity.php" style="display:flex;gap:10px;flex-wrap:wrap">
      <input type="search" name="q" value="<?= esc($q) ?>" placeholder="Search action, details or user" aria-label="Search activity" style="border:1px solid var(--line);background:var(--surface);border-radius:10px;padding:9px 12px;min-width:220px">
      <button class="btn primary" type="submit">Search</button>
      <?php if ($q !== ''): ?>
        <a class="btn" href="activity.php">Clear</a>
      <?php endif; ?>
    </form>
  </div>

  <div class="card">
    <p class="sub" style="margin-bottom:14px">
      <?php if ($error): ?>
        <span style="color:var(--bad);font-weight:600"><?= esc($error) ?></span>
      <?php elseif ($total === 0): ?>
        No activity recorded yet.
      <?php else: ?>
        Showing <b><?= (int)$start ?></b>–<b><?= (int)$end ?></b> of <b><?= (int)$total ?></b> log entr<?= $total === 1 ? 'y' : 'ies' ?><?= $q !== '' ? ' matching “' . esc($q) . '”' : '' ?>.
      <?php endif; ?>
    </p>

    <?php if ($logoutNotice): ?>
      <div style="background:var(--badbg);color:var(--bad);border:1px solid var(--bad);border-radius:10px;padding:14px 16px;margin-bottom:16px;font-weight:600;font-size:14.5px">
        ⚠ <?= esc($logoutNotice) ?>
      </div>
    <?php endif; ?>

    <div class="tw">
      <table>
        <thead>
          <tr>
            <th style="width:70px" class="r">#</th>
            <th style="width:180px">When</th>
            <th style="width:180px">User</th>
            <th style="width:200px">Action</th>
            <th>Details</th>
          </tr>
        </thead>
        <tbody>
        <?php if (!$rows): ?>
          <tr>
            <td colspan="5">
              <div class="empty">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12h4l3-8 4 16 3-8h4"/></svg>
                <div><?= $q !== '' ? 'No activity matches your search.' : 'Nothing here yet.' ?></div>
              </div>
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($rows as $r):
            $actionRaw = (string)$r['action'];
            $pillClass = 'pill';
            $a = strtolower($actionRaw);
            if (strpos($a, 'delete') !== false)       $pillClass = 'pill out';
            elseif (strpos($a, 'edit') !== false)     $pillClass = 'pill warn';
            elseif (strpos($a, 'stock take') !== false) $pillClass = 'pill info';
            elseif (strpos($a, 'upload') !== false)   $pillClass = 'pill low';
            elseif (strpos($a, 'signed in') !== false) $pillClass = 'pill';
          ?>
            <tr>
              <td class="r mono"><?= (int)$r['id'] ?></td>
              <td class="mono"><?= esc(date('d M Y H:i', strtotime((string)$r['created_at']))) ?></td>
              <td><?= esc((string)$r['user_name']) ?></td>
              <td><span class="<?= $pillClass ?>"><?= esc($actionRaw) ?></span></td>
              <td><?= nl2br(esc((string)$r['details'])) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
      </table>
    </div>

    <?php if ($totalPages > 1): ?>
    <div class="inv-pager">
      <span class="sub" style="margin:0">Page <?= (int)$page ?> of <?= (int)$totalPages ?></span>
      <div class="pager-btns">
        <?php if ($page > 1): ?>
          <a class="btn" href="<?= esc(pageUrl($page - 1, $q)) ?>">Previous</a>
        <?php else: ?>
          <button class="btn" disabled>Previous</button>
        <?php endif; ?>
        <span class="pager-pos"><?= (int)$page ?> / <?= (int)$totalPages ?></span>
        <?php if ($page < $totalPages): ?>
          <a class="btn" href="<?= esc(pageUrl($page + 1, $q)) ?>">Next</a>
        <?php else: ?>
          <button class="btn" disabled>Next</button>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
</main>
</div>

<div class="toast" id="toast" role="status"></div>

<div class="confirm-overlay" id="confirmOverlay" aria-modal="true" role="dialog" aria-labelledby="confirmTitle">
  <div class="confirm-modal">
    <h2 id="confirmTitle">Confirm sign out</h2>
    <p>Are you sure you want to exit?</p>
    <div class="confirm-actions">
      <button type="button" id="confirmCancel" class="cancel">Cancel</button>
      <button type="button" id="confirmYes" class="confirm">Sign out</button>
    </div>
  </div>
</div>

<script>
var CSRF = <?= json_encode(csrf_token()) ?>;
function toast(m){var t=document.getElementById('toast');if(!t)return;t.textContent=m;t.classList.add('on');clearTimeout(toast.h);toast.h=setTimeout(function(){t.classList.remove('on')},2600)}
var confirmOverlay=document.getElementById('confirmOverlay');
var confirmYes=document.getElementById('confirmYes');
var confirmCancel=document.getElementById('confirmCancel');
var signoutPending=false;

document.getElementById('signoutBtn').addEventListener('click',function(){
  signoutPending=true;
  confirmOverlay.style.display='flex';
});
confirmYes.addEventListener('click',function(){
  confirmOverlay.style.display='none';
  if(signoutPending){
    signoutPending=false;
    var fd=new FormData();fd.append('action','signout');fd.append('csrf',CSRF);
    fetch('logout.php',{method:'POST',credentials:'same-origin',body:fd})
      .finally(function(){location.href='index.php';});
  }
});
confirmCancel.addEventListener('click',function(){
  confirmOverlay.style.display='none';
  signoutPending=false;
});
confirmOverlay.addEventListener('click',function(e){
  if(e.target===confirmOverlay){confirmOverlay.style.display='none';signoutPending=false;}
});
</script>
</body>
</html>