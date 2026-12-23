<?php
require_once __DIR__ . '/../api/bootstrap.php';
require_page_user('admin', 'login');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>Awards Â· Portal Â· Cellvigor Biorevive LTD</title>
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
        <a class="sidebar-link" href="index"><i class="bi bi-grid"></i> Dashboard</a>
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
        <a class="sidebar-link is-active" aria-current="page" href="awards"><i class="bi bi-trophy"></i> Awards</a>
        <a class="sidebar-link" href="emails"><i class="bi bi-envelope"></i> Emails</a>
        <a class="sidebar-link" href="settings"><i class="bi bi-gear"></i> Settings</a>
      </nav>
      <div class="sidebar-foot"><a class="sidebar-link" href="login" data-logout><i class="bi bi-box-arrow-left"></i> Logout</a></div>
    </aside>
    <div class="sidebar-backdrop" id="sidebarBackdrop"></div>
    <div class="app-main">
      <header class="app-topbar">
        <button class="icon-btn menu-toggle" id="sidebarToggle" type="button" aria-expanded="false" aria-controls="appSidebar" aria-label="Open menu"><i class="bi bi-list"></i></button>
        <div class="topbar-title"><strong>Awards</strong><small>PV thresholds</small></div>
        <div class="dropdown"><button class="icon-btn" type="button" data-bs-toggle="dropdown" aria-label="Notifications"><i class="bi bi-bell"></i><span class="notify-dot" id="notifyDot"></span></button><div class="dropdown-menu dropdown-menu-end notify-menu" id="notifyMenu"></div></div>
        <div class="dropdown"><button class="profile-chip" type="button" data-bs-toggle="dropdown" aria-expanded="false"><span class="avatar">AD</span><span class="profile-meta"><strong>Admin</strong><small>PORTAL</small></span></button><ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="settings">Settings</a></li><li><a class="dropdown-item" href="login" data-logout>Logout</a></li></ul></div>
      </header>
      <main class="app-content" id="main">
        <div class="page-head">
          <div>
            <h1>PV awards</h1>
            <p>Define left/right cumulative PV targets. Members who reach both sides unlock cash and/or material prizes once.</p>
          </div>
        </div>
        <div class="row g-3">
          <div class="col-lg-5">
            <section class="panel">
              <div class="panel-head"><h2 id="awardFormTitle">Add award</h2></div>
              <form id="adminAwardForm" enctype="multipart/form-data" novalidate>
                <input type="hidden" id="awardId" name="id" value="">
                <div class="mb-3">
                  <label class="form-label" for="awardTitle">Title</label>
                  <input class="form-control" id="awardTitle" name="title" maxlength="120" required placeholder="e.g. Bronze Builder">
                </div>
                <div class="mb-3">
                  <label class="form-label" for="awardDescription">Description</label>
                  <textarea class="form-control" id="awardDescription" name="description" rows="2"></textarea>
                </div>
                <div class="row g-2 mb-3">
                  <div class="col-6">
                    <label class="form-label" for="awardLeftPv">Left PV required</label>
                    <input class="form-control" id="awardLeftPv" name="leftPvRequired" type="number" min="0" step="1" value="1500" required>
                  </div>
                  <div class="col-6">
                    <label class="form-label" for="awardRightPv">Right PV required</label>
                    <input class="form-control" id="awardRightPv" name="rightPvRequired" type="number" min="0" step="1" value="1500" required>
                  </div>
                </div>
                <div class="mb-3">
                  <label class="form-label" for="awardCash">Cash reward (â‚¦)</label>
                  <input class="form-control" id="awardCash" name="cashAmount" type="number" min="0" step="0.01" value="80000">
                </div>
                <div class="mb-3">
                  <label class="form-label" for="awardMaterial">Material prize</label>
                  <textarea class="form-control" id="awardMaterial" name="materialPrize" rows="2" placeholder="e.g. Smartphone / travel package"></textarea>
                </div>
                <div class="row g-2 mb-3">
                  <div class="col-6">
                    <label class="form-label" for="awardSort">Sort order</label>
                    <input class="form-control" id="awardSort" name="sortOrder" type="number" value="0">
                  </div>
                  <div class="col-6">
                    <label class="form-label" for="awardStatus">Status</label>
                    <select class="form-select" id="awardStatus" name="status">
                      <option value="active">Active</option>
                      <option value="inactive">Inactive</option>
                    </select>
                  </div>
                </div>
                <div class="mb-3">
                  <label class="form-label" for="awardImage">Picture</label>
                  <input class="form-control" id="awardImage" name="image" type="file" accept="image/jpeg,image/png,image/webp,image/gif">
                  <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="awardRemoveImage" name="removeImage" value="1">
                    <label class="form-check-label" for="awardRemoveImage">Remove current image</label>
                  </div>
                  <div id="awardImagePreview" class="mt-2"></div>
                </div>
                <div class="d-flex flex-wrap gap-2">
                  <button class="btn btn-brand" type="submit">Save award</button>
                  <button class="btn btn-outline-brand" type="button" id="awardResetBtn">Clear</button>
                </div>
                <p class="field-error mt-2 mb-0" id="awardFormError"></p>
                <p class="text-success mt-2 mb-0" id="awardFormSuccess" hidden></p>
              </form>
            </section>
          </div>
          <div class="col-lg-7">
            <section class="panel mb-3">
              <div class="panel-head"><h2>Awards</h2></div>
              <div class="table-responsive">
                <table class="table align-middle mb-0">
                  <thead>
                    <tr>
                      <th></th>
                      <th>Award</th>
                      <th>Left / Right</th>
                      <th>Rewards</th>
                      <th>Status</th>
                      <th></th>
                    </tr>
                  </thead>
                  <tbody id="adminAwardBody"><tr><td colspan="6">Loadingâ€¦</td></tr></tbody>
                </table>
              </div>
            </section>
            <section class="panel">
              <div class="panel-head"><h2>Recent grants</h2></div>
              <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                  <thead><tr><th>When</th><th>Member</th><th>Award</th><th>Cash</th><th>Material</th></tr></thead>
                  <tbody id="adminAwardGrantBody"><tr><td colspan="5">Loadingâ€¦</td></tr></tbody>
                </table>
              </div>
            </section>
          </div>
        </div>
      </main>
      <footer class="app-footer">Cellvigor Biorevive LTD</footer>
    </div>
  </div>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script src="../assets/js/main.js"></script>
  <script src="../assets/js/admin.js"></script>
</body>
</html>
