<?php
require_once __DIR__ . '/../api/bootstrap.php';
require_page_user('admin', 'login');
$pdo = db();
ensure_package_description_column($pdo);
$packages = $pdo->query(
    has_package_comp_columns($pdo)
        ? 'SELECT code, name, description, price, pv, bottles FROM packages WHERE is_active = 1 ORDER BY price ASC'
        : 'SELECT code, name, description, price, pv, bottles FROM packages ORDER BY price ASC'
)->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>Members · Portal · Cellvigor Biorevive LTD</title>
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
        <a class="sidebar-link is-active" aria-current="page" href="members"><i class="bi bi-people"></i> Members</a>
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
        <div class="topbar-title"><strong>Members</strong><small>Local records</small></div>
        <div class="dropdown"><button class="icon-btn" type="button" data-bs-toggle="dropdown" aria-label="Notifications"><i class="bi bi-bell"></i><span class="notify-dot" id="notifyDot"></span></button><div class="dropdown-menu dropdown-menu-end notify-menu" id="notifyMenu"></div></div>
        <div class="dropdown"><button class="profile-chip" type="button" data-bs-toggle="dropdown" aria-expanded="false"><span class="avatar">AD</span><span class="profile-meta"><strong>Admin</strong><small>PORTAL</small></span></button><ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="settings">Settings</a></li><li><a class="dropdown-item" href="login" data-logout>Logout</a></li></ul></div>
      </header>
      <main class="app-content" id="main">
        <div class="page-head"><div><h1>Members</h1><p>Register members with the same form used on the public join page. Leave sponsor empty only for the first member.</p></div></div>
        <section class="panel mb-3">
          <div class="panel-head"><h2>Register user</h2></div>
          <form id="adminAddUserForm" class="register-grid" novalidate>
            <div class="register-full">
              <label class="form-group-label" for="adminSponsor">Sponsor Referral Code / Username</label>
              <input class="form-control" id="adminSponsor" name="sponsor" placeholder="Leave empty for the first member">
              <p class="field-error" id="adminSponsor-error"></p>
            </div>
            <div class="register-full">
              <label class="form-group-label" for="adminPlacementId">Placement ID (Optional — defaults to Sponsor)</label>
              <input class="form-control" id="adminPlacementId" name="placementId" placeholder="Enter Placement Member ID / Username">
              <p class="field-error" id="adminPlacementId-error"></p>
              <p class="text-muted small mb-0" id="adminPlacementPreview">Leave blank to place under the sponsor.</p>
            </div>
            <div class="register-full">
              <label class="form-group-label">Placement Side</label>
              <div class="side-selector">
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="side" id="adminSideLeft" value="left" checked>
                  <label class="form-check-label fw-bold" for="adminSideLeft">Left Team</label>
                </div>
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="side" id="adminSideRight" value="right">
                  <label class="form-check-label fw-bold" for="adminSideRight">Right Team</label>
                </div>
              </div>
              <p class="field-error" id="adminSide-error"></p>
            </div>
            <div class="register-full">
              <label class="form-group-label" for="adminPackage">Select Package</label>
              <select class="form-select form-control" id="adminPackage" name="package" required>
                <?php foreach ($packages as $pkg): ?>
                  <?php $desc = trim((string) ($pkg['description'] ?? '')); ?>
                  <option value="<?= htmlspecialchars($pkg['name']) ?>"<?= $desc !== '' ? ' title="' . htmlspecialchars($desc) . '"' : '' ?>>
                    <?= htmlspecialchars($pkg['name']) ?> — ₦<?= number_format((float) $pkg['price'], 0) ?> (<?= (int) $pkg['pv'] ?> PV, <?= (int) $pkg['bottles'] ?> Bottles)
                  </option>
                <?php endforeach; ?>
              </select>
              <p class="field-error" id="adminPackage-error"></p>
            </div>
            <div>
              <label class="form-group-label" for="adminFirstName">First Name</label>
              <input class="form-control" id="adminFirstName" name="firstName" placeholder="First Name" required>
              <p class="field-error" id="adminFirstName-error"></p>
            </div>
            <div>
              <label class="form-group-label" for="adminLastName">Last Name</label>
              <input class="form-control" id="adminLastName" name="lastName" placeholder="Last Name">
              <p class="field-error" id="adminLastName-error"></p>
            </div>
            <div>
              <label class="form-group-label" for="adminEmail">Email Address</label>
              <input class="form-control" id="adminEmail" name="email" type="email" placeholder="email@example.com" autocomplete="off" required>
              <p class="field-error" id="adminEmail-error"></p>
            </div>
            <div>
              <label class="form-group-label" for="adminPhone">Phone Number</label>
              <input class="form-control" id="adminPhone" name="phone" type="tel" placeholder="08012345678" autocomplete="off" required>
              <p class="field-error" id="adminPhone-error"></p>
            </div>
            <div class="register-full">
              <label class="form-group-label" for="adminUsername">Username</label>
              <input class="form-control" id="adminUsername" name="username" placeholder="Choose a username (min 3 chars)" autocomplete="off" required>
              <p class="field-error" id="adminUsername-error"></p>
            </div>
            <div>
              <label class="form-group-label" for="adminPassword">Password</label>
              <div class="password-field">
                <input class="form-control" id="adminPassword" name="password" type="password" placeholder="Min 8 characters" autocomplete="new-password" required>
                <button class="password-toggle" type="button" data-toggle-password="adminPassword" aria-label="Show password"><i class="bi bi-eye"></i></button>
              </div>
              <p class="field-error" id="adminPassword-error"></p>
            </div>
            <div>
              <label class="form-group-label" for="adminConfirmPassword">Confirm Password</label>
              <div class="password-field">
                <input class="form-control" id="adminConfirmPassword" name="confirmPassword" type="password" placeholder="Confirm password" autocomplete="new-password" required>
                <button class="password-toggle" type="button" data-toggle-password="adminConfirmPassword" aria-label="Show password"><i class="bi bi-eye"></i></button>
              </div>
              <p class="field-error" id="adminConfirmPassword-error"></p>
            </div>
            <div class="register-full mt-2">
              <div class="form-check text-start">
                <input class="form-check-input" type="checkbox" id="adminTerms" name="terms" required checked>
                <label class="form-check-label" for="adminTerms">I confirm this account agrees to the Cellvigor Biorevive LTD terms &amp; conditions</label>
              </div>
              <p class="field-error" id="adminTerms-error"></p>
            </div>
            <div class="register-full">
              <button class="btn btn-brand" type="submit" id="adminRegisterSubmitBtn">CREATE ACCOUNT</button>
            </div>
          </form>
        </section>
        <section class="panel">
          <div class="toolbar">
            <label class="visually-hidden" for="memberSearch">Search members</label>
            <input class="form-control" id="memberSearch" type="search" placeholder="Search name, ID, email, phone, or placement ID">
            <label class="visually-hidden" for="memberPackage">Package</label>
            <select class="form-select" id="memberPackage"><option value="">All packages</option></select>
            <label class="visually-hidden" for="memberStatus">Status</label>
            <select class="form-select" id="memberStatus"><option value="">All statuses</option><option>Active</option><option>Inactive</option><option>Suspended</option></select>
          </div>
          <div class="table-wrap" id="memberTableWrap">
            <table class="data">
              <thead><tr><th>Member ID</th><th>Name</th><th>Email / Phone</th><th>Placement ID</th><th>Package</th><th>Personal PV</th><th>Network PV (L/R)</th><th>Cumulative PV (L/R)</th><th>Monthly PV (L/R/Lesser)</th><th>Wallet / Reserve</th><th>Status</th><th>Join Date</th><th>Actions</th></tr></thead>
              <tbody id="adminMemberBody"><tr><td class="loading-row" colspan="13">Loading records…</td></tr></tbody>
            </table>
          </div>
          <div class="empty-state" id="memberEmpty" hidden>No members match this filter.</div>
          <div class="pager" id="memberPager"></div>
        </section>
      </main>
      <footer class="app-footer">Cellvigor Biorevive LTD</footer>
    </div>
  </div>
  <div class="modal fade" id="viewMemberModal" tabindex="-1" aria-labelledby="viewMemberTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h2 class="modal-title h5" id="viewMemberTitle">Member</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body" id="viewMemberBody"></div></div></div></div>
  <div class="modal fade" id="editMemberModal" tabindex="-1" aria-labelledby="editMemberTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form class="modal-content" id="editMemberForm"><div class="modal-header"><h2 class="modal-title h5" id="editMemberTitle">Edit member</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><input type="hidden" name="memberId"><div class="mb-3"><label class="form-label" for="editName">Name</label><input class="form-control" id="editName" name="name" required></div><div class="mb-3"><label class="form-label" for="editEmail">Email</label><input class="form-control" id="editEmail" name="email" type="email" required></div><div class="mb-3"><label class="form-label" for="editPhone">Phone</label><input class="form-control" id="editPhone" name="phone" required></div><div class="mb-3"><label class="form-label" for="editPackage">Package</label><select class="form-select" id="editPackage" name="package"><option>Vision</option><option>Silver</option><option>Gold</option><option>Diamond</option></select></div><div><label class="form-label" for="editStatus">Status</label><select class="form-select" id="editStatus" name="status"><option>Active</option><option>Inactive</option><option>Suspended</option></select></div></div><div class="modal-footer"><button class="btn btn-soft" type="button" data-bs-dismiss="modal">Cancel</button><button class="btn btn-brand" type="submit">Save</button></div></form></div></div></div>
  <div class="modal fade" id="manageMemberModal" tabindex="-1" aria-labelledby="manageMemberTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header">
          <div>
            <h2 class="modal-title h5 mb-0" id="manageMemberTitle">Manage Member</h2>
            <small class="text-muted" id="manageMemberSubtitle"></small>
          </div>
          <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <ul class="nav nav-tabs mb-3" id="manageMemberTabs" role="tablist">
            <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabPvControl" type="button">PV Control</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabMonthlyPv" type="button">Monthly PV</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabWalletAdj" type="button">Wallet &amp; Reserve</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabCommissionsAdj" type="button">Commissions</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabWithdrawalsAdj" type="button">Withdrawals</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabAccountStatus" type="button">Account Status</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabAuditHistory" type="button">Audit Log</button></li>
          </ul>
          <div class="tab-content">
            <div class="tab-pane fade show active" id="tabPvControl">
              <div class="row g-3">
                <div class="col-md-5">
                  <form id="personalPvForm" class="border rounded p-3">
                    <h3 class="h6">Personal PV Adjustment</h3>
                    <p class="small text-muted mb-2">Current Personal PV: <strong id="curPersonalPvDisplay">0</strong></p>
                    <div class="mb-2"><label class="form-label" for="adjPersonalPv">New Personal PV</label><input class="form-control" id="adjPersonalPv" type="number" min="0" required></div>
                    <div class="mb-3"><label class="form-label" for="adjPersonalPvReason">Reason (required)</label><input class="form-control" id="adjPersonalPvReason" required></div>
                    <button class="btn btn-brand btn-sm" type="submit">Update Personal PV</button>
                  </form>
                </div>
                <div class="col-md-7">
                  <form id="networkPvForm" class="border rounded p-3">
                    <h3 class="h6">Network PV Adjustment (Target Member Only)</h3>
                    <p class="small text-muted mb-2">Current PV is after pairing; Cumulative PV is lifetime total. Manual edits do not propagate to uplines or trigger awards.</p>
                    <div class="row g-2 mb-2">
                      <div class="col-6"><label class="form-label" for="adjLeftPv">Current Left PV</label><input class="form-control" id="adjLeftPv" type="number" min="0" required></div>
                      <div class="col-6"><label class="form-label" for="adjRightPv">Current Right PV</label><input class="form-control" id="adjRightPv" type="number" min="0" required></div>
                      <div class="col-6"><label class="form-label" for="adjCumLeftPv">Cumulative Left PV</label><input class="form-control" id="adjCumLeftPv" type="number" min="0" required></div>
                      <div class="col-6"><label class="form-label" for="adjCumRightPv">Cumulative Right PV</label><input class="form-control" id="adjCumRightPv" type="number" min="0" required></div>
                    </div>
                    <div class="mb-3"><label class="form-label" for="adjNetworkPvReason">Reason (required)</label><input class="form-control" id="adjNetworkPvReason" required></div>
                    <button class="btn btn-brand btn-sm" type="submit">Update Network PV</button>
                  </form>
                </div>
              </div>
            </div>
            <div class="tab-pane fade" id="tabMonthlyPv">
              <form id="monthlyPvForm" class="border rounded p-3">
                <div class="row g-2 align-items-end mb-3">
                  <div class="col-md-4"><label class="form-label" for="adjMonthlyPeriod">Calendar Month (YYYY-MM)</label><input class="form-control" id="adjMonthlyPeriod" type="month" required></div>
                  <div class="col-md-3"><button class="btn btn-soft btn-sm" type="button" id="loadMonthlyPeriodBtn">Load Month</button></div>
                  <div class="col-md-5"><div class="small text-muted">Calculated Lesser-Leg PV: <strong id="monthlyLesserPreview">0</strong></div></div>
                </div>
                <div class="row g-2 mb-2">
                  <div class="col-md-6"><label class="form-label" for="adjMonthlyLeft">Monthly Left PV</label><input class="form-control" id="adjMonthlyLeft" type="number" min="0" required></div>
                  <div class="col-md-6"><label class="form-label" for="adjMonthlyRight">Monthly Right PV</label><input class="form-control" id="adjMonthlyRight" type="number" min="0" required></div>
                </div>
                <div class="mb-3"><label class="form-label" for="adjMonthlyReason">Reason (required)</label><input class="form-control" id="adjMonthlyReason" required></div>
                <button class="btn btn-brand btn-sm" type="submit">Save Monthly PV</button>
              </form>
            </div>
            <div class="tab-pane fade" id="tabWalletAdj">
              <form id="walletAdjForm" class="border rounded p-3">
                <p class="small text-muted mb-2">Available Wallet: <strong id="curAvailBalDisplay">₦0</strong> · Eagle Lands Reserve: <strong id="curEagleBalDisplay">₦0</strong></p>
                <div class="row g-2 mb-2">
                  <div class="col-md-4"><label class="form-label" for="adjWalletBucket">Wallet</label><select class="form-select" id="adjWalletBucket"><option value="available">Available Balance</option><option value="eagle_lands">Eagle Lands Reserve</option></select></div>
                  <div class="col-md-4"><label class="form-label" for="adjWalletDir">Direction</label><select class="form-select" id="adjWalletDir"><option value="credit">Credit (+)</option><option value="debit">Debit (-)</option></select></div>
                  <div class="col-md-4"><label class="form-label" for="adjWalletAmt">Amount (₦)</label><input class="form-control" id="adjWalletAmt" type="number" min="0.01" step="0.01" required></div>
                </div>
                <div class="mb-3"><label class="form-label" for="adjWalletReason">Explanation (required)</label><input class="form-control" id="adjWalletReason" required></div>
                <button class="btn btn-brand btn-sm" type="submit">Apply Wallet Adjustment</button>
              </form>
            </div>
            <div class="tab-pane fade" id="tabCommissionsAdj">
              <form id="commAdjForm" class="border rounded p-3 mb-3">
                <h3 class="h6">Compensating Commission Adjustment</h3>
                <p class="small text-muted mb-2">Creates a compensating adjustment record and updates wallet balance without altering historical paid rows.</p>
                <div class="row g-2 mb-2">
                  <div class="col-md-4"><label class="form-label" for="adjCommRefId">Reference Commission ID (optional)</label><input class="form-control" id="adjCommRefId" type="number" min="1"></div>
                  <div class="col-md-4"><label class="form-label" for="adjCommAmt">Amount Delta (₦, + or -)</label><input class="form-control" id="adjCommAmt" type="number" step="0.01" value="0"></div>
                  <div class="col-md-4"><label class="form-label" for="adjCommPv">PV Delta (+ or -)</label><input class="form-control" id="adjCommPv" type="number" value="0"></div>
                </div>
                <div class="mb-3"><label class="form-label" for="adjCommReason">Reason (required)</label><input class="form-control" id="adjCommReason" required></div>
                <button class="btn btn-brand btn-sm" type="submit">Post Compensating Adjustment</button>
              </form>
              <div class="table-wrap"><table class="data"><thead><tr><th>ID</th><th>Date</th><th>Type</th><th>Source</th><th>PV</th><th>Amount</th><th>Status</th></tr></thead><tbody id="manageCommBody"></tbody></table></div>
            </div>
            <div class="tab-pane fade" id="tabWithdrawalsAdj">
              <p class="small text-muted">Only <strong>Pending</strong> withdrawals can be edited. Approved/Paid/Rejected withdrawals are locked.</p>
              <div class="table-wrap"><table class="data"><thead><tr><th>ID</th><th>Date</th><th>Cash</th><th>Reserve</th><th>Bank</th><th>Status</th><th>Edit Pending Cash</th></tr></thead><tbody id="manageWdBody"></tbody></table></div>
            </div>
            <div class="tab-pane fade" id="tabAccountStatus">
              <form id="memberStatusActionForm" class="border rounded p-3 mb-3">
                <p class="small text-muted mb-2">Deactivation blocks login and active member requests while preserving all financial, commission, sponsor, and placement records.</p>
                <p class="mb-2">Current status: <strong id="manageCurrentStatus"></strong></p>
                <div class="mb-3"><label class="form-label" for="statusActionReason">Reason (required)</label><input class="form-control" id="statusActionReason" required></div>
                <button class="btn btn-reject btn-sm" type="submit" id="btnToggleDeactivate">Deactivate Account</button>
              </form>
              <div class="border border-danger-subtle rounded p-3">
                <h3 class="h6 text-danger mb-2">Archive or Delete Member</h3>
                <p class="small text-muted mb-2"><strong>Archive Member</strong> permanently disables login and new transactions while preserving all financial, commission, withdrawal, and network history. <strong>Permanently Delete</strong> is only permitted for accounts with zero downlines and zero financial history.</p>
                <div class="mb-3"><label class="form-label" for="deleteArchiveReason">Archive / Deletion Reason (required)</label><input class="form-control" id="deleteArchiveReason" placeholder="Enter reason for archiving or deleting this member"></div>
                <div class="d-flex flex-wrap gap-2">
                  <button class="btn btn-reject btn-sm" type="button" id="btnArchiveMember">Archive Member</button>
                  <button class="btn btn-outline-danger btn-sm" type="button" id="btnDeleteMember">Permanently Delete</button>
                </div>
              </div>
            </div>
            <div class="tab-pane fade" id="tabAuditHistory">
              <div class="table-wrap"><table class="data"><thead><tr><th>When</th><th>Admin</th><th>Action</th><th>Entity</th><th>Before</th><th>After</th><th>Reason</th></tr></thead><tbody id="manageAuditBody"></tbody></table></div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
  <div class="modal fade" id="confirmModal" tabindex="-1" aria-labelledby="confirmTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h2 class="modal-title h5" id="confirmTitle">Confirm</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><p id="confirmText"></p></div><div class="modal-footer"><button class="btn btn-soft" type="button" data-bs-dismiss="modal">Cancel</button><button class="btn btn-brand" type="button" id="confirmYes">Confirm</button></div></div></div></div>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script src="../assets/js/main.js"></script>
  <script src="../assets/js/admin.js?v=<?= filemtime(__DIR__ . '/../assets/js/admin.js') ?>"></script>
</body>
</html>
