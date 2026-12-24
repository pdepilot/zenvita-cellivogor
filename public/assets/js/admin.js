(function () {
  "use strict";

  var Z = window.Zenvita;
  if (!Z) {
    return;
  }

  var office = {
    members: [],
    commissions: [],
    withdrawals: [],
    transactions: [],
    packages: [],
    settings: {},
    stats: {},
    growth: { labels: [], values: [] },
    activity: [],
    tree: null
  };

  function postJson(url, body) {
    var headers = { "Content-Type": "application/json" };
    if (office && office.csrfToken) {
      headers["X-CSRF-Token"] = office.csrfToken;
    }
    return fetch(url, {
      method: "POST",
      credentials: "same-origin",
      headers: headers,
      body: JSON.stringify(body)
    }).then(function (res) {
      return res.json();
    });
  }

  function paginate(items, page, perPage) {
    var totalPages = Math.max(1, Math.ceil(items.length / perPage) || 1);
    var current = Math.min(Math.max(page, 1), totalPages);
    var start = (current - 1) * perPage;
    return { rows: items.slice(start, start + perPage), current: current, totalPages: totalPages, total: items.length, start: start };
  }

  function renderPager(container, state, onPage) {
    if (!state.total) {
      container.innerHTML = "";
      return;
    }
    container.innerHTML = "<span>Showing " + (state.start + 1) + "–" + Math.min(state.start + state.rows.length, state.total) + " of " + state.total + "</span><div class='d-flex gap-2'><button type='button' class='btn btn-soft btn-sm' data-dir='prev'>Previous</button><span class='align-self-center'>Page " + state.current + " of " + state.totalPages + "</span><button type='button' class='btn btn-soft btn-sm' data-dir='next'>Next</button></div>";
    container.querySelector("[data-dir='prev']").disabled = state.current === 1;
    container.querySelector("[data-dir='next']").disabled = state.current === state.totalPages;
    container.querySelectorAll("button").forEach(function (button) {
      button.addEventListener("click", function () {
        onPage(state.current + (button.getAttribute("data-dir") === "next" ? 1 : -1));
      });
    });
  }

  function confirmAction(title, text, onYes) {
    document.getElementById("confirmTitle").textContent = title;
    document.getElementById("confirmText").textContent = text;
    var modal = bootstrap.Modal.getOrCreateInstance(document.getElementById("confirmModal"));
    document.getElementById("confirmYes").onclick = function () {
      modal.hide();
      onYes();
    };
    modal.show();
  }

  function initShell() {
    var menu = document.getElementById("notifyMenu");
    if (!menu) {
      return;
    }
    var pending = office.stats.pending || 0;
    menu.innerHTML = '<div class="notify-item"><strong>Pending withdrawals</strong><p>' + pending + (pending === 1 ? " request is" : " requests are") + ' waiting in the database.</p></div><button type="button" class="btn btn-soft btn-sm w-100" id="markRead">Mark as read</button>';
    document.getElementById("markRead").addEventListener("click", function () {
      var dot = document.getElementById("notifyDot");
      if (dot) {
        dot.classList.add("is-hidden");
      }
      Z.showToast("Notifications marked as read.");
    });
  }

  function initDashboard() {
    if (!document.getElementById("statMembers")) {
      return;
    }
    var stats = office.stats;
    document.getElementById("statMembers").textContent = String(stats.members || 0);
    document.getElementById("statActive").textContent = String(stats.active || 0);
    document.getElementById("statPv").textContent = Number(stats.pv || 0).toLocaleString("en-NG");
    var cumLeftEl = document.getElementById("statCumLeftPv");
    if (cumLeftEl) {
      cumLeftEl.textContent = Number(stats.cumulativeLeftPv || 0).toLocaleString("en-NG");
    }
    var cumRightEl = document.getElementById("statCumRightPv");
    if (cumRightEl) {
      cumRightEl.textContent = Number(stats.cumulativeRightPv || 0).toLocaleString("en-NG");
    }
    document.getElementById("statCommissions").textContent = Z.formatNaira(stats.commissions || 0);
    document.getElementById("statPending").textContent = String(stats.pending || 0);
    document.getElementById("statTransactions").textContent = String(stats.transactions || 0);
    document.getElementById("recentActivity").innerHTML = (office.activity.length ? office.activity : ["No account activity yet."]).map(function (item) {
      return "<li><i></i><span>" + Z.escapeHtml(item) + "</span></li>";
    }).join("");
    var awardsMeta = office.pvAwards || {};
    var activeAwardsEl = document.getElementById("statActiveAwards");
    if (activeAwardsEl) {
      activeAwardsEl.textContent = String(awardsMeta.activeCount || 0);
    }
    var grantsBody = document.getElementById("adminHomeAwardGrants");
    if (grantsBody) {
      var grants = awardsMeta.recentGrants || [];
      grantsBody.innerHTML = grants.length
        ? grants.map(function (row) {
          return "<tr><td>" + Z.escapeHtml(row.when || "") + "</td><td>" + Z.escapeHtml(row.member || "") + "</td><td>" + Z.escapeHtml(row.title || "") + "</td><td>" + Z.formatNaira(row.cashAmount || 0) + "</td><td>" + Z.escapeHtml(row.materialPrize || "—") + "</td></tr>";
        }).join("")
        : '<tr><td colspan="5">No award grants yet.</td></tr>';
    }
    if (typeof Chart === "undefined") {
      return;
    }
    var growth = office.growth || { labels: [], values: [] };
    new Chart(document.getElementById("adminGrowthChart"), {
      type: "line",
      data: { labels: growth.labels, datasets: [{ label: "Members added", data: growth.values, borderColor: "#1f7a4d", tension: 0.35, fill: false }] },
      options: { responsive: true, maintainAspectRatio: false }
    });
    new Chart(document.getElementById("adminCommissionChart"), {
      type: "bar",
      data: { labels: ["Direct", "Indirect", "Pairing", "Upgrade"], datasets: [{ data: stats.mix || [0, 0, 0, 0], backgroundColor: ["#0e3b2e", "#1f7a4d", "#8c6e2f", "#b8923a"], borderRadius: 8 }] },
      options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
    });
  }

  function initMembers() {
    var body = document.getElementById("adminMemberBody");
    if (!body) {
      return;
    }
    var page = 1;
    function members() {
      return (office.members || []).slice().sort(function (a, b) {
        var aTime = Date.parse(a.joinedAt || a.joined || "") || 0;
        var bTime = Date.parse(b.joinedAt || b.joined || "") || 0;
        if (aTime !== bTime) {
          return bTime - aTime;
        }
        return String(b.id || "").localeCompare(String(a.id || ""));
      });
    }
    function paint() {
      var query = document.getElementById("memberSearch").value.trim().toLowerCase();
      var status = document.getElementById("memberStatus").value;
      var selected = document.getElementById("memberPackage").value;
      var rows = members().filter(function (member) {
        var text = (member.name + " " + member.email + " " + member.phone + " " + member.id + " " + (member.placementId || "")).toLowerCase();
        return text.indexOf(query) !== -1 && (!status || member.status === status) && (!selected || member.package === selected);
      });
      var state = paginate(rows, page, 8);
      page = state.current;
      body.innerHTML = state.rows.map(function (member) {
        var mPv = member.monthlyPv || { left: 0, right: 0, lesser: 0 };
        var statusLabel = member.archivedAt ? "Archived" : (member.deactivatedAt ? "Deactivated" : member.status);
        var statusBadge = '<span class="' + Z.statusClass(member.status) + '">' + Z.escapeHtml(statusLabel) + "</span>";
        return "<tr><td>" + Z.escapeHtml(member.id) + '</td><td><span class="name-with-face"><span class="person-face" aria-hidden="true">' + Z.humanFace() + '</span>' + Z.escapeHtml(member.name) + "</span></td><td><div>" + Z.escapeHtml(member.email) + "</div><small class='text-muted'>" + Z.escapeHtml(member.phone) + "</small></td><td><div>" + Z.escapeHtml(member.placementId || member.parent || "—") + "</div><small class='text-muted'>" + Z.escapeHtml(member.placementSide || member.position || "—") + "</small></td><td>" + Z.escapeHtml(member.package) + "</td><td>" + member.pv + "</td><td>" + Number(member.leftPv || 0) + " / " + Number(member.rightPv || 0) + "</td><td>" + Number(member.cumulativeLeftPv || 0) + " / " + Number(member.cumulativeRightPv || 0) + "</td><td>" + Number(mPv.left || 0) + " / " + Number(mPv.right || 0) + " / <strong>" + Number(mPv.lesser || 0) + "</strong></td><td><div>" + Z.formatNaira(member.availableBalance || 0) + "</div><small class='text-muted'>Res: " + Z.formatNaira(member.eagleLandsBalance || 0) + "</small></td><td>" + statusBadge + "</td><td>" + Z.escapeHtml(member.joined) + '</td><td><div class="action-row"><button class="btn btn-brand btn-sm" data-manage="' + Z.escapeHtml(member.id) + '">Manage</button><button class="btn btn-soft btn-sm" data-view="' + Z.escapeHtml(member.id) + '">View</button><button class="btn btn-soft btn-sm" data-edit="' + Z.escapeHtml(member.id) + '">Edit</button></div></td></tr>';
      }).join("");
      document.getElementById("memberEmpty").hidden = state.total > 0;
      document.getElementById("memberTableWrap").hidden = state.total === 0;
      renderPager(document.getElementById("memberPager"), state, function (next) { page = next; paint(); });
    }
    var activeManagedCode = null;
    function loadManageModal(code, period) {
      activeManagedCode = code;
      var qPeriod = period || document.getElementById("adjMonthlyPeriod").value || new Date().toISOString().slice(0, 7);
      fetch("../api/admin-member-manage.php?memberCode=" + encodeURIComponent(code) + "&period=" + encodeURIComponent(qPeriod), { credentials: "same-origin" })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.ok) {
            Z.showToast((data && data.error) || "Could not load member details.", "error");
            return;
          }
          var m = data.member;
          document.getElementById("manageMemberTitle").textContent = m.name + " (" + m.memberCode + ")";
          document.getElementById("manageMemberSubtitle").textContent = "Sponsor: " + m.sponsorCode + " · Placement ID: " + m.placementId + " (" + m.placementSide + ") · Package: " + (m.package || "—");
          document.getElementById("curPersonalPvDisplay").textContent = String(m.personalPv);
          document.getElementById("adjPersonalPv").value = String(m.personalPv);
          document.getElementById("adjLeftPv").value = String(m.leftPv);
          document.getElementById("adjRightPv").value = String(m.rightPv);
          document.getElementById("adjCumLeftPv").value = String(m.cumulativeLeftPv);
          document.getElementById("adjCumRightPv").value = String(m.cumulativeRightPv);
          document.getElementById("adjMonthlyPeriod").value = m.monthlyPv.period;
          document.getElementById("adjMonthlyLeft").value = String(m.monthlyPv.left);
          document.getElementById("adjMonthlyRight").value = String(m.monthlyPv.right);
          document.getElementById("monthlyLesserPreview").textContent = String(m.monthlyPv.lesser);
          document.getElementById("curAvailBalDisplay").textContent = Z.formatNaira(m.availableBalance);
          document.getElementById("curEagleBalDisplay").textContent = Z.formatNaira(m.eagleLandsBalance);
          var isArch = Boolean(m.archivedAt);
          var isDeact = m.status === "suspended";
          document.getElementById("manageCurrentStatus").textContent = isArch
            ? "Archived (" + m.archivedAt + ")"
            : (isDeact ? (m.deactivatedAt ? "Deactivated (" + m.deactivatedAt + ")" : "Suspended") : m.status);
          var toggleBtn = document.getElementById("btnToggleDeactivate");
          toggleBtn.disabled = isArch;
          toggleBtn.textContent = isDeact ? "Reactivate Account" : "Deactivate Account";
          toggleBtn.className = isDeact ? "btn btn-brand btn-sm" : "btn btn-reject btn-sm";
          toggleBtn.setAttribute("data-target-active", isDeact ? "1" : "0");
          var archiveBtn = document.getElementById("btnArchiveMember");
          if (archiveBtn) {
            archiveBtn.disabled = isArch;
            archiveBtn.textContent = isArch ? "Already Archived" : "Archive Member";
          }
          var delReasonEl = document.getElementById("deleteArchiveReason");
          if (delReasonEl) { delReasonEl.value = ""; }

          document.getElementById("manageCommBody").innerHTML = (data.commissions || []).map(function (c) {
            return "<tr><td>" + Number(c.id) + "</td><td>" + Z.escapeHtml(c.earned_on) + "</td><td>" + Z.escapeHtml(c.commission_type) + "</td><td>" + Z.escapeHtml(c.source_label) + "</td><td>" + Number(c.pv) + "</td><td>" + Z.formatNaira(c.amount) + "</td><td>" + Z.escapeHtml(c.status) + "</td></tr>";
          }).join("") || '<tr><td colspan="7">No commissions yet.</td></tr>';

          document.getElementById("manageWdBody").innerHTML = (data.withdrawals || []).map(function (w) {
            var editCell = w.status === "Pending"
              ? '<div class="d-flex gap-1"><input type="number" step="0.01" min="1" class="form-control form-control-sm" style="width:110px" data-wd-input="' + Number(w.id) + '" value="' + Number(w.amount) + '"><button type="button" class="btn btn-brand btn-sm" data-wd-save="' + Number(w.id) + '">Save</button></div>'
              : '<span class="text-muted small">Locked (' + Z.escapeHtml(w.status) + ')</span>';
            return "<tr><td>" + Number(w.id) + "</td><td>" + Z.escapeHtml(w.requested_on) + "</td><td>" + Z.formatNaira(w.amount) + "</td><td>" + Z.formatNaira(w.reserved_amount || 0) + "</td><td>" + Z.escapeHtml(w.bank_name + " " + w.account_number) + "</td><td>" + Z.escapeHtml(w.status) + "</td><td>" + editCell + "</td></tr>";
          }).join("") || '<tr><td colspan="7">No withdrawals yet.</td></tr>';

          document.getElementById("manageAuditBody").innerHTML = (data.auditLogs || []).map(function (a) {
            return "<tr><td>" + Z.escapeHtml(a.created_at) + "</td><td>" + Z.escapeHtml(a.admin_username || "admin") + "</td><td>" + Z.escapeHtml(a.action_type) + "</td><td>" + Z.escapeHtml((a.entity_type || "") + " #" + (a.entity_id || "")) + "</td><td><small>" + Z.escapeHtml(a.before_json || "—") + "</small></td><td><small>" + Z.escapeHtml(a.after_json || "—") + "</small></td><td>" + Z.escapeHtml(a.reason || "") + "</td></tr>";
          }).join("") || '<tr><td colspan="7">No audit records yet.</td></tr>';

          bootstrap.Modal.getOrCreateInstance(document.getElementById("manageMemberModal")).show();
        }).catch(function () {
          Z.showToast("Failed to load member management details.", "error");
        });
    }

    function submitManageAction(payload, onDone) {
      payload.memberCode = activeManagedCode;
      postJson("../api/admin-member-manage.php", payload).then(function (res) {
        if (!res || !res.ok) {
          Z.showToast((res && res.error) || "Adjustment failed.", "error");
          return;
        }
        Z.showToast("Saved and audited.");
        if (onDone) { onDone(); }
        reloadOffice().then(function () { paint(); });
        loadManageModal(activeManagedCode);
      }).catch(function () {
        Z.showToast("Server did not respond.", "error");
      });
    }

    body.addEventListener("click", function (event) {
      var manage = event.target.closest("[data-manage]");
      var view = event.target.closest("[data-view]");
      var edit = event.target.closest("[data-edit]");
      var list = members();
      if (manage) {
        loadManageModal(manage.getAttribute("data-manage"));
        return;
      }
      if (view) {
        var person = list.filter(function (item) { return item.id === view.getAttribute("data-view"); })[0];
        var mPv = person.monthlyPv || { left: 0, right: 0, lesser: 0 };
        document.getElementById("viewMemberBody").innerHTML = [
          ["Member ID", person.id],
          ["Name", person.name],
          ["Email", person.email],
          ["Phone", person.phone],
          ["Package", person.package],
          ["Personal PV", person.pv],
          ["Network PV (L / R)", (person.leftPv || 0) + " / " + (person.rightPv || 0)],
          ["Cumulative PV (L / R)", (person.cumulativeLeftPv || 0) + " / " + (person.cumulativeRightPv || 0)],
          ["Monthly PV (L / R / Lesser)", mPv.left + " / " + mPv.right + " / " + mPv.lesser],
          ["Available Wallet", Z.formatNaira(person.availableBalance || 0)],
          ["Eagle Lands Reserve", Z.formatNaira(person.eagleLandsBalance || 0)],
          ["Status", person.deactivatedAt ? "Deactivated" : person.status],
          ["Join date", person.joined],
          ["Sponsor", person.sponsor],
          ["Placement ID", person.placementId || person.parent || "—"],
          ["Placement Side", person.placementSide || person.position || "—"]
        ].map(function (pair) {
          return "<p class='mb-1'><strong>" + pair[0] + ":</strong> " + Z.escapeHtml(pair[1] == null ? "—" : pair[1]) + "</p>";
        }).join("");
        bootstrap.Modal.getOrCreateInstance(document.getElementById("viewMemberModal")).show();
      }
      if (edit) {
        var current = list.filter(function (item) { return item.id === edit.getAttribute("data-edit"); })[0];
        var form = document.getElementById("editMemberForm");
        form.memberId.value = current.id;
        form.name.value = current.name;
        form.email.value = current.email;
        form.phone.value = current.phone;
        form.package.value = current.package;
        form.status.value = current.status;
        bootstrap.Modal.getOrCreateInstance(document.getElementById("editMemberModal")).show();
      }
    });

    var pPvForm = document.getElementById("personalPvForm");
    if (pPvForm) {
      pPvForm.addEventListener("submit", function (e) {
        e.preventDefault();
        submitManageAction({ action: "adjust_personal_pv", personalPv: Number(document.getElementById("adjPersonalPv").value), reason: document.getElementById("adjPersonalPvReason").value.trim() });
      });
    }
    var nPvForm = document.getElementById("networkPvForm");
    if (nPvForm) {
      nPvForm.addEventListener("submit", function (e) {
        e.preventDefault();
        submitManageAction({
          action: "adjust_network_pv",
          leftPv: Number(document.getElementById("adjLeftPv").value),
          rightPv: Number(document.getElementById("adjRightPv").value),
          cumulativeLeftPv: Number(document.getElementById("adjCumLeftPv").value),
          cumulativeRightPv: Number(document.getElementById("adjCumRightPv").value),
          reason: document.getElementById("adjNetworkPvReason").value.trim()
        });
      });
    }
    var mPvForm = document.getElementById("monthlyPvForm");
    if (mPvForm) {
      ["adjMonthlyLeft", "adjMonthlyRight"].forEach(function (id) {
        document.getElementById(id).addEventListener("input", function () {
          var l = Math.max(0, Number(document.getElementById("adjMonthlyLeft").value || 0));
          var r = Math.max(0, Number(document.getElementById("adjMonthlyRight").value || 0));
          document.getElementById("monthlyLesserPreview").textContent = String(Math.min(l, r));
        });
      });
      document.getElementById("loadMonthlyPeriodBtn").addEventListener("click", function () {
        if (activeManagedCode) { loadManageModal(activeManagedCode, document.getElementById("adjMonthlyPeriod").value); }
      });
      mPvForm.addEventListener("submit", function (e) {
        e.preventDefault();
        submitManageAction({
          action: "adjust_monthly_pv",
          period: document.getElementById("adjMonthlyPeriod").value,
          leftPv: Number(document.getElementById("adjMonthlyLeft").value),
          rightPv: Number(document.getElementById("adjMonthlyRight").value),
          reason: document.getElementById("adjMonthlyReason").value.trim()
        });
      });
    }
    var wAdjForm = document.getElementById("walletAdjForm");
    if (wAdjForm) {
      wAdjForm.addEventListener("submit", function (e) {
        e.preventDefault();
        submitManageAction({
          action: "adjust_wallet",
          bucket: document.getElementById("adjWalletBucket").value,
          direction: document.getElementById("adjWalletDir").value,
          amount: Number(document.getElementById("adjWalletAmt").value),
          reason: document.getElementById("adjWalletReason").value.trim()
        });
      });
    }
    var cAdjForm = document.getElementById("commAdjForm");
    if (cAdjForm) {
      cAdjForm.addEventListener("submit", function (e) {
        e.preventDefault();
        var refId = Number(document.getElementById("adjCommRefId").value || 0);
        submitManageAction({
          action: "adjust_commission",
          commissionId: refId > 0 ? refId : null,
          amountDelta: Number(document.getElementById("adjCommAmt").value || 0),
          pvDelta: Number(document.getElementById("adjCommPv").value || 0),
          reason: document.getElementById("adjCommReason").value.trim()
        });
      });
    }
    var wdBodyEl = document.getElementById("manageWdBody");
    if (wdBodyEl) {
      wdBodyEl.addEventListener("click", function (e) {
        var saveBtn = e.target.closest("[data-wd-save]");
        if (!saveBtn) { return; }
        var wdId = Number(saveBtn.getAttribute("data-wd-save"));
        var input = wdBodyEl.querySelector('[data-wd-input="' + wdId + '"]');
        var reason = window.prompt("Enter reason for editing pending withdrawal #" + wdId + ":");
        if (!reason || !reason.trim()) { return; }
        submitManageAction({
          action: "edit_pending_withdrawal",
          withdrawalId: wdId,
          amount: Number(input.value),
          reason: reason.trim()
        });
      });
    }
    var statusForm = document.getElementById("memberStatusActionForm");
    if (statusForm) {
      statusForm.addEventListener("submit", function (e) {
        e.preventDefault();
        var toActive = document.getElementById("btnToggleDeactivate").getAttribute("data-target-active") === "1";
        submitManageAction({
          action: toActive ? "reactivate_member" : "deactivate_member",
          reason: document.getElementById("statusActionReason").value.trim()
        });
      });
    }
    var btnArchiveMember = document.getElementById("btnArchiveMember");
    if (btnArchiveMember) {
      btnArchiveMember.addEventListener("click", function () {
        var reasonEl = document.getElementById("deleteArchiveReason");
        var reason = reasonEl ? reasonEl.value.trim() : "";
        if (!reason) {
          Z.showToast("Enter a reason before archiving this member.", "error");
          return;
        }
        confirmAction(
          "Archive Member",
          "Archive member " + (activeManagedCode || "") + "? This disables login and new transactions while preserving all financial, commission, withdrawal, and network history.",
          function () {
            submitManageAction({ action: "archive_member", reason: reason });
          }
        );
      });
    }
    var btnDeleteMember = document.getElementById("btnDeleteMember");
    if (btnDeleteMember) {
      btnDeleteMember.addEventListener("click", function () {
        var reasonEl = document.getElementById("deleteArchiveReason");
        var reason = reasonEl ? reasonEl.value.trim() : "";
        if (!reason) {
          Z.showToast("Enter a reason before deleting this member.", "error");
          return;
        }
        confirmAction(
          "Permanently Delete Member",
          "Permanently delete member " + (activeManagedCode || "") + "? This is only permitted if the member has zero downlines and zero financial history.",
          function () {
            submitManageAction({ action: "delete_member", reason: reason }, function () {
              bootstrap.Modal.getOrCreateInstance(document.getElementById("manageMemberModal")).hide();
            });
          }
        );
      });
    }
    document.getElementById("editMemberForm").addEventListener("submit", function (event) {
      event.preventDefault();
      var form = event.currentTarget;
      postJson("../api/admin-member.php", {
        memberCode: form.memberId.value,
        name: form.name.value.trim(),
        email: form.email.value.trim(),
        phone: form.phone.value.trim(),
        package: form.package.value,
        status: form.status.value
      }).then(function (payload) {
        if (!payload.ok) {
          Z.showToast(payload.error || "The member could not be updated.", "error");
          return;
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById("editMemberModal")).hide();
        return reloadOffice().then(function () {
          paint();
          Z.showToast("Member updated.");
        });
      }).catch(function () {
        Z.showToast("The member server did not respond.", "error");
      });
    });
    var addForm = document.getElementById("adminAddUserForm");
    if (addForm) {
      var adminPlacementInput = document.getElementById("adminPlacementId");
      var adminPlacementPreview = document.getElementById("adminPlacementPreview");
      if (adminPlacementInput && adminPlacementPreview) {
        adminPlacementInput.addEventListener("blur", function () {
          var val = adminPlacementInput.value.trim();
          if (!val) {
            adminPlacementPreview.textContent = "Leave blank to place under the sponsor.";
            adminPlacementPreview.className = "text-muted small mb-0";
            return;
          }
          fetch("../api/placement-lookup.php?code=" + encodeURIComponent(val), { credentials: "same-origin" })
            .then(function (r) { return r.json(); })
            .then(function (res) {
              if (res && res.ok) {
                adminPlacementPreview.textContent = "Placement member: " + res.name + " (" + res.memberCode + ")";
                adminPlacementPreview.className = "text-success small mb-0";
              } else {
                adminPlacementPreview.textContent = (res && res.error) || "Placement ID not found.";
                adminPlacementPreview.className = "text-danger small mb-0";
              }
            })
            .catch(function () {});
        });
      }
      addForm.addEventListener("submit", function (event) {
        event.preventDefault();
        Z.clearFormErrors(addForm);
        var username = addForm.username.value.trim();
        var password = addForm.password.value;
        var confirmPassword = addForm.confirmPassword ? addForm.confirmPassword.value : "";
        var sideNode = addForm.querySelector("input[name='side']:checked");
        var side = sideNode ? sideNode.value : (addForm.side ? addForm.side.value : "left");
        var terms = addForm.terms ? addForm.terms.checked : true;
        var valid = true;
        if (!addForm.firstName.value.trim()) {
          Z.setFieldError(addForm.firstName, "Enter the first name.");
          valid = false;
        }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(addForm.email.value.trim())) {
          Z.setFieldError(addForm.email, "Enter a valid email address.");
          valid = false;
        }
        if (Z.digitsOnly(addForm.phone.value).length < 10) {
          Z.setFieldError(addForm.phone, "Enter a phone number with at least 10 digits.");
          valid = false;
        }
        if (!/^[A-Za-z0-9._-]{3,60}$/.test(username)) {
          Z.setFieldError(addForm.username, "Use at least 3 letters or numbers.");
          valid = false;
        }
        if (password.length < 8) {
          Z.setFieldError(addForm.password, "Use at least 8 characters.");
          valid = false;
        }
        if (addForm.confirmPassword && password !== confirmPassword) {
          Z.setFieldError(addForm.confirmPassword, "Passwords do not match.");
          valid = false;
        }
        if (addForm.terms && !terms) {
          Z.setFieldError(addForm.terms, "Please accept the terms to continue.");
          valid = false;
        }
        if (!addForm.package.value) {
          Z.setFieldError(addForm.package, "Choose a package.");
          valid = false;
        }
        if (!valid) {
          Z.showToast("Please correct the highlighted fields.", "error");
          return;
        }
        var button = document.getElementById("adminRegisterSubmitBtn") || addForm.querySelector("[type='submit']");
        button.disabled = true;
        postJson("../api/add-user.php", {
          firstName: addForm.firstName.value.trim(),
          lastName: addForm.lastName.value.trim(),
          email: addForm.email.value.trim(),
          phone: addForm.phone.value.trim(),
          username: username,
          password: password,
          package: addForm.package.value,
          sponsor: addForm.sponsor.value.trim(),
          placementId: addForm.placementId ? addForm.placementId.value.trim() : "",
          side: side
        }).then(function (payload) {
          button.disabled = false;
          if (!payload.ok) {
            Z.showToast(payload.error || "The account could not be created.", "error");
            return;
          }
          addForm.reset();
          if (addForm.querySelector("#adminSideLeft")) {
            addForm.querySelector("#adminSideLeft").checked = true;
          }
          if (addForm.terms) {
            addForm.terms.checked = true;
          }
          return reloadOffice().then(function () {
            paint();
            fillPackageSelects();
            Z.showToast(payload.username + " can sign in with the password you set.");
          });
        }).catch(function () {
          button.disabled = false;
          Z.showToast("The account server did not respond.", "error");
        });
      });
    }
    ["memberSearch", "memberStatus", "memberPackage"].forEach(function (id) {
      document.getElementById(id).addEventListener("input", function () { page = 1; paint(); });
    });
    paint();
  }

  function initNetwork() {
    var mount = document.getElementById("adminTree");
    if (!mount) {
      return;
    }
    function byId(id) {
      return office.members.filter(function (member) { return member.id === id; })[0];
    }
    var tree = office.tree;
    function show(id) {
      var member = byId(id);
      document.getElementById("adminInspector").innerHTML = [
        ["Sponsor", member.sponsor],
        ["Placement ID", member.placementId || member.parent || "—"],
        ["Placement Side", member.placementSide || member.position || "—"],
        ["Generation", member.generation],
        ["Left PV", member.leftPv],
        ["Right PV", member.rightPv],
        ["Status", member.status],
        ["Package", member.package]
      ].map(function (field) {
        return "<div><dt>" + field[0] + "</dt><dd>" + Z.escapeHtml(field[1]) + "</dd></div>";
      }).join("");
    }
    if (!tree || !tree.id) {
      mount.innerHTML = '<p class="mb-0">No members are stored yet.</p>';
      return;
    }
    Z.renderBinaryTree(mount, tree, show);
    show(tree.id);
    document.getElementById("adminTreeSearch").addEventListener("input", function (event) {
      var query = event.target.value.trim().toLowerCase();
      mount.querySelectorAll(".tree-node").forEach(function (button) {
        var member = byId(button.getAttribute("data-id"));
        var match = query && member && (member.name.toLowerCase().indexOf(query) !== -1 || member.id.toLowerCase().indexOf(query) !== -1);
        button.classList.toggle("is-match", !!match);
      });
    });

    var btnPair = document.getElementById("btnRunPairing");
    if (btnPair && !btnPair.dataset.bound) {
      btnPair.dataset.bound = "true";
      btnPair.addEventListener("click", function () {
        btnPair.disabled = true;
        btnPair.textContent = "Processing matches…";
        postJson("../api/admin-pairing.php", {})
          .then(function (data) {
            btnPair.disabled = false;
            btnPair.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i> Process All Pairing Matches';
            if (!data || !data.ok) {
              Z.showToast(data.error || "Pairing processing failed.", "error");
              return;
            }
            var alertBox = document.getElementById("pairingStatusAlert");
            if (alertBox) {
              alertBox.hidden = false;
              if (data.count > 0) {
                alertBox.className = "alert alert-success mt-2 mb-0 py-2";
                alertBox.textContent = "Successfully settled pairing matches for " + data.count + " member(s).";
              } else {
                alertBox.className = "alert alert-info mt-2 mb-0 py-2";
                alertBox.textContent = "No new binary pairing matches found at this time.";
              }
            }
            Z.showToast("Pairing processing complete: " + data.count + " member(s) settled.");
            reloadOffice().then(function (next) {
              if (next && next.ok) {
                office = next;
                initNetwork();
              }
            });
          })
          .catch(function () {
            btnPair.disabled = false;
            btnPair.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i> Process All Pairing Matches';
            Z.showToast("Could not communicate with pairing server.", "error");
          });
      });
    }
  }

  function initCommissions() {
    var body = document.getElementById("adminCommissionBody");
    if (!body) {
      return;
    }
    var page = 1;
    function paint() {
      var query = document.getElementById("adminCommissionSearch").value.trim().toLowerCase();
      var type = document.getElementById("adminCommissionType").value;
      var status = document.getElementById("adminCommissionStatus").value;
      var rows = office.commissions.filter(function (row) {
        var text = (row.member + " " + row.source + " " + row.type).toLowerCase();
        return text.indexOf(query) !== -1 && (!type || row.type === type) && (!status || row.status === status);
      });
      var state = paginate(rows, page, 5);
      page = state.current;
      body.innerHTML = state.rows.map(function (row) {
        return "<tr><td>" + Z.escapeHtml(row.date) + "</td><td>" + Z.escapeHtml(row.member) + "</td><td>" + Z.escapeHtml(row.source) + "</td><td>" + Z.escapeHtml(row.type) + "</td><td>" + Z.escapeHtml(row.package) + "</td><td>" + row.pv + "</td><td>" + Z.formatNaira(row.amount) + '</td><td><span class="' + Z.statusClass(row.status) + '">' + Z.escapeHtml(row.status) + "</span></td></tr>";
      }).join("");
      document.getElementById("adminCommissionEmpty").hidden = state.total > 0;
      document.getElementById("adminCommissionWrap").hidden = state.total === 0;
      renderPager(document.getElementById("adminCommissionPager"), state, function (next) { page = next; paint(); });
    }
    ["adminCommissionSearch", "adminCommissionType", "adminCommissionStatus"].forEach(function (id) {
      document.getElementById(id).addEventListener("input", function () { page = 1; paint(); });
    });
    paint();
  }

  function initWithdrawals() {
    var body = document.getElementById("adminWithdrawalBody");
    if (!body) {
      return;
    }
    var filterMember = document.getElementById("wdFilterMember");
    var filterBatch = document.getElementById("wdFilterBatchDate");
    var filterSource = document.getElementById("wdFilterSource");
    var filterStatus = document.getElementById("wdFilterStatus");
    var batchPanel = document.getElementById("fridayBatchItemsPanel");
    var batchBody = document.getElementById("fridayBatchItemsBody");

    function populateBatchFilter() {
      if (!filterBatch) return;
      var current = filterBatch.value;
      var dates = {};
      (office.withdrawals || []).forEach(function (w) {
        if (w.batchDate) dates[w.batchDate] = true;
      });
      (office.fridayBatchItems || []).forEach(function (it) {
        if (it.batchDate) dates[it.batchDate] = true;
      });
      var sorted = Object.keys(dates).sort().reverse();
      filterBatch.innerHTML = '<option value="">All Dates</option>' + sorted.map(function (d) {
        return '<option value="' + Z.escapeHtml(d) + '">' + Z.escapeHtml(d) + '</option>';
      }).join("");
      if (current && dates[current]) {
        filterBatch.value = current;
      }
    }

    function rows() {
      var list = office.withdrawals || [];
      var q = filterMember ? filterMember.value.trim().toLowerCase() : "";
      var bd = filterBatch ? filterBatch.value : "";
      var src = filterSource ? filterSource.value : "";
      var st = filterStatus ? filterStatus.value : "";
      return list.filter(function (row) {
        if (q) {
          var hay = ((row.member || "") + " " + (row.memberCode || "")).toLowerCase();
          if (hay.indexOf(q) === -1) return false;
        }
        if (bd && row.batchDate !== bd) return false;
        if (src && (row.sourceType || "manual") !== src) return false;
        if (st && row.status !== st) return false;
        return true;
      });
    }

    function paintBatchItems() {
      if (!batchPanel || !batchBody) return;
      var items = office.fridayBatchItems || [];
      var q = filterMember ? filterMember.value.trim().toLowerCase() : "";
      var bd = filterBatch ? filterBatch.value : "";
      var filtered = items.filter(function (it) {
        if (q) {
          var hay = ((it.member || "") + " " + (it.memberCode || "")).toLowerCase();
          if (hay.indexOf(q) === -1) return false;
        }
        if (bd && it.batchDate !== bd) return false;
        return true;
      });
      if (filtered.length < 1) {
        batchPanel.hidden = true;
        return;
      }
      batchPanel.hidden = false;
      batchBody.innerHTML = filtered.map(function (it) {
        var stClass = it.status === "Completed" ? "status-pill is-active" : (it.status === "Insufficient Balance" || it.status === "Failed" || it.status === "Rejected" ? "status-pill is-rejected" : "status-pill is-pending");
        return "<tr>" +
          "<td>" + Z.escapeHtml(it.batchDate) + "</td>" +
          "<td><strong>" + Z.escapeHtml(it.member) + "</strong><br><small class=\"text-muted\">" + Z.escapeHtml(it.memberCode || "") + "</small></td>" +
          "<td>" + Z.formatNaira(it.grossAmount || 0) + "</td>" +
          "<td>" + Z.formatNaira(it.feeAmount || 0) + "</td>" +
          "<td>" + Z.formatNaira(it.netAmount || 0) + "</td>" +
          "<td>" + Z.formatNaira(it.cashAmount || 0) + "</td>" +
          "<td>" + Z.formatNaira(it.reservedAmount || 0) + "</td>" +
          '<td><span class="' + stClass + '">' + Z.escapeHtml(it.status) + "</span></td>" +
          "<td><small>" + Z.escapeHtml(it.reason || "—") + "</small></td>" +
          "</tr>";
      }).join("");
    }

    function paint() {
      populateBatchFilter();
      var list = rows();
      if (list.length < 1) {
        body.innerHTML = '<tr><td colspan="11" class="text-center text-muted py-4">No withdrawal requests match the selected filters.</td></tr>';
      } else {
        body.innerHTML = list.map(function (row) {
          var actions = row.status === "Pending"
            ? '<button class="btn btn-approve btn-sm" data-approve="' + row.id + '">Approve</button><button class="btn btn-reject btn-sm" data-reject="' + row.id + '">Reject</button>'
            : '<span class="text-muted small px-1">Completed</span>';
          var isFriday = row.sourceType === "friday_auto";
          var typeBadge = isFriday
            ? '<span class="badge text-bg-primary">Friday Auto</span>'
            : '<span class="badge text-bg-light text-dark border">Manual</span>';
          var batchCol = row.batchDate ? (Z.escapeHtml(row.batchDate) + '<br><small class="text-muted">' + Z.escapeHtml(row.date) + '</small>') : Z.escapeHtml(row.date);
          return "<tr>" +
            "<td><strong>" + Z.escapeHtml(row.member) + "</strong><br><small class=\"text-muted\">" + Z.escapeHtml(row.memberCode || "") + "</small></td>" +
            "<td>" + typeBadge + "</td>" +
            "<td>" + Z.formatNaira(row.grossAmount != null ? row.grossAmount : row.amount) + "</td>" +
            "<td>" + Z.formatNaira(row.feeAmount || 0) + "</td>" +
            "<td>" + Z.formatNaira(row.netAmount != null ? row.netAmount : row.amount) + "</td>" +
            "<td>" + Z.formatNaira(row.amount) + "</td>" +
            "<td>" + Z.formatNaira(row.reserved || 0) + "</td>" +
            "<td>" + Z.escapeHtml(row.bank) + '<br><small class="text-muted">' + Z.escapeHtml(row.account) + "</small></td>" +
            "<td>" + batchCol + "</td>" +
            '<td><span class="' + Z.statusClass(row.status) + '">' + Z.escapeHtml(row.status) + '</span></td>' +
            '<td><div class="action-row">' + actions + '<button class="btn btn-soft btn-sm" data-view="' + row.id + '">View</button></div></td>' +
            "</tr>";
        }).join("");
      }
      paintBatchItems();
    }

    [filterMember, filterBatch, filterSource, filterStatus].forEach(function (el) {
      if (el && !el.dataset.bound) {
        el.dataset.bound = "1";
        el.addEventListener("input", paint);
        el.addEventListener("change", paint);
      }
    });
    body.addEventListener("click", function (event) {
      var approve = event.target.closest("[data-approve]");
      var reject = event.target.closest("[data-reject]");
      var view = event.target.closest("[data-view]");
      var list = rows();
      if (view) {
        var item = list.filter(function (row) { return String(row.id) === String(view.getAttribute("data-view")); })[0];
        document.getElementById("viewWithdrawalBody").innerHTML = "<p><strong>" + Z.escapeHtml(item.id) + "</strong></p><p>" + Z.escapeHtml(item.member) + " requested cash " + Z.formatNaira(item.amount) + " to " + Z.escapeHtml(item.bank) + " account " + Z.escapeHtml(item.account) + ".</p><p>Eagle land and Homes LTD reserve: " + Z.formatNaira(item.reserved || 0) + "</p><p>Status: " + Z.escapeHtml(item.status) + "</p>";
        bootstrap.Modal.getOrCreateInstance(document.getElementById("viewWithdrawalModal")).show();
      }
      function update(id, status) {
        confirmAction(status + " withdrawal", "This updates the stored request. Rejecting returns the amount to the member balance. No bank transfer is sent.", function () {
          postJson("../api/admin-withdrawal.php", { id: Number(id), status: status }).then(function (payload) {
            if (!payload.ok) {
              Z.showToast(payload.error || "The withdrawal could not be updated.", "error");
              return;
            }
            return reloadOffice().then(function () {
              paint();
              Z.showToast("Withdrawal marked " + status.toLowerCase() + ".");
            });
          }).catch(function () {
            Z.showToast("The withdrawal server did not respond.", "error");
          });
        });
      }
      if (approve) {
        update(approve.getAttribute("data-approve"), "Approved");
      }
      if (reject) {
        update(reject.getAttribute("data-reject"), "Rejected");
      }
    });
    paint();
  }

  function fillPackageSelects() {
    var options = (office.packages || []).map(function (item) {
      return "<option value=\"" + Z.escapeHtml(item.name) + "\">" + Z.escapeHtml(item.name) + "</option>";
    }).join("");
    ["memberPackage", "editPackage"].forEach(function (id) {
      var select = document.getElementById(id);
      if (!select) {
        return;
      }
      var current = select.value;
      var keepAll = select.querySelector('option[value=""]');
      select.innerHTML = (keepAll ? keepAll.outerHTML : "") + options;
      if (current) {
        select.value = current;
      }
    });
    // Keep admin register package select rich labels from PHP; sync only if empty.
    var adminPackage = document.getElementById("adminPackage");
    if (adminPackage && adminPackage.options.length < 1 && options) {
      adminPackage.innerHTML = options;
    }
  }

  function initPackages() {
    var body = document.getElementById("adminPackageBody");
    if (!body) {
      return;
    }
    function packages() {
      return office.packages || [];
    }
    function openForm(item) {
      var form = document.getElementById("packageForm");
      var title = document.getElementById("packageTitle");
      var saveBtn = document.getElementById("packageSaveBtn");
      if (item) {
        title.textContent = "Edit package";
        saveBtn.textContent = "Save changes";
        form.create.value = "0";
        form.key.value = item.key;
        form.name.value = item.name || "";
        form.description.value = item.description || "";
        form.price.value = item.price;
        form.pv.value = item.pv;
        form.bottles.value = item.bottles;
        form.referral.value = item.referral;
        form.pairing.value = item.pairing;
        form.dailyCap.value = item.dailyCap;
        form.matches.value = item.matches || 45;
      } else {
        title.textContent = "Add package";
        saveBtn.textContent = "Create package";
        form.reset();
        form.create.value = "1";
        form.key.value = "";
        form.matches.value = "45";
        form.referral.value = "30";
      }
      bootstrap.Modal.getOrCreateInstance(document.getElementById("packageModal")).show();
    }
    function paint() {
      var rows = packages();
      if (!rows.length) {
        body.innerHTML = '<tr><td class="empty-state" colspan="9">No packages yet. Add the first package.</td></tr>';
        return;
      }
      body.innerHTML = rows.map(function (item) {
        var desc = (item.description || "").trim();
        var shortDesc = desc.length > 80 ? desc.slice(0, 77) + "…" : desc;
        return "<tr><td>" + Z.escapeHtml(item.name) + "</td><td>" + (shortDesc ? Z.escapeHtml(shortDesc) : "<span class='text-muted'>—</span>") + "</td><td>" + Z.formatNaira(item.price) + "</td><td>" + item.pv + "</td><td>" + item.bottles + "</td><td>" + item.referral + "%</td><td>" + Z.formatNaira(item.pairing) + "</td><td>" + Z.formatNaira(item.dailyCap) + '</td><td><button class="btn btn-soft btn-sm" data-edit="' + Z.escapeHtml(item.key) + '">Edit</button></td></tr>';
      }).join("");
      fillPackageSelects();
    }
    var addBtn = document.getElementById("addPackageBtn");
    if (addBtn) {
      addBtn.addEventListener("click", function () {
        openForm(null);
      });
    }
    body.addEventListener("click", function (event) {
      var button = event.target.closest("[data-edit]");
      if (!button) {
        return;
      }
      var item = packages().filter(function (pkg) { return pkg.key === button.getAttribute("data-edit"); })[0];
      if (!item) {
        return;
      }
      openForm(item);
    });
    document.getElementById("packageForm").addEventListener("submit", function (event) {
      event.preventDefault();
      var form = event.currentTarget;
      var creating = form.create.value === "1" || !form.key.value;
      var saveBtn = document.getElementById("packageSaveBtn");
      saveBtn.disabled = true;
      postJson("../api/admin-package.php", {
        create: creating,
        key: form.key.value,
        name: form.name.value.trim(),
        description: form.description.value.trim(),
        price: Number(form.price.value),
        pv: Number(form.pv.value),
        bottles: Number(form.bottles.value),
        referral: Number(form.referral.value),
        pairing: Number(form.pairing.value),
        dailyCap: Number(form.dailyCap.value),
        matches: Number(form.matches.value) || 0
      }).then(function (payload) {
        saveBtn.disabled = false;
        if (!payload.ok) {
          Z.showToast(payload.error || "The package could not be saved.", "error");
          return;
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById("packageModal")).hide();
        return reloadOffice().then(function () {
          paint();
          Z.showToast(creating ? "Package created." : "Package saved.");
        });
      }).catch(function () {
        saveBtn.disabled = false;
        Z.showToast("The package server did not respond.", "error");
      });
    });
    paint();
  }

  function initTransactions() {
    var body = document.getElementById("adminTxBody");
    if (!body) {
      return;
    }
    var page = 1;
    function paint() {
      var query = document.getElementById("adminTxSearch").value.trim().toLowerCase();
      var type = document.getElementById("adminTxType").value;
      var status = document.getElementById("adminTxStatus").value;
      var rows = office.transactions.filter(function (row) {
        var text = (row.member + " " + row.id + " " + row.description).toLowerCase();
        return text.indexOf(query) !== -1 && (!type || row.type === type) && (!status || row.status === status);
      });
      var state = paginate(rows, page, 5);
      page = state.current;
      body.innerHTML = state.rows.map(function (row) {
        return "<tr><td>" + Z.escapeHtml(row.member) + "</td><td>" + Z.escapeHtml(row.date) + "</td><td>" + Z.escapeHtml(row.id) + "</td><td>" + Z.escapeHtml(row.type) + "</td><td>" + Z.escapeHtml(row.description) + "</td><td>" + Z.formatNaira(row.amount) + '</td><td><span class="' + Z.statusClass(row.status) + '">' + Z.escapeHtml(row.status) + "</span></td></tr>";
      }).join("");
      document.getElementById("adminTxEmpty").hidden = state.total > 0;
      document.getElementById("adminTxWrap").hidden = state.total === 0;
      renderPager(document.getElementById("adminTxPager"), state, function (next) { page = next; paint(); });
    }
    ["adminTxSearch", "adminTxType", "adminTxStatus"].forEach(function (id) {
      document.getElementById(id).addEventListener("input", function () { page = 1; paint(); });
    });
    paint();
  }

  function initSettings() {
    var form = document.getElementById("settingsForm");
    if (!form) {
      return;
    }
    var data = Object.assign({
      siteName: "Cellvigor Biorevive LTD",
      currency: "NGN",
      supportEmail: "",
      directRate: "30",
      pairPv: "60",
      binaryQualification: true,
      minWithdrawal: "1000",
      storeSalesTarget: "3000000",
      storeSalesBonus: "0",
      emailAlerts: true,
      smsAlerts: false,
      smtpProvider: "hostinger",
      smtpHost: "smtp.hostinger.com",
      smtpPort: "465",
      smtpEncryption: "ssl",
      smtpUsername: "",
      smtpPasswordSet: false,
      smtpFromEmail: "",
      smtpFromName: "Cellvigor Biorevive LTD"
    }, office.settings || {});
    form.siteName.value = data.siteName;
    form.currency.value = data.currency;
    form.supportEmail.value = data.supportEmail;
    form.directRate.value = data.directRate;
    form.pairPv.value = data.pairPv;
    if (form.binaryQualification) {
      form.binaryQualification.checked = !!data.binaryQualification;
    }
    form.minWithdrawal.value = data.minWithdrawal;
    if (form.flwPublicKey) {
      form.flwPublicKey.value = data.flwPublicKey || "";
    }
    if (form.flwSecretKey) {
      form.flwSecretKey.value = "";
    }
    if (form.flwSecretHash) {
      form.flwSecretHash.value = "";
    }
    if (form.storeSalesTarget) {
      form.storeSalesTarget.value = data.storeSalesTarget || "3000000";
    }
    if (form.storeSalesBonus) {
      form.storeSalesBonus.value = data.storeSalesBonus || "0";
    }
    form.emailAlerts.checked = !!data.emailAlerts;
    form.smsAlerts.checked = !!data.smsAlerts;
    if (form.smtpHost) {
      form.smtpHost.value = data.smtpHost || "smtp.hostinger.com";
      form.smtpPort.value = data.smtpPort || "465";
      form.smtpEncryption.value = data.smtpEncryption || "ssl";
      form.smtpUsername.value = data.smtpUsername || "";
      form.smtpPassword.value = "";
      form.smtpFromEmail.value = data.smtpFromEmail || "";
      form.smtpFromName.value = data.smtpFromName || "";
      var hint = document.getElementById("smtpPasswordHint");
      if (hint) {
        hint.hidden = !data.smtpPasswordSet;
      }
    }

    function renderHeroVideo(hv) {
      hv = hv || {};
      var preview = document.getElementById("heroVideoPreview");
      var srcNode = document.getElementById("heroVideoPreviewSource");
      var statusBadge = document.getElementById("heroVideoStatus");
      var urlInput = document.getElementById("heroVideoUrlInput");
      var rawSrc = hv.src || "assets/videos/cellvigor-hero.mp4";
      var resolvedSrc = /^https?:\/\//i.test(rawSrc) ? rawSrc : ("../" + rawSrc.replace(/^\/+/, ""));
      if (srcNode && preview) {
        srcNode.src = resolvedSrc;
        preview.load();
      }
      if (statusBadge) {
        if (hv.mode === "upload") {
          statusBadge.textContent = "Custom Upload";
          statusBadge.className = "badge text-bg-success";
        } else if (hv.mode === "url") {
          statusBadge.textContent = "External URL";
          statusBadge.className = "badge text-bg-info";
        } else {
          statusBadge.textContent = "Default Video";
          statusBadge.className = "badge text-bg-secondary";
        }
      }
      if (urlInput) {
        urlInput.value = hv.mode === "url" ? (hv.url || "") : "";
      }
    }

    renderHeroVideo(data.heroVideo || {});

    var hvUploadBtn = document.getElementById("heroVideoUploadBtn");
    if (hvUploadBtn && !hvUploadBtn.dataset.bound) {
      hvUploadBtn.dataset.bound = "1";
      hvUploadBtn.addEventListener("click", function () {
        var fileEl = document.getElementById("heroVideoFile");
        if (!fileEl || !fileEl.files || !fileEl.files[0]) {
          Z.showToast("Select an MP4 video file first.", "error");
          return;
        }
        var fd = new FormData();
        fd.append("action", "upload");
        fd.append("video", fileEl.files[0]);
        hvUploadBtn.disabled = true;
        fetch("../api/admin-hero-video.php", {
          method: "POST",
          credentials: "same-origin",
          headers: office && office.csrfToken ? { "X-CSRF-Token": office.csrfToken } : {},
          body: fd
        }).then(function (r) { return r.json(); }).then(function (res) {
          hvUploadBtn.disabled = false;
          if (!res || !res.ok) {
            Z.showToast((res && res.error) || "Hero video upload failed.", "error");
            return;
          }
          fileEl.value = "";
          if (office.settings) office.settings.heroVideo = res.heroVideo;
          renderHeroVideo(res.heroVideo);
          Z.showToast("Hero background video uploaded.");
        }).catch(function () {
          hvUploadBtn.disabled = false;
          Z.showToast("Could not upload hero video.", "error");
        });
      });
    }

    var hvUrlBtn = document.getElementById("heroVideoUrlBtn");
    if (hvUrlBtn && !hvUrlBtn.dataset.bound) {
      hvUrlBtn.dataset.bound = "1";
      hvUrlBtn.addEventListener("click", function () {
        var urlEl = document.getElementById("heroVideoUrlInput");
        var urlVal = urlEl ? urlEl.value.trim() : "";
        if (!urlVal) {
          Z.showToast("Enter a video URL first.", "error");
          return;
        }
        hvUrlBtn.disabled = true;
        postJson("../api/admin-hero-video.php", { action: "set_url", url: urlVal }).then(function (res) {
          hvUrlBtn.disabled = false;
          if (!res || !res.ok) {
            Z.showToast((res && res.error) || "Could not save video URL.", "error");
            return;
          }
          if (office.settings) office.settings.heroVideo = res.heroVideo;
          renderHeroVideo(res.heroVideo);
          Z.showToast("Hero background video URL updated.");
        }).catch(function () {
          hvUrlBtn.disabled = false;
          Z.showToast("Could not save video URL.", "error");
        });
      });
    }

    var hvResetBtn = document.getElementById("heroVideoResetBtn");
    if (hvResetBtn && !hvResetBtn.dataset.bound) {
      hvResetBtn.dataset.bound = "1";
      hvResetBtn.addEventListener("click", function () {
        hvResetBtn.disabled = true;
        postJson("../api/admin-hero-video.php", { action: "reset" }).then(function (res) {
          hvResetBtn.disabled = false;
          if (!res || !res.ok) {
            Z.showToast((res && res.error) || "Could not restore default video.", "error");
            return;
          }
          if (office.settings) office.settings.heroVideo = res.heroVideo;
          renderHeroVideo(res.heroVideo);
          Z.showToast("Default hero background video restored.");
        }).catch(function () {
          hvResetBtn.disabled = false;
          Z.showToast("Could not restore default video.", "error");
        });
      });
    }
    document.querySelectorAll("[data-settings-tab]").forEach(function (button) {
      button.addEventListener("click", function () {
        var target = button.getAttribute("data-settings-tab");
        document.querySelectorAll("[data-settings-tab]").forEach(function (item) {
          item.classList.toggle("is-active", item === button);
        });
        document.querySelectorAll("[data-settings-panel]").forEach(function (panel) {
          panel.hidden = panel.getAttribute("data-settings-panel") !== target;
        });
      });
    });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var payload = {
        siteName: form.siteName.value.trim(),
        currency: form.currency.value,
        supportEmail: form.supportEmail.value.trim(),
        directRate: form.directRate.value,
        pairPv: form.pairPv.value,
        binaryQualification: form.binaryQualification ? form.binaryQualification.checked : true,
        minWithdrawal: form.minWithdrawal.value,
        flwPublicKey: form.flwPublicKey ? form.flwPublicKey.value.trim() : "",
        flwSecretKey: form.flwSecretKey ? form.flwSecretKey.value.trim() : "",
        flwSecretHash: form.flwSecretHash ? form.flwSecretHash.value.trim() : "",
        storeSalesTarget: form.storeSalesTarget ? form.storeSalesTarget.value : "3000000",
        storeSalesBonus: form.storeSalesBonus ? form.storeSalesBonus.value : "0",
        emailAlerts: form.emailAlerts.checked,
        smsAlerts: form.smsAlerts.checked
      };
      if (form.smtpHost) {
        payload.smtpHost = form.smtpHost.value.trim();
        payload.smtpPort = form.smtpPort.value;
        payload.smtpEncryption = form.smtpEncryption.value;
        payload.smtpUsername = form.smtpUsername.value.trim();
        payload.smtpFromEmail = form.smtpFromEmail.value.trim();
        payload.smtpFromName = form.smtpFromName.value.trim();
        if (form.smtpPassword.value) {
          payload.smtpPassword = form.smtpPassword.value;
        }
      }
      postJson("../api/admin-settings.php", payload).then(function (result) {
        if (!result.ok) {
          Z.showToast(result.error || "Settings could not be saved.", "error");
          return;
        }
        if (form.smtpPassword) {
          form.smtpPassword.value = "";
        }
        var hint = document.getElementById("smtpPasswordHint");
        if (hint && form.smtpHost && (payload.smtpPassword || data.smtpPasswordSet)) {
          hint.hidden = false;
          data.smtpPasswordSet = true;
        }
        Z.showToast(result.smtpConfigured ? "Settings saved. SMTP is ready." : "Settings saved.");
      }).catch(function () {
        Z.showToast("The settings server did not respond.", "error");
      });
    });
  }

  function initProductsAdmin() {
    var productBody = document.getElementById("adminProductBody");
    if (!productBody) {
      return;
    }
    var featureBody = document.getElementById("adminLandingFeatureBody");
    var catalog = { products: [], features: [] };

    function loadCatalog() {
      return fetch("../api/admin-products.php", { credentials: "same-origin" })
        .then(function (res) { return res.json(); })
        .then(function (data) {
          if (!data || !data.ok) {
            Z.showToast((data && data.error) || "Could not load products.", "error");
            return null;
          }
          catalog.products = data.products || [];
          catalog.features = data.features || [];
          paintProducts();
          paintFeatures();
          return data;
        })
        .catch(function () {
          Z.showToast("Products server did not respond.", "error");
          return null;
        });
    }

    function paintProducts() {
      if (!catalog.products.length) {
        productBody.innerHTML = '<tr><td class="empty-state" colspan="8">No products yet. Add the first product.</td></tr>';
        return;
      }
      productBody.innerHTML = catalog.products.map(function (item) {
        var featureCount = (item.features || []).length;
        var thumb = item.imageUrl
          ? '<img class="product-table-thumb" src="../' + Z.escapeHtml(item.imageUrl) + '" alt="">'
          : '<span class="text-muted">—</span>';
        return "<tr><td>" + thumb +
          "</td><td>" + Z.escapeHtml(item.name) +
          "</td><td>" + Z.formatNaira(item.price) +
          "</td><td>" + featureCount + " feature" + (featureCount === 1 ? "" : "s") +
          "</td><td>" + (item.showOnLanding ? "Yes" : "No") +
          '</td><td><span class="' + Z.statusClass(item.status) + '">' + Z.escapeHtml(item.status) +
          "</span></td><td>" + item.sortOrder +
          '</td><td><div class="action-row"><button class="btn btn-soft btn-sm" data-edit-product="' + item.id +
          '">Edit</button><button class="btn btn-reject btn-sm" data-delete-product="' + item.id +
          '">Remove</button></div></td></tr>';
      }).join("");
    }

    function paintFeatures() {
      if (!featureBody) {
        return;
      }
      if (!catalog.features.length) {
        featureBody.innerHTML = '<tr><td class="empty-state" colspan="4">No homepage features yet. Add the first feature.</td></tr>';
        return;
      }
      featureBody.innerHTML = catalog.features.map(function (item) {
        return "<tr><td>" + Z.escapeHtml(item.title) +
          "</td><td>" + item.sortOrder +
          '</td><td><span class="' + Z.statusClass(item.status) + '">' + Z.escapeHtml(item.status) +
          '</span></td><td><div class="action-row"><button class="btn btn-soft btn-sm" data-edit-feature="' + item.id +
          '">Edit</button><button class="btn btn-reject btn-sm" data-delete-feature="' + item.id +
          '">Delete</button></div></td></tr>';
      }).join("");
    }

    function setProductImagePreview(url) {
      var preview = document.getElementById("productImagePreview");
      var removeWrap = document.getElementById("productRemoveImageWrap");
      var remove = document.getElementById("productRemoveImage");
      if (!preview) {
        return;
      }
      if (url) {
        preview.src = url.indexOf("http") === 0 || url.indexOf("../") === 0 ? url : "../" + url;
        preview.hidden = false;
        if (removeWrap) removeWrap.hidden = false;
      } else {
        preview.removeAttribute("src");
        preview.hidden = true;
        if (removeWrap) removeWrap.hidden = true;
      }
      if (remove) remove.checked = false;
    }

    function openProduct(item) {
      var form = document.getElementById("productForm");
      var title = document.getElementById("productTitle");
      if (form.image) {
        form.image.value = "";
      }
      if (item) {
        title.textContent = "Edit product";
        form.id.value = item.id;
        form.name.value = item.name || "";
        form.description.value = item.description || "";
        form.features.value = (item.features || []).join("\n");
        form.price.value = item.price;
        form.unitLabel.value = item.unitLabel || "unit";
        form.sortOrder.value = item.sortOrder || 0;
        form.status.value = item.status || "active";
        form.showOnLanding.checked = !!item.showOnLanding;
        setProductImagePreview(item.imageUrl || "");
      } else {
        title.textContent = "Add product";
        form.reset();
        form.id.value = "";
        form.unitLabel.value = "unit";
        form.sortOrder.value = "0";
        form.status.value = "active";
        form.showOnLanding.checked = true;
        setProductImagePreview("");
      }
      bootstrap.Modal.getOrCreateInstance(document.getElementById("productModal")).show();
    }

    function openFeature(item) {
      var form = document.getElementById("landingFeatureForm");
      var title = document.getElementById("landingFeatureTitle");
      if (item) {
        title.textContent = "Edit feature";
        form.id.value = item.id;
        form.title.value = item.title || "";
        form.sortOrder.value = item.sortOrder || 0;
        form.status.value = item.status || "active";
      } else {
        title.textContent = "Add feature";
        form.reset();
        form.id.value = "";
        form.sortOrder.value = String((catalog.features.length || 0) + 1);
        form.status.value = "active";
      }
      bootstrap.Modal.getOrCreateInstance(document.getElementById("landingFeatureModal")).show();
    }

    document.getElementById("addProductBtn").addEventListener("click", function () {
      openProduct(null);
    });
    document.getElementById("addLandingFeatureBtn").addEventListener("click", function () {
      openFeature(null);
    });

    productBody.addEventListener("click", function (event) {
      var edit = event.target.closest("[data-edit-product]");
      var del = event.target.closest("[data-delete-product]");
      if (edit) {
        var item = catalog.products.filter(function (row) {
          return String(row.id) === edit.getAttribute("data-edit-product");
        })[0];
        if (item) openProduct(item);
      }
      if (del) {
        var removeId = Number(del.getAttribute("data-delete-product"));
        confirmAction("Remove product", "Inactive products with orders are deactivated. Unused products are deleted.", function () {
          postJson("../api/admin-product.php", { action: "delete", id: removeId }).then(function (payload) {
            if (!payload.ok) {
              Z.showToast(payload.error || "Could not remove product.", "error");
              return;
            }
            Z.showToast(payload.deactivated ? "Product deactivated." : "Product removed.");
            loadCatalog();
          });
        });
      }
    });

    if (featureBody) {
      featureBody.addEventListener("click", function (event) {
        var edit = event.target.closest("[data-edit-feature]");
        var del = event.target.closest("[data-delete-feature]");
        if (edit) {
          var item = catalog.features.filter(function (row) {
            return String(row.id) === edit.getAttribute("data-edit-feature");
          })[0];
          if (item) openFeature(item);
        }
        if (del) {
          var removeId = Number(del.getAttribute("data-delete-feature"));
          confirmAction("Delete feature", "This removes the feature from the homepage list.", function () {
            postJson("../api/admin-landing-feature.php", { action: "delete", id: removeId }).then(function (payload) {
              if (!payload.ok) {
                Z.showToast(payload.error || "Could not delete feature.", "error");
                return;
              }
              Z.showToast("Feature deleted.");
              loadCatalog();
            });
          });
        }
      });
    }

    var productImageInput = document.getElementById("productImage");
    if (productImageInput) {
      productImageInput.addEventListener("change", function () {
        var file = productImageInput.files && productImageInput.files[0];
        if (!file) {
          return;
        }
        var preview = document.getElementById("productImagePreview");
        if (!preview) {
          return;
        }
        preview.src = URL.createObjectURL(file);
        preview.hidden = false;
        var remove = document.getElementById("productRemoveImage");
        if (remove) remove.checked = false;
      });
    }

    document.getElementById("productForm").addEventListener("submit", function (event) {
      event.preventDefault();
      var form = event.currentTarget;
      var btn = document.getElementById("productSaveBtn");
      btn.disabled = true;
      var data = new FormData();
      data.append("action", "save");
      data.append("id", String(Number(form.id.value || 0)));
      data.append("name", form.name.value.trim());
      data.append("description", form.description.value.trim());
      data.append("features", form.features.value);
      data.append("price", String(Number(form.price.value)));
      data.append("unitLabel", form.unitLabel.value.trim());
      data.append("sortOrder", String(Number(form.sortOrder.value || 0)));
      data.append("status", form.status.value);
      data.append("showOnLanding", form.showOnLanding.checked ? "1" : "0");
      data.append("removeImage", form.removeImage && form.removeImage.checked ? "1" : "0");
      if (form.image && form.image.files && form.image.files[0]) {
        data.append("image", form.image.files[0]);
      }
      fetch("../api/admin-product.php", {
        method: "POST",
        credentials: "same-origin",
        body: data
      }).then(function (res) { return res.json(); }).then(function (payload) {
        btn.disabled = false;
        if (!payload.ok) {
          Z.showToast(payload.error || "Could not save product.", "error");
          return;
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById("productModal")).hide();
        Z.showToast(payload.created ? "Product created." : "Product saved.");
        loadCatalog();
      }).catch(function () {
        btn.disabled = false;
        Z.showToast("Could not save product.", "error");
      });
    });

    document.getElementById("landingFeatureForm").addEventListener("submit", function (event) {
      event.preventDefault();
      var form = event.currentTarget;
      postJson("../api/admin-landing-feature.php", {
        action: "save",
        id: Number(form.id.value || 0),
        title: form.title.value.trim(),
        sortOrder: Number(form.sortOrder.value || 0),
        status: form.status.value
      }).then(function (payload) {
        if (!payload.ok) {
          Z.showToast(payload.error || "Could not save feature.", "error");
          return;
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById("landingFeatureModal")).hide();
        Z.showToast(payload.created ? "Feature added." : "Feature saved.");
        loadCatalog();
      }).catch(function () {
        Z.showToast("Could not save feature.", "error");
      });
    });

    loadCatalog();
  }

  function initPayments() {
    var body = document.getElementById("paymentsBody");
    if (!body) {
      return;
    }
    var empty = document.getElementById("paymentsEmpty");
    var wrap = document.getElementById("paymentsTableWrap");

    function paint(payments) {
      if (!payments.length) {
        body.innerHTML = "";
        if (empty) empty.hidden = false;
        if (wrap) wrap.hidden = true;
        return;
      }
      if (empty) empty.hidden = true;
      if (wrap) wrap.hidden = false;
      body.innerHTML = payments.map(function (row) {
        var member = row.memberCode
          ? Z.escapeHtml(row.memberCode) + (row.memberName ? " · " + Z.escapeHtml(row.memberName) : "")
          : Z.escapeHtml(row.email);
        var method = Z.escapeHtml(row.method || "flutterwave");
        var receipt = row.proofUrl
          ? '<a href="' + Z.escapeHtml(row.proofUrl) + '" target="_blank" rel="noopener">View</a>'
          : (row.hasProof ? "Receipt on file" : "—");
        var actions = "—";
        if (row.canReview) {
          actions = '<button class="btn btn-soft btn-sm" type="button" data-pay-approve="' + Z.escapeHtml(row.reference) + '">Approve</button> ' +
            '<button class="btn btn-soft btn-sm" type="button" data-pay-reject="' + Z.escapeHtml(row.reference) + '">Reject</button>';
        }
        return "<tr><td>" + Z.escapeHtml(row.createdAt || "") + "</td><td>" + Z.escapeHtml(row.reference) +
          "</td><td>" + method + "</td><td>" + member + "</td><td>" + Z.escapeHtml(row.package) +
          "</td><td>" + Z.formatNaira(row.amount) +
          "</td><td>" + receipt +
          '</td><td><span class="' + Z.statusClass(row.status) + '">' + Z.escapeHtml(row.status) +
          "</span></td><td>" + actions + "</td></tr>";
      }).join("");
    }

    body.addEventListener("click", function (event) {
      var approve = event.target.closest("[data-pay-approve]");
      var reject = event.target.closest("[data-pay-reject]");
      var reference = approve
        ? approve.getAttribute("data-pay-approve")
        : (reject ? reject.getAttribute("data-pay-reject") : "");
      if (!reference) {
        return;
      }
      var action = approve ? "approve" : "reject";
      var note = window.prompt(action === "approve" ? "Optional approval note" : "Optional rejection note", "") || "";
      postJson("../api/admin-payment-review.php", {
        reference: reference,
        action: action,
        note: note
      }).then(function (payload) {
        if (!payload.ok) {
          Z.showToast(payload.error || "Could not update payment.", "error");
          return;
        }
        Z.showToast(payload.message || "Payment updated.");
        loadPayments();
      }).catch(function () {
        Z.showToast("Payment review server did not respond.", "error");
      });
    });

    function loadPayments() {
      return fetch("../api/admin-payments.php", { credentials: "same-origin" })
        .then(function (res) { return res.json(); })
        .then(function (data) {
          if (!data || !data.ok) {
            Z.showToast((data && data.error) || "Could not load payments.", "error");
            return;
          }
          paint(data.payments || []);
        })
        .catch(function () {
          Z.showToast("Payments server did not respond.", "error");
        });
    }

    var refresh = document.getElementById("refreshPaymentsBtn");
    if (refresh) {
      refresh.addEventListener("click", loadPayments);
    }

    var fundForm = document.getElementById("manualFundForm");
    var fundSelect = document.getElementById("fundMember");
    if (fundSelect) {
      var fundMembers = (office.members || []).slice().sort(function (a, b) {
        var aTime = Date.parse(a.joinedAt || a.joined || "") || 0;
        var bTime = Date.parse(b.joinedAt || b.joined || "") || 0;
        if (aTime !== bTime) {
          return bTime - aTime;
        }
        return String(b.id || "").localeCompare(String(a.id || ""));
      });
      fundSelect.innerHTML = '<option value="">Choose a member…</option>' + fundMembers.map(function (member) {
        var label = Z.escapeHtml(member.id || "") + " — " + Z.escapeHtml(member.name || "") +
          (member.email ? " · " + Z.escapeHtml(member.email) : "") +
          (member.joined ? " · joined " + Z.escapeHtml(member.joined) : "");
        return '<option value="' + Z.escapeHtml(member.id || "") + '">' + label + "</option>";
      }).join("");
    }
    if (fundForm) {
      fundForm.addEventListener("submit", function (event) {
        event.preventDefault();
        var memberCode = fundForm.memberCode.value.trim();
        if (!memberCode) {
          Z.showToast("Select a member to fund.", "error");
          return;
        }
        postJson("../api/admin-fund-wallet.php", {
          action: "manual_fund",
          memberCode: memberCode,
          amount: fundForm.amount.value,
          note: fundForm.note.value.trim() || "Admin wallet deposit"
        }).then(function (payload) {
          if (!payload.ok) {
            Z.showToast(payload.error || "Manual funding failed.", "error");
            return;
          }
          var msg = "Funded " + Z.escapeHtml(payload.memberCode) + " with " + Z.formatNaira(payload.amount) + ".";
          if (payload.emailSent) {
            msg += " Email notice sent.";
            Z.showToast(msg);
          } else {
            Z.showToast(msg);
            if (payload.emailError) {
              Z.showToast("Email not sent: " + payload.emailError, "error");
            }
          }
          fundForm.reset();
          if (fundSelect) {
            fundSelect.value = "";
          }
          loadPayments();
        }).catch(function () {
          Z.showToast("Funding server did not respond.", "error");
        });
      });
    }

    loadPayments();
  }

  var storeOffice = { stores: [], orders: [] };

  function loadStoreOffice() {
    return fetch("../api/admin-orders.php", { credentials: "same-origin" }).then(function (res) {
      if (res.status === 401 || res.status === 403) {
        window.location.href = "login";
        return null;
      }
      return res.json();
    }).then(function (data) {
      if (!data || !data.ok) {
        return null;
      }
      storeOffice = data;
      return data;
    });
  }

  function initStores() {
    var body = document.getElementById("adminStoreBody");
    if (!body) {
      return;
    }
    function paint() {
      var rows = storeOffice.stores || [];
      if (!rows.length) {
        body.innerHTML = '<tr><td class="empty-state" colspan="9">No stores yet. Register the first store owner above.</td></tr>';
        return;
      }
      body.innerHTML = rows.map(function (store) {
        return "<tr><td>" + Z.escapeHtml(store.storeCode || "—") + "</td><td>" + Z.escapeHtml(store.name) + "</td><td>" + Z.escapeHtml(store.owner) + "</td><td>" + Z.escapeHtml(store.username) + "</td><td>" + Z.escapeHtml(store.city || "—") + "</td><td>" + Z.escapeHtml(store.phone || "—") + '</td><td><span class="' + Z.statusClass(store.status === "active" ? "Active" : "Inactive") + '">' + Z.escapeHtml(store.status) + "</span></td><td>" + Z.escapeHtml(store.created) + '</td><td><div class="action-row"><button class="btn btn-soft btn-sm" data-edit-store="' + store.id + '">Edit</button><button class="btn btn-soft btn-sm" data-toggle-store="' + store.id + '" data-next="' + (store.status === "active" ? "inactive" : "active") + '">' + (store.status === "active" ? "Deactivate" : "Activate") + "</button></div></td></tr>";
      }).join("");
    }
    paint();

    var createForm = document.getElementById("adminStoreForm");
    if (createForm) {
      createForm.addEventListener("submit", function (event) {
        event.preventDefault();
        var button = createForm.querySelector("[type='submit']");
        button.disabled = true;
        postJson("../api/admin-store.php", {
          action: "create",
          firstName: createForm.firstName.value.trim(),
          lastName: createForm.lastName.value.trim(),
          username: createForm.username.value.trim(),
          password: createForm.password.value,
          email: createForm.email.value.trim(),
          phone: createForm.phone.value.trim(),
          storeName: createForm.storeName.value.trim(),
          address: createForm.address.value.trim(),
          city: createForm.city.value.trim()
        }).then(function (payload) {
          button.disabled = false;
          if (!payload.ok) {
            Z.showToast(payload.error || "The store could not be created.", "error");
            return;
          }
          createForm.reset();
          return loadStoreOffice().then(function () {
            paint();
            var codeNote = payload.storeCode ? " Store ID: " + payload.storeCode + "." : "";
            Z.showToast("Store owner created." + codeNote + " They can sign in at store/login.");
          });
        }).catch(function () {
          button.disabled = false;
          Z.showToast("The store server did not respond.", "error");
        });
      });
    }

    body.addEventListener("click", function (event) {
      var editBtn = event.target.closest("[data-edit-store]");
      if (editBtn) {
        var store = (storeOffice.stores || []).filter(function (row) {
          return String(row.id) === editBtn.getAttribute("data-edit-store");
        })[0];
        if (!store) {
          return;
        }
        var form = document.getElementById("editStoreForm");
        form.storeId.value = store.id;
        form.storeName.value = store.name;
        form.address.value = store.address || "";
        form.city.value = store.city || "";
        form.phone.value = store.phone || "";
        form.status.value = store.status;
        bootstrap.Modal.getOrCreateInstance(document.getElementById("editStoreModal")).show();
        return;
      }
      var toggleBtn = event.target.closest("[data-toggle-store]");
      if (!toggleBtn) {
        return;
      }
      var next = toggleBtn.getAttribute("data-next");
      var id = Number(toggleBtn.getAttribute("data-toggle-store"));
      toggleBtn.disabled = true;
      postJson("../api/admin-store.php", { action: "status", storeId: id, status: next }).then(function (payload) {
        toggleBtn.disabled = false;
        if (!payload.ok) {
          Z.showToast(payload.error || "Could not update store status.", "error");
          return;
        }
        return loadStoreOffice().then(function () {
          paint();
          Z.showToast("Store marked " + next + ".");
        });
      }).catch(function () {
        toggleBtn.disabled = false;
        Z.showToast("The store server did not respond.", "error");
      });
    });

    var editForm = document.getElementById("editStoreForm");
    if (editForm) {
      editForm.addEventListener("submit", function (event) {
        event.preventDefault();
        postJson("../api/admin-store.php", {
          action: "update",
          storeId: Number(editForm.storeId.value),
          storeName: editForm.storeName.value.trim(),
          address: editForm.address.value.trim(),
          city: editForm.city.value.trim(),
          phone: editForm.phone.value.trim(),
          status: editForm.status.value
        }).then(function (payload) {
          if (!payload.ok) {
            Z.showToast(payload.error || "Could not save the store.", "error");
            return;
          }
          bootstrap.Modal.getOrCreateInstance(document.getElementById("editStoreModal")).hide();
          return loadStoreOffice().then(function () {
            paint();
            Z.showToast("Store saved.");
          });
        }).catch(function () {
          Z.showToast("The store server did not respond.", "error");
        });
      });
    }
  }

  function initAdminOrders() {
    var body = document.getElementById("adminOrderBody");
    if (!body) {
      return;
    }
    var search = document.getElementById("adminOrderSearch");
    var status = document.getElementById("adminOrderStatus");
    var empty = document.getElementById("adminOrderEmpty");
    function paint() {
      var q = (search.value || "").toLowerCase().trim();
      var st = status.value;
      var rows = (storeOffice.orders || []).filter(function (row) {
        var text = (row.reference + " " + row.member + " " + row.store + " " + row.package).toLowerCase();
        return (!q || text.indexOf(q) !== -1) && (!st || row.status === st);
      });
      empty.hidden = rows.length > 0;
      if (!rows.length) {
        body.innerHTML = "";
        return;
      }
      body.innerHTML = rows.map(function (row) {
        var payLabel = row.paymentLabel || (row.paymentStatus === "paid" ? "Paid" : "Unpaid");
        var payClass = row.paymentStatus === "paid" ? Z.statusClass("Approved") : Z.statusClass("Pending");
        return "<tr><td>" + Z.escapeHtml(row.date) + "</td><td>" + Z.escapeHtml(row.reference) + "</td><td>" + Z.escapeHtml(row.member) + "</td><td>" + Z.escapeHtml(row.package) + "</td><td>" + row.quantity + "</td><td>" + Z.escapeHtml(row.fulfillmentLabel) + "</td><td>" + Z.escapeHtml(row.store) + '</td><td><span class="' + payClass + '">' + Z.escapeHtml(payLabel) + '</span></td><td><span class="' + Z.statusClass(row.status) + '">' + Z.escapeHtml(row.status) + "</span></td></tr>";
      }).join("");
    }
    search.addEventListener("input", paint);
    status.addEventListener("change", paint);
    paint();
  }

  function reloadOffice() {
    return fetch("../api/admin.php", { credentials: "same-origin" }).then(function (res) {
      if (res.status === 401 || res.status === 403) {
        window.location.href = "login";
        return null;
      }
      return res.json();
    }).then(function (data) {
      if (!data || !data.ok) {
        throw new Error("office");
      }
      office = data;
      return data;
    });
  }

  function initEmails() {
    var form = document.getElementById("adminEmailForm");
    if (!form) {
      return;
    }
    var templateSelect = document.getElementById("emailTemplate");
    var audienceSelect = document.getElementById("emailAudience");
    var memberSelect = document.getElementById("emailMembers");
    var memberSearch = document.getElementById("emailMemberSearch");
    var memberWrap = document.getElementById("emailMemberWrap");
    var subjectInput = document.getElementById("emailSubject");
    var titleInput = document.getElementById("emailTitle");
    var bodyInput = document.getElementById("emailBody");
    var previewBox = document.getElementById("emailPreview");
    var previewBtn = document.getElementById("emailPreviewBtn");
    var sendBtn = document.getElementById("emailSendBtn");
    var errEl = document.getElementById("emailFormError");
    var okEl = document.getElementById("emailFormSuccess");
    var smtpBanner = document.getElementById("emailSmtpBanner");
    var recentBody = document.getElementById("emailRecentBody");
    var placeholderHelp = document.getElementById("emailPlaceholderHelp");
    var state = { templates: [], members: [], recent: [] };

    function setMsg(error, success) {
      if (errEl) {
        errEl.textContent = error || "";
      }
      if (okEl) {
        okEl.hidden = !success;
        okEl.textContent = success || "";
      }
    }

    function selectedMembers() {
      return Array.prototype.slice.call(memberSelect.selectedOptions || []).map(function (opt) {
        return Number(opt.value);
      }).filter(function (id) {
        return id > 0;
      });
    }

    function paintMembers(filter) {
      var q = String(filter || "").trim().toLowerCase();
      var selected = {};
      selectedMembers().forEach(function (id) {
        selected[id] = true;
      });
      var rows = state.members.filter(function (m) {
        if (!q) {
          return true;
        }
        return [m.name, m.username, m.email, m.memberCode].join(" ").toLowerCase().indexOf(q) !== -1;
      });
      memberSelect.innerHTML = rows.map(function (m) {
        var label = (m.name || m.username || "Member") + " · " + (m.email || "") + (m.memberCode ? " · " + m.memberCode : "");
        return '<option value="' + m.id + '"' + (selected[m.id] ? " selected" : "") + ">" + Z.escapeHtml(label) + "</option>";
      }).join("");
    }

    function applyTemplate(code) {
      var tpl = state.templates.filter(function (t) {
        return t.code === code;
      })[0];
      if (!tpl) {
        return;
      }
      subjectInput.value = tpl.subject || "";
      titleInput.value = tpl.subject || "";
      bodyInput.value = tpl.body || "";
    }

    function paintRecent() {
      if (!recentBody) {
        return;
      }
      if (!state.recent.length) {
        recentBody.innerHTML = '<tr><td colspan="4">No sends logged yet.</td></tr>';
        return;
      }
      recentBody.innerHTML = state.recent.map(function (row) {
        return "<tr><td>" + Z.escapeHtml(row.createdAt || "") + "</td><td>" + Z.escapeHtml(row.email || "") + "</td><td>" + Z.escapeHtml(row.subject || "") + '</td><td><span class="' + Z.statusClass(row.status === "sent" ? "Approved" : "Rejected") + '">' + Z.escapeHtml(row.status || "") + "</span></td></tr>";
      }).join("");
    }

    function sampleUser() {
      var ids = selectedMembers();
      if (ids.length) {
        var hit = state.members.filter(function (m) {
          return m.id === ids[0];
        })[0];
        if (hit) {
          return hit;
        }
      }
      return state.members[0] || {
        firstName: "Ada",
        lastName: "Member",
        name: "Ada Member",
        username: "member",
        memberCode: "ZGV00000",
        email: "member@example.com"
      };
    }

    function fillPlaceholders(text, user) {
      var first = user.firstName || (user.name || "").split(" ")[0] || "Member";
      var last = user.lastName || "";
      var full = user.name || (first + " " + last).trim() || "Member";
      return String(text || "")
        .replace(/\{\{first_name\}\}/g, first)
        .replace(/\{\{last_name\}\}/g, last)
        .replace(/\{\{full_name\}\}/g, full)
        .replace(/\{\{username\}\}/g, user.username || "")
        .replace(/\{\{member_code\}\}/g, user.memberCode || "")
        .replace(/\{\{email\}\}/g, user.email || "")
        .replace(/\{\{site_name\}\}/g, (office.settings && office.settings.siteName) || "Cellvigor Biorevive LTD");
    }

    function bodyToHtml(text) {
      var parts = String(text || "").replace(/\r\n/g, "\n").replace(/\r/g, "\n").trim().split(/\n{2,}/);
      if (!parts.length || (parts.length === 1 && !parts[0].trim())) {
        return "<p>(No message content)</p>";
      }
      return parts.map(function (part) {
        return "<p style=\"margin:0 0 14px;\">" + Z.escapeHtml(part.trim()).replace(/\n/g, "<br>") + "</p>";
      }).join("");
    }

    function renderPreview() {
      var user = sampleUser();
      var title = fillPlaceholders(titleInput.value || subjectInput.value || "Message", user);
      var bodyHtml = bodyToHtml(fillPlaceholders(bodyInput.value, user));
      var site = (office.settings && office.settings.siteName) || "Cellvigor Biorevive LTD";
      var support = (office.settings && office.settings.supportEmail) || (office.settings && office.settings.smtpFromEmail) || "";
      var html = '<!DOCTYPE html><html><body style="margin:0;background:#f3f6f2;font-family:Segoe UI,Arial,sans-serif;color:#1a2e1a;">'
        + '<table width="100%" cellspacing="0" cellpadding="0" style="padding:16px;"><tr><td align="center">'
        + '<table width="100%" cellspacing="0" cellpadding="0" style="max-width:520px;background:#fff;border-radius:14px;overflow:hidden;">'
        + '<tr><td style="background:linear-gradient(135deg,#1f5d3a,#2f7a4d);padding:20px;text-align:center;color:#fff;">'
        + '<img src="../assets/images/cellvigor-logo.png" alt="" width="56" height="56" style="border-radius:12px;background:#fff;padding:6px;">'
        + '<div style="margin-top:10px;font-weight:600;letter-spacing:.06em;">CELLVIGOR</div>'
        + '<div style="font-size:11px;letter-spacing:.14em;text-transform:uppercase;opacity:.9;">Biorevive LTD</div></td></tr>'
        + '<tr><td style="padding:22px 22px 8px;font-size:20px;font-weight:650;color:#163222;">' + Z.escapeHtml(title) + "</td></tr>"
        + '<tr><td style="padding:8px 22px 22px;font-size:14px;line-height:1.6;color:#334433;">' + bodyHtml + "</td></tr>"
        + '<tr><td style="padding:16px 22px;background:#f7faf6;font-size:12px;color:#6b7b6b;text-align:center;border-top:1px solid #e2ebe2;">'
        + "<strong style=\"color:#163222;\">CELLVIGOR BIOREVIVE LTD</strong><br>Official member communication"
        + (support ? "<br>Support: " + Z.escapeHtml(support) : "")
        + "<br>© " + new Date().getFullYear() + " " + Z.escapeHtml(site)
        + "</td></tr></table></td></tr></table></body></html>";
      previewBox.innerHTML = "";
      var frame = document.createElement("iframe");
      frame.title = "Email preview";
      previewBox.appendChild(frame);
      var doc = frame.contentDocument || frame.contentWindow.document;
      doc.open();
      doc.write(html);
      doc.close();
    }

    function toggleAudience() {
      var all = audienceSelect.value === "all_active";
      if (memberWrap) {
        memberWrap.hidden = all;
      }
    }

    templateSelect.addEventListener("change", function () {
      applyTemplate(templateSelect.value);
    });
    audienceSelect.addEventListener("change", toggleAudience);
    if (memberSearch) {
      memberSearch.addEventListener("input", function () {
        paintMembers(memberSearch.value);
      });
    }
    if (previewBtn) {
      previewBtn.addEventListener("click", function () {
        renderPreview();
      });
    }

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      setMsg("", "");
      var audience = audienceSelect.value;
      var userIds = selectedMembers();
      if (audience !== "all_active" && !userIds.length) {
        setMsg("Select at least one member, or choose all active members.", "");
        return;
      }
      sendBtn.disabled = true;
      fetch("../api/admin-email.php", {
        method: "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          template: templateSelect.value,
          audience: audience,
          userIds: userIds,
          subject: subjectInput.value.trim(),
          title: titleInput.value.trim(),
          body: bodyInput.value
        })
      }).then(function (res) {
        return res.json().then(function (data) {
          return { status: res.status, data: data };
        });
      }).then(function (result) {
        sendBtn.disabled = false;
        if (!result.data || !result.data.ok) {
          setMsg((result.data && (result.data.error || result.data.message)) || "Send failed.", "");
          return;
        }
        setMsg("", result.data.message || "Email sent.");
        return loadEmailOffice(true);
      }).catch(function () {
        sendBtn.disabled = false;
        setMsg("Could not reach the email API.", "");
      });
    });

    function loadEmailOffice(keepForm) {
      return fetch("../api/admin-email.php", { credentials: "same-origin" })
        .then(function (res) {
          if (res.status === 401 || res.status === 403) {
            window.location.href = "login";
            return null;
          }
          return res.json();
        })
        .then(function (data) {
          if (!data || !data.ok) {
            setMsg((data && data.error) || "Could not load email tools.", "");
            return;
          }
          state.templates = data.templates || [];
          state.members = data.members || [];
          state.recent = data.recent || [];
          if (smtpBanner) {
            smtpBanner.hidden = !!data.smtpConfigured;
          }
          if (placeholderHelp) {
            placeholderHelp.innerHTML = "Available placeholders: " + (data.placeholders || []).map(function (p) {
              return "<code>" + Z.escapeHtml(p) + "</code>";
            }).join(" ");
          }
          var previous = templateSelect.value;
          templateSelect.innerHTML = state.templates.map(function (tpl) {
            return '<option value="' + Z.escapeHtml(tpl.code) + '">' + Z.escapeHtml(tpl.name) + "</option>";
          }).join("");
          if (!keepForm) {
            applyTemplate(state.templates[0] ? state.templates[0].code : "custom");
          } else if (previous) {
            templateSelect.value = previous;
          }
          paintMembers(memberSearch ? memberSearch.value : "");
          paintRecent();
          toggleAudience();
        });
    }

    loadEmailOffice(false);
  }

  function initAwards() {
    var form = document.getElementById("adminAwardForm");
    if (!form || form.dataset.awardsBound === "1") {
      return;
    }
    form.dataset.awardsBound = "1";
    var body = document.getElementById("adminAwardBody");
    var grantBody = document.getElementById("adminAwardGrantBody");
    var errEl = document.getElementById("awardFormError");
    var okEl = document.getElementById("awardFormSuccess");
    var preview = document.getElementById("awardImagePreview");
    var formTitle = document.getElementById("awardFormTitle");
    var state = { awards: [], grants: [] };

    function setMsg(error, success) {
      if (errEl) {
        errEl.textContent = error || "";
      }
      if (okEl) {
        okEl.hidden = !success;
        okEl.textContent = success || "";
      }
    }

    function resetForm(keepSuccess) {
      form.reset();
      document.getElementById("awardId").value = "";
      document.getElementById("awardLeftPv").value = "1500";
      document.getElementById("awardRightPv").value = "1500";
      document.getElementById("awardCash").value = "80000";
      document.getElementById("awardSort").value = "0";
      document.getElementById("awardStatus").value = "active";
      document.getElementById("awardRemoveImage").checked = false;
      var imageInput = document.getElementById("awardImage");
      if (imageInput) {
        imageInput.value = "";
      }
      if (preview) {
        preview.innerHTML = "";
      }
      if (formTitle) {
        formTitle.textContent = "Add award";
      }
      if (!keepSuccess) {
        setMsg("", "");
      }
    }

    function paint() {
      if (!body) {
        return;
      }
      if (!state.awards.length) {
        body.innerHTML = '<tr><td colspan="6">No awards yet. Add one on the left.</td></tr>';
      } else {
        body.innerHTML = state.awards.map(function (row) {
          var img = row.imageUrl
            ? '<img src="../' + Z.escapeHtml(row.imageUrl) + '" alt="" width="40" height="40" style="object-fit:cover;border-radius:8px;">'
            : "—";
          var rewards = [];
          if (Number(row.cashAmount) > 0) {
            rewards.push(Z.formatNaira(row.cashAmount));
          }
          if (row.materialPrize) {
            rewards.push(Z.escapeHtml(row.materialPrize));
          }
          return "<tr data-id=\"" + row.id + "\">"
            + "<td>" + img + "</td>"
            + "<td><strong>" + Z.escapeHtml(row.title) + "</strong><div class=\"text-muted small\">" + Z.escapeHtml(row.description || "") + "</div></td>"
            + "<td>" + Number(row.leftPvRequired).toLocaleString("en-NG") + " / " + Number(row.rightPvRequired).toLocaleString("en-NG") + "</td>"
            + "<td>" + (rewards.join(" · ") || "—") + "</td>"
            + "<td><span class=\"" + Z.statusClass(row.status === "active" ? "Approved" : "Pending") + "\">" + Z.escapeHtml(row.status) + "</span></td>"
            + "<td class=\"action-row\"><button type=\"button\" class=\"btn btn-sm btn-outline-brand\" data-edit=\"" + row.id + "\">Edit</button>"
            + "<button type=\"button\" class=\"btn btn-sm btn-reject\" data-delete=\"" + row.id + "\">Delete</button></td></tr>";
        }).join("");
      }
      if (grantBody) {
        grantBody.innerHTML = state.grants.length
          ? state.grants.map(function (row) {
            return "<tr><td>" + Z.escapeHtml(row.grantedAt || "") + "</td><td>" + Z.escapeHtml(row.member || "") + (row.memberCode ? " <small>(" + Z.escapeHtml(row.memberCode) + ")</small>" : "") + "</td><td>" + Z.escapeHtml(row.awardTitle || "") + "</td><td>" + Z.formatNaira(row.cashAmount || 0) + "</td><td>" + Z.escapeHtml(row.materialPrize || "—") + "</td></tr>";
          }).join("")
          : '<tr><td colspan="5">No grants yet.</td></tr>';
      }
    }

    function loadAwards() {
      return fetch("../api/admin-awards.php", { credentials: "same-origin" })
        .then(function (res) {
          if (res.status === 401 || res.status === 403) {
            window.location.href = "login";
            return null;
          }
          return res.json();
        })
        .then(function (data) {
          if (!data || !data.ok) {
            setMsg((data && data.error) || "Could not load awards.", "");
            return;
          }
          state.awards = data.awards || [];
          state.grants = data.grants || [];
          paint();
        });
    }

    body.addEventListener("click", function (event) {
      var editId = event.target.getAttribute("data-edit");
      var deleteId = event.target.getAttribute("data-delete");
      if (editId) {
        var row = state.awards.filter(function (item) {
          return String(item.id) === String(editId);
        })[0];
        if (!row) {
          return;
        }
        document.getElementById("awardId").value = row.id;
        document.getElementById("awardTitle").value = row.title || "";
        document.getElementById("awardDescription").value = row.description || "";
        document.getElementById("awardLeftPv").value = row.leftPvRequired;
        document.getElementById("awardRightPv").value = row.rightPvRequired;
        document.getElementById("awardCash").value = row.cashAmount;
        document.getElementById("awardMaterial").value = row.materialPrize || "";
        document.getElementById("awardSort").value = row.sortOrder || 0;
        document.getElementById("awardStatus").value = row.status || "active";
        document.getElementById("awardRemoveImage").checked = false;
        if (preview) {
          preview.innerHTML = row.imageUrl
            ? '<img src="../' + Z.escapeHtml(row.imageUrl) + '" alt="" style="max-width:120px;border-radius:10px;">'
            : "";
        }
        if (formTitle) {
          formTitle.textContent = "Edit award";
        }
        setMsg("", "");
        return;
      }
      if (deleteId) {
        if (!window.confirm("Delete or deactivate this award?")) {
          return;
        }
        var fd = new FormData();
        fd.append("action", "delete");
        fd.append("id", deleteId);
        fetch("../api/admin-awards.php", { method: "POST", credentials: "same-origin", body: fd })
          .then(function (res) {
            return res.json();
          })
          .then(function (data) {
            if (!data || !data.ok) {
              setMsg((data && data.error) || "Delete failed.", "");
              return;
            }
            setMsg("", data.deactivated ? "Award deactivated (grants exist)." : "Award deleted.");
            resetForm();
            return loadAwards();
          });
      }
    });

    document.getElementById("awardResetBtn").addEventListener("click", resetForm);

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      setMsg("", "");
      var fd = new FormData();
      fd.append("action", "save");
      fd.append("id", String(Number(document.getElementById("awardId").value || 0)));
      fd.append("title", document.getElementById("awardTitle").value.trim());
      fd.append("description", document.getElementById("awardDescription").value.trim());
      fd.append("leftPvRequired", String(Number(document.getElementById("awardLeftPv").value || 0)));
      fd.append("rightPvRequired", String(Number(document.getElementById("awardRightPv").value || 0)));
      fd.append("cashAmount", String(Number(document.getElementById("awardCash").value || 0)));
      fd.append("materialPrize", document.getElementById("awardMaterial").value.trim());
      fd.append("sortOrder", String(Number(document.getElementById("awardSort").value || 0)));
      fd.append("status", document.getElementById("awardStatus").value || "active");
      fd.append("removeImage", document.getElementById("awardRemoveImage").checked ? "1" : "0");
      var imageInput = document.getElementById("awardImage");
      if (imageInput && imageInput.files && imageInput.files[0]) {
        fd.append("image", imageInput.files[0]);
      }
      fetch("../api/admin-awards.php", { method: "POST", credentials: "same-origin", body: fd })
        .then(function (res) {
          return res.text().then(function (text) {
            var data = null;
            try {
              data = text ? JSON.parse(text) : null;
            } catch (e) {
              data = null;
            }
            return { status: res.status, data: data, text: text };
          });
        })
        .then(function (result) {
          var data = result.data;
          if (!data || !data.ok) {
            setMsg((data && data.error) || ("Save failed (" + result.status + ")."), "");
            return;
          }
          var successMsg = data.created ? "Award created." : "Award updated.";
          resetForm(true);
          setMsg("", successMsg);
          return loadAwards();
        })
        .catch(function () {
          setMsg("Could not reach the awards API.", "");
        });
    });

    loadAwards();
  }

  document.addEventListener("DOMContentLoaded", function () {
    document.querySelectorAll(".avatar").forEach(function (node) {
      node.innerHTML = window.Zenvita.humanFace();
    });
    fetch("../api/me.php", { credentials: "same-origin" })
      .then(function (res) {
        return res.ok ? res.json() : null;
      })
      .then(function (data) {
        if (!data || !data.ok || !data.user || data.user.role !== "admin") {
          window.location.href = "login";
          return null;
        }
        return reloadOffice();
      })
      .then(function (data) {
        if (!data) {
          return;
        }
        initShell();
        initDashboard();
        initMembers();
        initNetwork();
        initCommissions();
        initWithdrawals();
        initPackages();
        fillPackageSelects();
        initTransactions();
        initSettings();
        initPayments();
        initProductsAdmin();
        initEmails();
        initAwards();
        var needsStores = document.getElementById("adminStoreBody") || document.getElementById("adminOrderBody");
        if (!needsStores) {
          return;
        }
        return loadStoreOffice().then(function () {
          initStores();
          initAdminOrders();
        });
      })
      .catch(function () {
        // Still wire awards CRUD if office payload fails — do not bounce away from this page.
        if (document.getElementById("adminAwardForm")) {
          initAwards();
          return;
        }
        window.location.href = "login";
      });
  });
})();
