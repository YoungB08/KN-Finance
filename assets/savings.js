const state = {
  overview: null,
  activeGoalId: null,
};

const els = {
  savingsSubtitle: document.getElementById('savingsSubtitle'),
  tpbankConfigNotice: document.getElementById('tpbankConfigNotice'),
  globalErrorBanner: document.getElementById('globalErrorBanner'),
  globalErrorText: document.getElementById('globalErrorText'),
  retryLoadBtn: document.getElementById('retryLoadBtn'),
  syncTpbankBtn: document.getElementById('syncTpbankBtn'),
  openGoalDialogBtn: document.getElementById('openGoalDialogBtn'),

  kpiTpbankBalance: document.getElementById('kpiTpbankBalance'),
  kpiTpbankMeta: document.getElementById('kpiTpbankMeta'),
  kpiAllocatedTotal: document.getElementById('kpiAllocatedTotal'),
  kpiGoalsCount: document.getElementById('kpiGoalsCount'),
  kpiUnallocated: document.getElementById('kpiUnallocated'),
  kpiOverallPct: document.getElementById('kpiOverallPct'),
  kpiTargetTotal: document.getElementById('kpiTargetTotal'),

  goalsList: document.getElementById('goalsList'),
  tpbankTxCount: document.getElementById('tpbankTxCount'),
  tpbankTxList: document.getElementById('tpbankTxList'),

  goalDialog: document.getElementById('goalDialog'),
  goalForm: document.getElementById('goalForm'),
  goalDialogTitle: document.getElementById('goalDialogTitle'),
  closeGoalDialogBtn: document.getElementById('closeGoalDialogBtn'),
  cancelGoalBtn: document.getElementById('cancelGoalBtn'),
  deleteGoalBtn: document.getElementById('deleteGoalBtn'),
  saveGoalBtn: document.getElementById('saveGoalBtn'),
  goalIdInput: document.getElementById('goalIdInput'),
  goalNameInput: document.getElementById('goalNameInput'),
  goalTargetInput: document.getElementById('goalTargetInput'),
  goalDateInput: document.getElementById('goalDateInput'),
  goalNoteInput: document.getElementById('goalNoteInput'),
  goalFormError: document.getElementById('goalFormError'),

  allocDialog: document.getElementById('allocDialog'),
  closeAllocDialogBtn: document.getElementById('closeAllocDialogBtn'),
  closeAllocFooterBtn: document.getElementById('closeAllocFooterBtn'),
  allocDialogSubtitle: document.getElementById('allocDialogSubtitle'),
  allocForm: document.getElementById('allocForm'),
  allocGoalIdInput: document.getElementById('allocGoalIdInput'),
  allocTxIdInput: document.getElementById('allocTxIdInput'),
  allocTypeInput: document.getElementById('allocTypeInput'),
  allocTypeBtns: Array.from(document.querySelectorAll('[data-alloc-type]')),
  allocAmountInput: document.getElementById('allocAmountInput'),
  allocNoteInput: document.getElementById('allocNoteInput'),
  allocFormError: document.getElementById('allocFormError'),
  saveAllocBtn: document.getElementById('saveAllocBtn'),
  allocHistoryCount: document.getElementById('allocHistoryCount'),
  allocHistoryList: document.getElementById('allocHistoryList'),

  toastRegion: document.getElementById('toastRegion'),
};

const vndFmt = new Intl.NumberFormat('vi-VN');
const formatVnd = (n) => `${vndFmt.format(Math.abs(Math.round(Number(n) || 0)))} ₫`;

function createEl(tag, className = '', text = '') {
  const el = document.createElement(tag);
  if (className) el.className = className;
  if (text !== '') el.textContent = text;
  return el;
}

function showToast(msg, variant = 'success') {
  const t = createEl('div', `toast ${variant}`, msg);
  els.toastRegion.appendChild(t);
  setTimeout(() => t.remove(), 4000);
}

async function apiRequest(route, { method = 'GET', params = {}, body = null } = {}) {
  const sp = new URLSearchParams({ route });
  for (const [k, v] of Object.entries(params)) {
    if (v !== '' && v !== null && v !== undefined) sp.set(k, String(v));
  }
  const upper = method.toUpperCase();
  const headers = { Accept: 'application/json' };
  let fetchMethod = upper;
  if (upper === 'PATCH' || upper === 'DELETE') {
    fetchMethod = 'POST';
    headers['X-HTTP-Method-Override'] = upper;
  }
  let fetchBody;
  if (body !== null) {
    headers['Content-Type'] = 'application/json';
    fetchBody = JSON.stringify(body);
  }
  const res = await fetch(`api.php?${sp.toString()}`, { method: fetchMethod, headers, body: fetchBody, cache: 'no-store' });
  const data = await res.json().catch(() => null);
  if (!res.ok) throw new Error(data?.error || `HTTP ${res.status}`);
  return data;
}

function renderOverview() {
  const ov = state.overview;
  if (!ov) return;

  els.tpbankConfigNotice.classList.toggle('hidden', Boolean(ov.savings_bank_configured));
  els.syncTpbankBtn.disabled = !ov.savings_bank_configured;

  const bank = ov.bank_account;
  els.kpiTpbankBalance.textContent = formatVnd(ov.bank_balance);
  if (bank) {
    const label = `${bank.bank_short_name || 'TPBank'}${bank.account_last4 ? ' ••••' + bank.account_last4 : ''}`;
    els.kpiTpbankMeta.textContent = ov.last_sync_at ? `${label} · Sync ${ov.last_sync_at}` : label;
  } else {
    els.kpiTpbankMeta.textContent = ov.savings_bank_configured ? 'Bấm "Đồng bộ TPBank" để kéo số dư' : 'Chưa cấu hình TK TPBank';
  }

  els.kpiAllocatedTotal.textContent = formatVnd(ov.allocated_total);
  els.kpiGoalsCount.textContent = `${(ov.goals || []).length} hũ mục tiêu`;

  const unalloc = Number(ov.unallocated_balance) || 0;
  els.kpiUnallocated.textContent = unalloc < 0 ? `-${formatVnd(unalloc)}` : formatVnd(unalloc);
  els.kpiUnallocated.classList.toggle('text-in', unalloc > 0);
  els.kpiUnallocated.classList.toggle('text-out', unalloc < 0);

  els.kpiOverallPct.textContent = `${ov.overall_percent || 0}%`;
  els.kpiTargetTotal.textContent = `Mục tiêu: ${formatVnd(ov.target_total)}`;

  renderGoals(ov.goals || []);
  renderTpbankTxs(ov.transactions || [], ov.goals || []);

  if (els.allocDialog.open && state.activeGoalId !== null) {
    const active = (ov.goals || []).find((g) => g.id === state.activeGoalId);
    if (active) renderAllocHistory(active);
  }
}

function renderGoals(goals) {
  els.goalsList.replaceChildren();
  if (!goals.length) {
    const empty = createEl('div', 'empty-state');
    empty.appendChild(createEl('h3', '', 'Chưa có hũ tiết kiệm nào'));
    empty.appendChild(createEl('p', '', 'Tạo hũ đầu tiên (VD: Quỹ khẩn cấp, Du lịch, Mua thiết bị...) để chia tiền từ TK TPBank.'));
    const btn = createEl('button', 'btn-candy btn-sm', '+ Tạo hũ đầu tiên');
    btn.type = 'button';
    btn.addEventListener('click', () => openGoalModal(null));
    empty.appendChild(btn);
    els.goalsList.appendChild(empty);
    return;
  }

  for (const g of goals) {
    const isDone = g.status === 'completed' || g.current_amount >= g.target_amount;
    const card = createEl('article', `debt-card${isDone ? ' is-settled' : ''}`);

    const top = createEl('div', 'debt-card-top');
    const idWrap = createEl('div', 'debt-identity');
    idWrap.appendChild(createEl('span', `badge-status ${isDone ? 'badge-in' : 'badge-candy'}`, isDone ? 'ĐẠT MỤC TIÊU' : 'ĐANG TÍCH LŨY'));
    idWrap.appendChild(createEl('strong', 'debt-person', g.name));
    const rightMeta = createEl('span', 'debt-date font-metric', g.target_date ? `Đích: ${g.target_date}` : '');
    top.append(idWrap, rightMeta);

    const mid = createEl('div', 'debt-card-mid');
    const desc = createEl('div', 'debt-desc');
    desc.appendChild(createEl('p', 'debt-reason', g.note || 'Quỹ tiết kiệm giữ tại TPBank'));
    const amounts = createEl('div', 'debt-amounts');
    amounts.append(
      createEl('span', 'debt-amount-label', 'Đang giữ'),
      createEl('strong', 'debt-amount-remaining font-metric text-in', formatVnd(g.current_amount)),
    );
    mid.append(desc, amounts);

    const prog = createEl('div', 'debt-progress-wrap');
    const progMeta = createEl('div', 'debt-progress-meta font-metric');
    progMeta.append(
      createEl('span', '', `Mục tiêu: ${formatVnd(g.target_amount)} (còn thiếu ${formatVnd(g.remaining_amount)})`),
      createEl('span', '', `${g.percent}%`),
    );
    const track = createEl('div', 'debt-progress-track');
    const fill = createEl('div', 'debt-progress-fill is-in');
    fill.style.width = `${Math.min(100, g.percent)}%`;
    track.appendChild(fill);
    prog.append(progMeta, track);

    const actions = createEl('div', 'debt-card-actions');
    const left = createEl('div', 'debt-actions-group');
    const right = createEl('div', 'debt-actions-group');

    const allocBtn = createEl('button', 'btn-candy btn-sm', 'Nạp / Rút');
    allocBtn.type = 'button';
    allocBtn.addEventListener('click', () => openAllocModal(g));
    left.appendChild(allocBtn);

    const editBtn = createEl('button', 'btn-ghost btn-sm', 'Sửa hũ');
    editBtn.type = 'button';
    editBtn.addEventListener('click', () => openGoalModal(g));
    right.appendChild(editBtn);

    actions.append(left, right);
    card.append(top, mid, prog, actions);
    els.goalsList.appendChild(card);
  }
}

function renderTpbankTxs(txs, goals) {
  els.tpbankTxCount.textContent = `${txs.length} GD`;
  els.tpbankTxList.replaceChildren();
  if (!txs.length) {
    els.tpbankTxList.appendChild(createEl('p', 'section-subtitle', 'Chưa có biến động TK TPBank nào được đồng bộ.'));
    return;
  }

  for (const tx of txs) {
    const isIn = tx.transfer_type === 'in';
    const row = createEl('div', 'rule-item');
    const info = createEl('div', 'rule-info');
    const head = createEl('div', 'rule-head');
    head.appendChild(createEl('strong', `font-metric ${isIn ? 'text-in' : 'text-out'}`, `${isIn ? '+' : '-'}${formatVnd(tx.amount)}`));
    head.appendChild(createEl('span', 'badge-status badge-neutral font-metric', String(tx.transaction_date || '').slice(0, 16)));
    info.appendChild(head);
    if (tx.transaction_content) {
      info.appendChild(createEl('p', 'rule-reason font-metric', tx.transaction_content));
    }

    const actions = createEl('div', 'rule-actions');
    if (isIn && goals.length > 0) {
      const quickBtn = createEl('button', 'btn-glass btn-sm', 'Chia vào hũ');
      quickBtn.type = 'button';
      quickBtn.addEventListener('click', () => {
        openAllocModal(goals[0], {
          type: 'deposit',
          amount: tx.amount,
          note: `Từ GD TPBank #${tx.id}`,
          txId: tx.id,
        });
      });
      actions.appendChild(quickBtn);
    }
    row.append(info, actions);
    els.tpbankTxList.appendChild(row);
  }
}

function openGoalModal(goal) {
  els.goalFormError.classList.add('hidden');
  if (goal) {
    els.goalDialogTitle.textContent = 'Chỉnh sửa hũ tiết kiệm';
    els.goalIdInput.value = String(goal.id);
    els.goalNameInput.value = goal.name || '';
    els.goalTargetInput.value = String(goal.target_amount || '');
    els.goalDateInput.value = goal.target_date || '';
    els.goalNoteInput.value = goal.note || '';
    els.deleteGoalBtn.classList.remove('hidden');
  } else {
    els.goalDialogTitle.textContent = 'Tạo hũ tiết kiệm mới';
    els.goalForm.reset();
    els.goalIdInput.value = '';
    els.deleteGoalBtn.classList.add('hidden');
  }
  els.goalDialog.showModal();
  els.goalNameInput.focus();
}

function setAllocType(type) {
  els.allocTypeInput.value = type;
  for (const btn of els.allocTypeBtns) {
    btn.classList.toggle('active', btn.dataset.allocType === type);
  }
}

function renderAllocHistory(goal) {
  els.allocDialogSubtitle.textContent = `${goal.name} · Đang giữ ${formatVnd(goal.current_amount)} / ${formatVnd(goal.target_amount)}`;
  const list = goal.allocations || [];
  els.allocHistoryCount.textContent = `${list.length} lượt`;
  els.allocHistoryList.replaceChildren();
  if (!list.length) {
    els.allocHistoryList.appendChild(createEl('p', 'section-subtitle', 'Chưa có lượt nạp/rút nào.'));
    return;
  }

  for (const a of list) {
    const isDep = a.entry_type === 'deposit';
    const row = createEl('div', 'debt-history-item');
    const info = createEl('div', 'debt-history-info');
    info.appendChild(createEl('strong', `font-metric ${isDep ? 'text-in' : 'text-out'}`, `${isDep ? '+' : '-'}${formatVnd(a.amount)}`));
    const meta = [String(a.entry_date || '').slice(0, 16)];
    if (a.transaction_id) meta.push(`GD #${a.transaction_id}`);
    if (a.note) meta.push(a.note);
    info.appendChild(createEl('span', 'debt-history-meta', meta.join(' · ')));

    const delBtn = createEl('button', 'btn-danger-ghost btn-sm', 'Xóa');
    delBtn.type = 'button';
    delBtn.addEventListener('click', async () => {
      if (!window.confirm('Xóa lượt nạp/rút này?')) return;
      try {
        await apiRequest(`/savings/allocations/${a.id}`, { method: 'DELETE' });
        showToast('Đã xóa lượt nạp/rút.');
        await loadOverview();
      } catch (err) {
        showToast(err.message, 'error');
      }
    });
    row.append(info, delBtn);
    els.allocHistoryList.appendChild(row);
  }
}

function openAllocModal(goal, preset = null) {
  state.activeGoalId = goal.id;
  els.allocFormError.classList.add('hidden');
  els.allocGoalIdInput.value = String(goal.id);
  els.allocTxIdInput.value = preset?.txId ? String(preset.txId) : '';
  setAllocType(preset?.type || 'deposit');
  els.allocAmountInput.value = preset?.amount ? String(preset.amount) : '';
  els.allocNoteInput.value = preset?.note || '';
  renderAllocHistory(goal);
  els.allocDialog.showModal();
  els.allocAmountInput.focus();
}

async function loadOverview() {
  els.globalErrorBanner.classList.add('hidden');
  try {
    state.overview = await apiRequest('/savings/overview');
    renderOverview();
  } catch (err) {
    els.globalErrorText.textContent = err.message;
    els.globalErrorBanner.classList.remove('hidden');
  }
}

function bindEvents() {
  els.retryLoadBtn.addEventListener('click', () => loadOverview());
  els.openGoalDialogBtn.addEventListener('click', () => openGoalModal(null));
  els.closeGoalDialogBtn.addEventListener('click', () => els.goalDialog.close());
  els.cancelGoalBtn.addEventListener('click', () => els.goalDialog.close());

  els.syncTpbankBtn.addEventListener('click', async () => {
    els.syncTpbankBtn.disabled = true;
    els.syncTpbankBtn.textContent = 'Đang đồng bộ TPBank...';
    try {
      const res = await apiRequest('/savings/sync', { method: 'POST', body: { days: 90 } });
      state.overview = res.overview;
      renderOverview();
      showToast(`Đã đồng bộ TPBank: +${res.inserted} GD mới.`);
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      els.syncTpbankBtn.disabled = !state.overview?.savings_bank_configured;
      els.syncTpbankBtn.textContent = 'Đồng bộ TPBank';
    }
  });

  els.goalForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    els.goalFormError.classList.add('hidden');
    const id = els.goalIdInput.value.trim();
    const name = els.goalNameInput.value.trim();
    const target = Number.parseInt(els.goalTargetInput.value.replace(/[^\d]/g, ''), 10);
    if (!name || !Number.isSafeInteger(target) || target <= 0) {
      els.goalFormError.textContent = 'Vui lòng nhập tên hũ và số tiền mục tiêu hợp lệ.';
      els.goalFormError.classList.remove('hidden');
      return;
    }
    els.saveGoalBtn.disabled = true;
    try {
      const body = {
        name,
        target_amount: target,
        target_date: els.goalDateInput.value || null,
        note: els.goalNoteInput.value.trim(),
      };
      if (id) {
        await apiRequest(`/savings/goals/${id}`, { method: 'PATCH', body });
        showToast('Đã cập nhật hũ tiết kiệm.');
      } else {
        await apiRequest('/savings/goals', { method: 'POST', body });
        showToast('Đã tạo hũ tiết kiệm mới.');
      }
      els.goalDialog.close();
      await loadOverview();
    } catch (err) {
      els.goalFormError.textContent = err.message;
      els.goalFormError.classList.remove('hidden');
    } finally {
      els.saveGoalBtn.disabled = false;
    }
  });

  els.deleteGoalBtn.addEventListener('click', async () => {
    const id = els.goalIdInput.value.trim();
    if (!id || !window.confirm('Xóa hũ tiết kiệm này cùng lịch sử phân bổ?')) return;
    try {
      await apiRequest(`/savings/goals/${id}`, { method: 'DELETE' });
      els.goalDialog.close();
      showToast('Đã xóa hũ tiết kiệm.');
      await loadOverview();
    } catch (err) {
      els.goalFormError.textContent = err.message;
      els.goalFormError.classList.remove('hidden');
    }
  });

  for (const btn of els.allocTypeBtns) {
    btn.addEventListener('click', () => setAllocType(btn.dataset.allocType));
  }
  els.closeAllocDialogBtn.addEventListener('click', () => els.allocDialog.close());
  els.closeAllocFooterBtn.addEventListener('click', () => els.allocDialog.close());

  els.allocForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    els.allocFormError.classList.add('hidden');
    const goalId = Number(els.allocGoalIdInput.value);
    const amount = Number.parseInt(els.allocAmountInput.value.replace(/[^\d]/g, ''), 10);
    if (!goalId || !Number.isSafeInteger(amount) || amount <= 0) {
      els.allocFormError.textContent = 'Nhập số tiền nguyên dương (VNĐ).';
      els.allocFormError.classList.remove('hidden');
      return;
    }
    els.saveAllocBtn.disabled = true;
    try {
      await apiRequest(`/savings/goals/${goalId}/allocations`, {
        method: 'POST',
        body: {
          entry_type: els.allocTypeInput.value,
          amount,
          note: els.allocNoteInput.value.trim(),
          transaction_id: els.allocTxIdInput.value ? Number(els.allocTxIdInput.value) : null,
        },
      });
      els.allocAmountInput.value = '';
      els.allocNoteInput.value = '';
      els.allocTxIdInput.value = '';
      showToast('Đã cập nhật số dư hũ tiết kiệm.');
      await loadOverview();
    } catch (err) {
      els.allocFormError.textContent = err.message;
      els.allocFormError.classList.remove('hidden');
    } finally {
      els.saveAllocBtn.disabled = false;
    }
  });
}

bindEvents();
loadOverview();
