<?php
require_once __DIR__ . '/../api/bootstrap.php';
require_page_user('admin', 'login');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>Portal Â· Cellvigor Biorevive LTD</title>
  <link rel="icon" href="../assets/images/cellvigor-logo.png" type="image/png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:ital,opsz,wght@0,9..144,560;1,9..144,560&family=Sora:wght@300;400;500;600&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
  <link rel="stylesheet" href="../assets/css/style.css">
  <link rel="stylesheet" href="../assets/css/dashboard.css">
  <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body class="app-body admin-body">
  <div class="app-shell">
    <aside class="app-sidebar" id="appSidebar">
      <div class="d-flex"><a class="sidebar-brand" href="index"><img src="../assets/images/cellvigor-logo.png" alt=""><span><strong>CELLVIGOR</strong><small>PORTAL</small></span></a><button class="sidebar-close" id="sidebarClose" type="button" aria-label="Close menu"><i class="bi bi-x-lg"></i></button></div>
      <nav class="sidebar-nav" aria-label="Portal">
        <a class="sidebar-link is-active" aria-current="page" href="index"><i class="bi bi-grid"></i> Dashboard</a>
        <a class="sidebar-link" href="members"><i class="bi bi-people"></i> Members</a>
        <a class="sidebar-link" href="network"><i class="bi bi-diagram-3"></i> Network</a>
        <a class="sidebar-link" href="packages"><i class="bi bi-box-seam"></i> Packages</a>
        <a class="sidebar-link" href="products"><i class="bi bi-capsule"></i> Products</a>
        <a class="sidebar-link" href="stores"><i class="bi bi-shop"></i> Stores</a>
        <a class="sidebar-link" href="orders"><i class="bi bi-bag-check"></i> Orders</a>
        
        <a class="sidebar-link" href="payments"><i class="bi bi-credit-card"></i> Payments</a>
        <a class="sidebar-link" href="commissions"><i class="bi bi-cash-stack"></i> Commissions</a>
        <a class="sidebar-link" href="withdrawals"><i class="bi bi-bank"></i> Withdrawals</a>
        <a class="sidebar-link" href="transactions"><i class="bi bi-receipt"></i> Transactions</a>
        <a class="sidebar-link" href="awards"><i class="bi bi-trophy"></i> Awards</a>
        <a class="sidebar-link" href="emails"><i class="bi bi-envelope"></i> Emails</a>
        <a class="sidebar-link" href="settings"><i class="bi bi-gear"></i> Settings</a>
      </nav>
      <div class="sidebar-foot"><a class="sidebar-link" href="login" data-logout><i class="bi bi-box-arrow-left"></i> Logout</a></div>
    </aside>
    <div class="sidebar-backdrop" id="sidebarBackdrop"></div>
    <div class="app-main">
      <header class="app-topbar">
        <button class="icon-btn menu-toggle" id="sidebarToggle" type="button" aria-expanded="false" aria-controls="appSidebar" aria-label="Open menu"><i class="bi bi-list"></i></button>
        <div class="topbar-title"><strong>Portal dashboard</strong><small class="admin-kicker">Office</small></div>
        <div class="dropdown"><button class="icon-btn" type="button" data-bs-toggle="dropdown" aria-label="Notifications"><i class="bi bi-bell"></i><span class="notify-dot" id="notifyDot"></span></button><div class="dropdown-menu dropdown-menu-end notify-menu" id="notifyMenu"></div></div>
        <div class="dropdown"><button class="profile-chip" type="button" data-bs-toggle="dropdown" aria-expanded="false"><span class="avatar">AD</span><span class="profile-meta"><strong>Admin</strong><small>PORTAL</small></span></button><ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="settings">Settings</a></li><li><a class="dropdown-item" href="login" data-logout>Logout</a></li></ul></div>
      </header>
      <main class="app-content" id="main">
        <div class="page-head"><div><h1>Overview</h1><p>Members, volume, commissions, and the withdrawal queue stored in the database.</p></div></div>
        <section class="stat-grid mb-3">
          <article class="stat-card"><span>Total Members</span><strong id="statMembers">â€¦</strong></article>
          <article class="stat-card"><span>Active Members</span><strong id="statActive">â€¦</strong></article>
          <article class="stat-card"><span>Total PV</span><strong id="statPv">â€¦</strong></article>
          <article class="stat-card"><span>Cumulative Left PV</span><strong id="statCumLeftPv">â€¦</strong></article>
          <article class="stat-card"><span>Cumulative Right PV</span><strong id="statCumRightPv">â€¦</strong></article>
          <article class="stat-card"><span>Total Commissions</span><strong id="statCommissions">â€¦</strong></article>
          <article class="stat-card"><span>Pending Withdrawals</span><strong id="statPending">â€¦</strong></article>
          <article class="stat-card"><span>Total Transactions</span><strong id="statTransactions">â€¦</strong></article>
        </section>
        <section class="row g-3">
          <div class="col-lg-4"><article class="panel h-100"><h2>Recent activity</h2><ul class="activity-list" id="recentActivity"></ul></article></div>
          <div class="col-lg-4"><article class="panel"><h2>Members added</h2><div class="chart-box"><canvas id="adminGrowthChart" aria-label="Members added"></canvas></div></article></div>
          <div class="col-lg-4"><article class="panel"><h2>Commission mix</h2><div class="chart-box"><canvas id="adminCommissionChart" aria-label="Commission mix"></canvas></div></article></div>
        </section>
        <section class="row g-3 mt-1">
          <div class="col-12">
            <article class="panel">
              <div class="panel-head"><h2>PV awards</h2><a href="awards">Manage awards</a></div>
              <p class="mb-2">Active awards: <strong id="statActiveAwards">â€¦</strong></p>
              <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                  <thead><tr><th>When</th><th>Member</th><th>Award</th><th>Cash</th><th>Material</th></tr></thead>
                  <tbody id="adminHomeAwardGrants"><tr><td colspan="5">Loadingâ€¦</td></tr></tbody>
                </table>
              </div>
            </article>
          </div>
        </section>
      </main>
      <footer class="app-footer">Cellvigor Biorevive LTD</footer>
    </div>
  </div>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
  <script src="../assets/js/main.js"></script>
  <script src="../assets/js/admin.js"></script>
</body>
</html>
