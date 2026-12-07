with open('assets/js/tb_mapping_desk.js', 'r', encoding='utf-8') as f:
    text = f.read()

# 1. Update populateDropdowns for pl_groups and nature_of_expenses
old_pl = "opt.value = pg.pl_group_id;"
new_pl = "opt.value = pg.id || pg.pl_group_id;"
text = text.replace(old_pl, new_pl)

old_ne = "opt.value = ne.expense_id;"
new_ne = "opt.value = ne.id || ne.expense_id;"
text = text.replace(old_ne, new_ne)

# 2. Update renderAllocationRows for cost_centers
old_cc = """        (this.masterOptions.cost_centers || []).forEach(cc => {
          const opt = document.createElement('option');
          opt.value = cc.cost_center_id;
          opt.textContent = `${cc.cost_center_code} — ${cc.cost_center_name}`;
          if (String(cc.cost_center_id) === String(alloc.cost_center_id)) opt.selected = true;
          select.appendChild(opt);
        });"""

new_cc = """        (this.masterOptions.cost_centers || []).forEach(cc => {
          const opt = document.createElement('option');
          const ccId = cc.id || cc.cost_center_id;
          const ccCode = cc.cc_code || cc.cost_center_code;
          const ccName = cc.cc_name || cc.cost_center_name;
          opt.value = ccId;
          opt.textContent = `${ccCode} — ${ccName}`;
          if (String(ccId) === String(alloc.cost_center_id)) opt.selected = true;
          select.appendChild(opt);
        });"""

text = text.replace(old_cc, new_cc)

# 3. Default firstCc
old_first = "const firstCc = this.masterOptions.cost_centers[0]?.cost_center_id || '';"
new_first = "const firstCc = this.masterOptions.cost_centers[0]?.id || this.masterOptions.cost_centers[0]?.cost_center_id || '';"
text = text.replace(old_first, new_first)

# 4. In quickAddMaster, handle id
old_qa = "document.getElementById('mapPlGroupSelect').value = res.data.id;"
new_qa = "document.getElementById('mapPlGroupSelect').value = res.data.id || res.data.pl_group_id;"
text = text.replace(old_qa, new_qa)

with open('assets/js/tb_mapping_desk.js', 'w', encoding='utf-8', newline='\r\n') as f:
    f.write(text)

print("tb_mapping_desk.js updated with normalized property lookups")

