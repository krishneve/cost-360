/**
 * Cost360 — Trial Balance Mapping Desk Engine
 * (assets/js/tb_mapping_desk.js)
 * 
 * Provides:
 * - Dynamic Trial Balance GL accounts desk
 * - Multi-Cost-Center split allocation engine with 100% sum validation
 * - Instant master addition without page reload (live dropdown sync)
 * - Auto-map and audit version history
 */

(function(window) {
  'use strict';

  class TbMappingDesk {
    constructor() {
      this.baseUrl = window.cost360BaseUrlPrefix || '';
      this.apiUrl = this.baseUrl + 'api/tb_mapping_api.php';
      this.mastersApiUrl = this.baseUrl + 'api/masters_api.php';
      this.permissions = window.cost360Permissions || { canView: true, canCreate: true, canEdit: true, canDelete: true };

      // State
      this.accounts = [];
      this.masterOptions = { pl_groups: [], cost_centers: [], nature_of_expenses: [] };
      this.searchQuery = '';
      this.statusFilter = 'ALL';
      this.currentPage = 1;
      this.perPage = 25;

      // Active mapping target in modal
      this.activeAccount = null;
      this.currentAllocations = [];
      this.quickAddType = null; // 'pl-group', 'cost-center', 'nature-of-expense'

      // DOM
      this.tableBody = document.getElementById('tbTableBody');

      this.init();
    }

    init() {
      this.loadMasterOptions();
      this.loadMappingDesk();
    }

    /* ============================================================
       DATA FETCHING & MASTER OPTIONS SYNC
       ============================================================ */
    async loadMasterOptions() {
      try {
        const resp = await fetch(`${this.apiUrl}?action=master_options`);
        const json = await resp.json();
        if (json.status === 'success' && json.data) {
          this.masterOptions = json.data;
          this.populateDropdowns();
        }
      } catch (err) {
        console.error('Error fetching master options:', err);
      }
    }

    async loadMappingDesk() {
      this.setLoading(true);
      try {
        const resp = await fetch(`${this.apiUrl}?action=list`);
        const json = await resp.json();
        if (json.status === 'success') {
          this.accounts = json.data || [];
          this.renderDesk();
          this.updateMetrics();
        } else {
          this.showToast(json.message || 'Failed to load Trial Balance desk', 'error');
        }
      } catch (err) {
        console.error('Error loading mapping desk:', err);
        this.showToast('Network error loading Trial Balance desk', 'error');
      } finally {
        this.setLoading(false);
      }
    }

    setLoading(loading) {
      const badge = document.getElementById('tbTotalBadge');
      if (badge && loading) badge.textContent = 'Loading...';
    }

    formatINR(val) {
      if (val === null || val === undefined || isNaN(val)) return '₹0.00';
      const num = Number(val);
      const abs = Math.abs(num).toFixed(2);
      const parts = abs.split('.');
      let intPart = parts[0];
      const decPart = '.' + parts[1];

      if (intPart.length > 3) {
        const last3 = intPart.substring(intPart.length - 3);
        const others = intPart.substring(0, intPart.length - 3);
        intPart = others.replace(/\B(?=(\d{2})+(?!\d))/g, ",") + "," + last3;
      }
      return (num < 0 ? '-' : '') + '₹' + intPart + decPart;
    }

    /* ============================================================
       DESK RENDERING & PAGINATION
       ============================================================ */
    getFilteredAccounts() {
      let list = [...this.accounts];

      if (this.searchQuery) {
        const q = this.searchQuery.toLowerCase();
        list = list.filter(a => {
          const code = String(a.acc_code || '').toLowerCase();
          const desc = String(a.description || '').toLowerCase();
          return code.includes(q) || desc.includes(q);
        });
      }

      if (this.statusFilter === 'UNMAPPED') {
        list = list.filter(a => !a.is_mapped);
      } else if (this.statusFilter === 'MAPPED') {
        list = list.filter(a => a.is_mapped);
      }

      return list;
    }

    renderDesk() {
      const filtered = this.getFilteredAccounts();
      const total = filtered.length;
      const totalPages = Math.ceil(total / this.perPage) || 1;
      if (this.currentPage > totalPages) this.currentPage = totalPages;

      const startIndex = (this.currentPage - 1) * this.perPage;
      const endIndex = Math.min(startIndex + this.perPage, total);
      const pageAccounts = filtered.slice(startIndex, endIndex);

      this.tableBody.innerHTML = '';

      if (pageAccounts.length === 0) {
        this.tableBody.innerHTML = `
          <tr>
            <td colspan="7" style="text-align: center; padding: 3rem 1rem; color: #94A3B8;">
              <div style="font-size: 1rem; font-weight: 700; color: #475569;">No Trial Balance accounts found</div>
              <div style="font-size: 0.8rem; margin-top: 0.35rem;">Ensure Trial Balance has been uploaded for this accounting period.</div>
            </td>
          </tr>
        `;
      } else {
        pageAccounts.forEach(acc => {
          const tr = document.createElement('tr');
          const isMapped = Boolean(acc.is_mapped);

          // Closing Balance formatting
          const bal = Number(acc.closing_balance || 0);
          const isCredit = bal < 0;

          // Split chips
          let splitHtml = '';
          if (acc.allocations && acc.allocations.length > 0) {
            acc.allocations.forEach(al => {
              const pct = (Number(al.allocation_ratio || 0) * 100).toFixed(0);
              splitHtml += `<span class="c360-split-chip" title="${al.cost_center_name || ''}">${al.cost_center_code} (${pct}%)</span>`;
            });
          } else {
            splitHtml = '<span style="color: #94A3B8; font-size: 0.76rem;">—</span>';
          }

          tr.innerHTML = `
            <td>
              <div style="font-weight: 700; color: #0F172A; font-family: monospace; font-size: 0.88rem;">${acc.acc_code}</div>
              <div style="font-size: 0.78rem; color: #64748B;">${acc.description || 'General Ledger Account'}</div>
            </td>
            <td style="text-align: right; font-weight: 700; font-family: monospace;">
              <div>${this.formatINR(bal)}</div>
              <span class="c360-badge ${isCredit ? 'c360-badge-purple' : 'c360-badge-cyan'}" style="font-size: 0.65rem; padding: 0.1rem 0.35rem;">
                ${isCredit ? 'CR' : 'DR'}
              </span>
            </td>
            <td>
              ${acc.pl_group_name ? `
                <div style="font-weight: 700; color: #0C4A6E; font-size: 0.82rem;">${acc.pl_group_name}</div>
                <code style="font-size: 0.72rem; color: #0284C7;">${acc.pl_group_code}</code>
              ` : `
                <span style="color: #D97706; font-size: 0.76rem; font-weight: 600;">⚠ Unmapped</span>
              `}
            </td>
            <td>
              ${acc.nature_of_expense ? `
                <span class="c360-badge c360-badge-cyan">${acc.nature_of_expense}</span>
                <div style="font-size: 0.72rem; color: #64748B; margin-top: 2px;">${acc.expense_category || ''}</div>
              ` : `
                <span style="color: #D97706; font-size: 0.76rem; font-weight: 600;">⚠ Unmapped</span>
              `}
            </td>
            <td>
              ${splitHtml}
            </td>
            <td style="text-align: center;">
              <span class="c360-badge ${isMapped ? 'c360-badge-green' : 'c360-badge-amber'}">
                ${isMapped ? 'Mapped' : 'Unmapped'}
              </span>
            </td>
            <td style="text-align: right;">
              <div style="display: inline-flex; align-items: center; gap: 0.3rem;">
                ${this.permissions.canEdit ? `
                  <button type="button" class="c360-btn-secondary" style="height: 28px; padding: 0 0.55rem; font-size: 0.75rem;" onclick="tbDesk.openMapModal('${acc.acc_code}')">
                    ${isMapped ? 'Edit' : 'Map'}
                  </button>
                ` : ''}
                ${isMapped && this.permissions.canEdit ? `
                  <button type="button" class="c360-action-icon-btn btn-delete" title="Reset Mapping to Unmapped" onclick="tbDesk.unmapAccount('${acc.acc_code}')">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                  </button>
                ` : ''}
                <button type="button" class="c360-action-icon-btn" title="View Version Trail" onclick="tbDesk.openHistoryModal('${acc.acc_code}')">
                  <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                </button>
              </div>
            </td>
          `;
          this.tableBody.appendChild(tr);
        });
      }

      this.renderPagination(totalPages, startIndex, endIndex, total);
    }

    renderPagination(totalPages, startIndex, endIndex, total) {
      const info = document.getElementById('tbPaginationInfo');
      if (info) {
        info.textContent = `Showing ${total > 0 ? startIndex + 1 : 0} to ${endIndex} of ${total} accounts`;
      }

      const ctrls = document.getElementById('tbPaginationControls');
      if (!ctrls) return;

      let html = '';
      html += `<button type="button" class="c360-page-btn" onclick="tbDesk.goToPage(1)" ${this.currentPage === 1 ? 'disabled' : ''}>&laquo;</button>`;
      html += `<button type="button" class="c360-page-btn" onclick="tbDesk.goToPage(${this.currentPage - 1})" ${this.currentPage === 1 ? 'disabled' : ''}>&lsaquo;</button>`;

      const startP = Math.max(1, this.currentPage - 2);
      const endP = Math.min(totalPages, startP + 4);

      for (let p = startP; p <= endP; p++) {
        html += `<button type="button" class="c360-page-btn ${p === this.currentPage ? 'active' : ''}" onclick="tbDesk.goToPage(${p})">${p}</button>`;
      }

      html += `<button type="button" class="c360-page-btn" onclick="tbDesk.goToPage(${this.currentPage + 1})" ${this.currentPage === totalPages ? 'disabled' : ''}>&rsaquo;</button>`;
      html += `<button type="button" class="c360-page-btn" onclick="tbDesk.goToPage(${totalPages})" ${this.currentPage === totalPages ? 'disabled' : ''}>&raquo;</button>`;

      ctrls.innerHTML = html;
    }

    goToPage(p) {
      this.currentPage = p;
      this.renderDesk();
    }

    updateMetrics() {
      const total = this.accounts.length;
      const mapped = this.accounts.filter(a => a.is_mapped).length;
      const unmapped = total - mapped;
      const pct = total > 0 ? Math.round((mapped / total) * 100) : 0;

      let totalSplits = 0;
      this.accounts.forEach(a => {
        if (a.allocations && a.allocations.length > 1) totalSplits++;
      });

      const bTotal = document.getElementById('tbTotalBadge');
      if (bTotal) bTotal.textContent = `${total} Accounts (${pct}% Mapped)`;

      const kTotal = document.getElementById('kpiTbTotal');
      if (kTotal) kTotal.textContent = total;

      const kMapped = document.getElementById('kpiTbMapped');
      if (kMapped) kMapped.textContent = mapped;

      const kPct = document.getElementById('kpiTbMappedPercent');
      if (kPct) kPct.textContent = `${pct}% Financial Coverage`;

      const kUnmapped = document.getElementById('kpiTbUnmapped');
      if (kUnmapped) kUnmapped.textContent = unmapped;

      const kSplits = document.getElementById('kpiTbSplits');
      if (kSplits) kSplits.textContent = totalSplits;
    }

    /* ============================================================
       MAPPING MODAL & 1:MANY SPLIT ALLOCATOR
       ============================================================ */
    openMapModal(accCode) {
      const acc = this.accounts.find(a => a.acc_code === accCode);
      if (!acc) return;
      this.activeAccount = acc;

      document.getElementById('mapModalTitle').textContent = `Map GL Account: ${acc.acc_code}`;
      document.getElementById('modalAccDisplay').textContent = `${acc.acc_code} — ${acc.description || ''}`;
      document.getElementById('modalBalanceDisplay').textContent = `Closing Balance: ${this.formatINR(acc.closing_balance)}`;
      document.getElementById('mapNotesInput').value = acc.notes || '';

      this.populateDropdowns();

      // Pre-select P&L Group
      const plSelect = document.getElementById('mapPlGroupSelect');
      if (acc.pl_group_id) plSelect.value = acc.pl_group_id;
      else plSelect.value = '';

      // Pre-select Nature of Expense
      const natSelect = document.getElementById('mapNatureSelect');
      if (acc.nature_of_expense_id) natSelect.value = acc.nature_of_expense_id;
      else natSelect.value = '';

      // Setup Allocations
      if (acc.allocations && acc.allocations.length > 0) {
        this.currentAllocations = acc.allocations.map(al => ({
          cost_center_id: al.cost_center_id,
          percentage: Number(al.allocation_percentage || (Number(al.allocation_ratio) * 100)).toFixed(2)
        }));
      } else {
        // Default to 1 single split at 100%
        const firstCc = this.masterOptions.cost_centers[0]?.id || this.masterOptions.cost_centers[0]?.cost_center_id || '';
        this.currentAllocations = [{
          cost_center_id: firstCc,
          percentage: '100.00'
        }];
      }

      this.renderAllocationRows();
      document.getElementById('mapAccountModal').classList.add('open');
    }

    closeMapModal() {
      document.getElementById('mapAccountModal').classList.remove('open');
      this.activeAccount = null;
    }

    populateDropdowns() {
      const plSelect = document.getElementById('mapPlGroupSelect');
      if (plSelect) {
        const curVal = plSelect.value;
        plSelect.innerHTML = '<option value="">-- Select P&L Group --</option>';
        (this.masterOptions.pl_groups || []).forEach(pg => {
          const opt = document.createElement('option');
          opt.value = pg.id || pg.pl_group_id;
          opt.textContent = `${pg.pl_group_code} — ${pg.pl_group_name}`;
          plSelect.appendChild(opt);
        });
        if (curVal) plSelect.value = curVal;
      }

      const natSelect = document.getElementById('mapNatureSelect');
      if (natSelect) {
        const curVal = natSelect.value;
        natSelect.innerHTML = '<option value="">-- Select Nature of Expense --</option>';
        (this.masterOptions.nature_of_expenses || []).forEach(ne => {
          const opt = document.createElement('option');
          opt.value = ne.id || ne.expense_id;
          opt.textContent = `${ne.expense_code} — ${ne.nature_of_expense} (${ne.expense_category || ''})`;
          natSelect.appendChild(opt);
        });
        if (curVal) natSelect.value = curVal;
      }
    }

    renderAllocationRows() {
      const container = document.getElementById('allocRowsContainer');
      container.innerHTML = '';

      this.currentAllocations.forEach((alloc, idx) => {
        const rowDiv = document.createElement('div');
        rowDiv.className = 'c360-alloc-row';

        // Cost Center Select
        const select = document.createElement('select');
        select.className = 'c360-mapping-select';
        select.style.flex = '2';
        select.innerHTML = '<option value="">-- Select Cost Center --</option>';
        (this.masterOptions.cost_centers || []).forEach(cc => {
          const opt = document.createElement('option');
          const ccId = cc.id || cc.cost_center_id;
          const ccCode = cc.cc_code || cc.cost_center_code;
          const ccName = cc.cc_name || cc.cost_center_name;
          opt.value = ccId;
          opt.textContent = `${ccCode} — ${ccName}`;
          if (String(ccId) === String(alloc.cost_center_id)) opt.selected = true;
          select.appendChild(opt);
        });
        select.onchange = (e) => {
          this.currentAllocations[idx].cost_center_id = e.target.value;
        };

        // Percentage Input
        const pctInput = document.createElement('input');
        pctInput.type = 'number';
        pctInput.step = '0.01';
        pctInput.min = '0.01';
        pctInput.max = '100';
        pctInput.className = 'c360-search-input';
        pctInput.style.flex = '1';
        pctInput.style.textAlign = 'right';
        pctInput.value = alloc.percentage;
        pctInput.placeholder = '100.00';
        pctInput.oninput = (e) => {
          this.currentAllocations[idx].percentage = e.target.value;
          this.updateAllocationSum();
        };

        const pctLabel = document.createElement('span');
        pctLabel.textContent = '%';
        pctLabel.style.fontWeight = '700';
        pctLabel.style.color = '#64748B';

        // Remove row button (only if more than 1 row)
        const delBtn = document.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'c360-action-icon-btn btn-delete';
        delBtn.innerHTML = '✖';
        delBtn.title = 'Remove Split';
        if (this.currentAllocations.length <= 1) {
          delBtn.style.visibility = 'hidden';
        } else {
          delBtn.onclick = () => this.removeAllocRow(idx);
        }

        rowDiv.appendChild(select);
        rowDiv.appendChild(pctInput);
        rowDiv.appendChild(pctLabel);
        rowDiv.appendChild(delBtn);
        container.appendChild(rowDiv);
      });

      this.updateAllocationSum();
    }

    addAllocRow() {
      // Calculate remaining percentage
      let currentTotal = 0;
      this.currentAllocations.forEach(a => currentTotal += Number(a.percentage || 0));
      const remaining = Math.max(0, 100 - currentTotal);

      const firstCc = this.masterOptions.cost_centers[0]?.id || this.masterOptions.cost_centers[0]?.cost_center_id || '';
      this.currentAllocations.push({
        cost_center_id: firstCc,
        percentage: remaining > 0 ? remaining.toFixed(2) : '0.00'
      });

      this.renderAllocationRows();
    }

    removeAllocRow(idx) {
      if (this.currentAllocations.length <= 1) return;
      this.currentAllocations.splice(idx, 1);
      this.renderAllocationRows();
    }

    updateAllocationSum() {
      let sum = 0;
      this.currentAllocations.forEach(a => sum += Number(a.percentage || 0));

      const sumRounded = Math.round(sum * 100) / 100;
      const sumValEl = document.getElementById('allocSumVal');
      const saveBtn = document.getElementById('btnSaveMapping');

      if (sumValEl) {
        sumValEl.textContent = sumRounded.toFixed(2) + '%';
        if (Math.abs(sumRounded - 100.0) < 0.01) {
          sumValEl.style.color = '#059669';
          if (saveBtn) saveBtn.disabled = false;
        } else {
          sumValEl.style.color = '#DC2626';
          if (saveBtn) saveBtn.disabled = true;
        }
      }
    }

    async saveMapping() {
      if (!this.activeAccount) return;

      const plGroupId = document.getElementById('mapPlGroupSelect').value;
      const natureId  = document.getElementById('mapNatureSelect').value;
      const notes     = document.getElementById('mapNotesInput').value;

      if (!plGroupId) {
        alert('Please select a P&L Group');
        return;
      }
      if (!natureId) {
        alert('Please select a Nature of Expense');
        return;
      }

      // Validate Allocations
      let sum = 0;
      const formattedAllocations = [];
      for (const al of this.currentAllocations) {
        if (!al.cost_center_id) {
          alert('Please select a Cost Center for every split row');
          return;
        }
        const pct = parseFloat(al.percentage);
        if (isNaN(pct) || pct <= 0) {
          alert('Every allocation split percentage must be greater than 0%');
          return;
        }
        sum += pct;
        formattedAllocations.push({
          cost_center_id: parseInt(al.cost_center_id, 10),
          allocation_ratio: (pct / 100).toFixed(4),
          allocation_percentage: pct.toFixed(2)
        });
      }

      if (Math.abs(sum - 100.0) > 0.01) {
        alert(`Allocation split sum must equal exactly 100.00%. Current total is ${sum.toFixed(2)}%`);
        return;
      }

      const saveBtn = document.getElementById('btnSaveMapping');
      saveBtn.disabled = true;
      saveBtn.textContent = 'Persisting Mapping...';

      try {
        const payload = {
          acc_code: this.activeAccount.acc_code,
          pl_group_id: parseInt(plGroupId, 10),
          nature_of_expense_id: parseInt(natureId, 10),
          mapping_status: 'Mapped',
          notes: notes,
          allocations: formattedAllocations
        };

        const resp = await fetch(`${this.apiUrl}?action=map`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
        const res = await resp.json();

        if (res.status === 'success') {
          this.showToast(`Account ${this.activeAccount.acc_code} mapped successfully!`, 'success');
          this.closeMapModal();
          await this.loadMappingDesk();
        } else {
          alert(res.message || 'Mapping failed');
        }
      } catch (err) {
        console.error('Error saving mapping:', err);
        alert('Network error while saving mapping');
      } finally {
        saveBtn.disabled = false;
        saveBtn.textContent = 'Save Mapping';
      }
    }

    async unmapAccount(accCode) {
      if (!confirm(`Are you sure you want to unmap GL account '${accCode}'? Status will revert to Unmapped.`)) {
        return;
      }

      try {
        const resp = await fetch(`${this.apiUrl}?action=unmap`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ acc_code: accCode })
        });
        const res = await resp.json();

        if (res.status === 'success') {
          this.showToast(`Account ${accCode} reverted to Unmapped`, 'info');
          await this.loadMappingDesk();
        } else {
          alert(res.message || 'Unmap failed');
        }
      } catch (err) {
        console.error('Error unmapping account:', err);
      }
    }

    async autoMapAccounts() {
      if (!confirm('Run auto-mapping engine to match unmapped accounts against prior approved period mappings?')) {
        return;
      }

      try {
        const resp = await fetch(`${this.apiUrl}?action=auto_map`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({})
        });
        const res = await resp.json();

        if (res.status === 'success') {
          const autoCount = res.data?.auto_mapped_count || 0;
          this.showToast(`Auto-map completed: ${autoCount} account(s) mapped!`, 'success');
          await this.loadMappingDesk();
        } else {
          alert(res.message || 'Auto-map failed');
        }
      } catch (err) {
        console.error('Error executing auto-map:', err);
      }
    }

    /* ============================================================
       QUICK ADD MASTER (INSTANT LIVE SYNC WITHOUT RELOAD)
       ============================================================ */
    quickAddMaster(type) {
      this.quickAddType = type;
      const modal = document.getElementById('quickAddMasterModal');
      const title = document.getElementById('quickAddTitle');
      const extraGroup = document.getElementById('qaExtraGroup');
      const extraLabel = document.getElementById('qaExtraLabel');

      document.getElementById('qaCodeInput').value = '';
      document.getElementById('qaNameInput').value = '';
      document.getElementById('qaDescInput').value = '';
      document.getElementById('qaExtraInput').value = '';

      if (type === 'pl-group') {
        title.textContent = 'Quick Add P&L Group';
        extraGroup.style.display = 'block';
        extraLabel.textContent = 'Display Order:';
        document.getElementById('qaExtraInput').value = '10';
      } else if (type === 'cost-center') {
        title.textContent = 'Quick Add Cost Center';
        extraGroup.style.display = 'block';
        extraLabel.textContent = 'Department:';
      } else if (type === 'nature-of-expense') {
        title.textContent = 'Quick Add Nature of Expense';
        extraGroup.style.display = 'block';
        extraLabel.textContent = 'Expense Category (e.g. Raw Material, Factory Overhead):';
        document.getElementById('qaExtraInput').value = 'Factory Overhead';
      }

      modal.classList.add('open');
      document.getElementById('qaCodeInput').focus();
    }

    closeQuickAddModal() {
      document.getElementById('quickAddMasterModal').classList.remove('open');
      this.quickAddType = null;
    }

    async submitQuickAddMaster() {
      const type = this.quickAddType;
      const code = document.getElementById('qaCodeInput').value.trim();
      const name = document.getElementById('qaNameInput').value.trim();
      const desc = document.getElementById('qaDescInput').value.trim();
      const extra = document.getElementById('qaExtraInput').value.trim();

      if (!code || !name) {
        alert('Code and Name are required');
        return;
      }

      let moduleKey = '';
      const payload = { status: 'Active' };

      if (type === 'pl-group') {
        moduleKey = 'pl-groups';
        payload.pl_group_code = code.toUpperCase();
        payload.pl_group_name = name;
        payload.description = desc;
        payload.display_order = parseInt(extra, 10) || 10;
      } else if (type === 'cost-center') {
        moduleKey = 'cost-centers';
        payload.cost_center_code = code.toUpperCase();
        payload.cost_center_name = name;
        payload.description = desc;
        payload.department = extra;
      } else if (type === 'nature-of-expense') {
        moduleKey = 'nature-of-expenses';
        payload.expense_code = code.toUpperCase();
        payload.nature_of_expense = name;
        payload.description = desc;
        payload.expense_category = extra || 'Raw Material';
      }

      try {
        const resp = await fetch(`${this.mastersApiUrl}?module=${moduleKey}&action=create`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
        const res = await resp.json();

        if (res.status === 'success') {
          this.showToast(`Created ${name} successfully! Available immediately.`, 'success');
          this.closeQuickAddModal();

          // Refresh master options immediately
          await this.loadMasterOptions();

          // Auto-select in current mapping modal
          if (type === 'pl-group') {
            document.getElementById('mapPlGroupSelect').value = res.data.id || res.data.pl_group_id;
          } else if (type === 'nature-of-expense') {
            document.getElementById('mapNatureSelect').value = res.data.id;
          } else if (type === 'cost-center') {
            // Update last allocation row with new Cost Center
            if (this.currentAllocations.length > 0) {
              this.currentAllocations[this.currentAllocations.length - 1].cost_center_id = res.data.id;
              this.renderAllocationRows();
            }
          }
        } else {
          alert(res.message || 'Creation failed');
        }
      } catch (err) {
        console.error('Error creating master:', err);
        alert('Network error while creating master');
      }
    }

    /* ============================================================
       VERSION TRAIL / AUDIT HISTORY
       ============================================================ */
    async openHistoryModal(accCode) {
      const modal = document.getElementById('mappingHistoryModal');
      const body = document.getElementById('historyModalBody');
      document.getElementById('historyModalTitle').textContent = `Mapping History: ${accCode}`;

      body.innerHTML = '<div style="padding: 2rem; text-align: center; color: #64748B;">Loading version history...</div>';
      modal.classList.add('open');

      try {
        const resp = await fetch(`${this.apiUrl}?action=history&acc_code=${encodeURIComponent(accCode)}`);
        const json = await resp.json();

        if (json.status === 'success' && json.data) {
          const list = json.data;
          if (list.length === 0) {
            body.innerHTML = '<div style="padding: 2rem; text-align: center; color: #94A3B8;">No mapping history records found.</div>';
          } else {
            let html = `
              <table style="width: 100%; border-collapse: collapse; font-size: 0.82rem;">
                <thead style="background: #F8FAFC;">
                  <tr style="border-bottom: 2px solid #CBD5E1;">
                    <th style="padding: 0.5rem; text-align: left;">Version</th>
                    <th style="padding: 0.5rem; text-align: left;">P&L Group</th>
                    <th style="padding: 0.5rem; text-align: left;">Nature</th>
                    <th style="padding: 0.5rem; text-align: left;">Cost Center Split</th>
                    <th style="padding: 0.5rem; text-align: center;">Status</th>
                    <th style="padding: 0.5rem; text-align: right;">Updated At</th>
                  </tr>
                </thead>
                <tbody>
            `;
            list.forEach(item => {
              html += `
                <tr style="border-bottom: 1px solid #EEF2F6;">
                  <td style="padding: 0.5rem; font-weight: 800; color: #0369A1;">v${item.mapping_version || 1}</td>
                  <td style="padding: 0.5rem;">${item.pl_group_name || '—'}</td>
                  <td style="padding: 0.5rem;">${item.nature_of_expense || '—'}</td>
                  <td style="padding: 0.5rem; font-family: monospace;">${item.cost_center_code || '—'} (${(Number(item.allocation_ratio || 0) * 100).toFixed(0)}%)</td>
                  <td style="padding: 0.5rem; text-align: center;">
                    <span class="c360-badge c360-badge-green">${item.mapping_status || 'Mapped'}</span>
                  </td>
                  <td style="padding: 0.5rem; text-align: right; font-size: 0.74rem; color: #64748B;">${item.updated_at ? item.updated_at.slice(0, 16) : '—'}</td>
                </tr>
              `;
            });
            html += `</tbody></table>`;
            body.innerHTML = html;
          }
        }
      } catch (err) {
        body.innerHTML = '<div style="padding: 2rem; text-align: center; color: #DC2626;">Error loading version trail.</div>';
      }
    }

    closeHistoryModal() {
      document.getElementById('mappingHistoryModal').classList.remove('open');
    }

    /* ============================================================
       SEARCH & FILTERS
       ============================================================ */
    onSearch(q) {
      this.searchQuery = q.trim();
      this.currentPage = 1;
      this.renderDesk();
    }

    onFilterStatus(st, btn) {
      this.statusFilter = st;
      document.querySelectorAll('.c360-filter-pill[data-status]').forEach(el => el.classList.remove('active'));
      if (btn) btn.classList.add('active');
      this.currentPage = 1;
      this.renderDesk();
    }

    showToast(message, type = 'info') {
      const container = document.getElementById('toastContainer') || document.body;
      const toast = document.createElement('div');
      toast.className = `c360-toast c360-toast-${type}`;

      let icon = 'ℹ️';
      if (type === 'success') icon = '✔';
      if (type === 'error')   icon = '✖';
      if (type === 'warning') icon = '⚠';

      toast.innerHTML = `<span>${icon}</span><span style="flex: 1;">${message}</span>`;
      container.appendChild(toast);

      setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transition = 'opacity 0.3s ease';
        setTimeout(() => toast.remove(), 300);
      }, 4000);
    }
  }

  window.addEventListener('DOMContentLoaded', () => {
    window.tbDesk = new TbMappingDesk();
  });

})(window);
