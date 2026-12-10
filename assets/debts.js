const state = {
  direction: '', // '' | 'receivable' | 'payable'
  status: 'open', // 'open' | 'settled' | ''
  searchQuery: '',
  items: [],
  summary: {
    receivable_remaining: 0,
    payable_remaining: 0,
    net_balance: 0,
    open_count: 0,
    settled_count: 0,
    receivable_open_count: 0,
    payable_open_count: 0,
    total_count: 0,
  },
  activePaymentDebtId: null,
  isLoading: false,
};

const els = {
  openAddDebtBtn: document.getElementById('openAddDebtBtn'),
  globalErrorBanner: document.getElementById('globalErrorBanner'),
  globalErrorTitle: document.getElementById('globalErrorTitle'),
  globalErrorText: document.getElementById('globalErrorText'),
  retryLoadBtn: document.getElementById('retryLoadBtn'),

  kpiReceivableCard: document.getElementById('kpiReceivableCard'),
  kpiReceivableValue: document.getElementById('kpiReceivableValue'),
  kpiReceivableMeta: document.getElementById('kpiReceivableMeta'),
  kpiPayableCard: document.getElementById('kpiPayableCard'),
  kpiPayableValue: document.getElementById('kpiPayableValue'),
  kpiPayableMeta: document.getElementById('kpiPayableMeta'),
  kpiNetValue: document.getElementById('kpiNetValue'),
  kpiNetMeta: document.getElementById('kpiNetMeta'),
  kpiOpenCountValue: document.getElementById('kpiOpenCountValue'),
  kpiSettledMeta: document.getElementById('kpiSettledMeta'),

  debtSearchInput: document.getElementById('debtSearchInput'),
  directionChips: Array.from(document.querySelectorAll('[data-direction]')),
  statusChips: Array.from(document.querySelectorAll('[data-status]')),

  debtListSubtitle: document.getElementById('debtListSubtitle'),
  debtCountBadge: document.getElementById('debtCountBadge'),
  debtList: document.getElementById('debtList'),

  debtDialog: document.getElementById('debtDialog'),
  debtForm: document.getElementById('debtForm'),
  debtDialogTitle: document.getElementById('debtDialogTitle'),
  debtDialogSubtitle: document.getElementById('debtDialogSubtitle'),
  closeDebtDialogBtn: document.getElementById('closeDebtDialogBtn'),
  cancelDebtBtn: document.getElementById('cancelDebtBtn'),
  deleteDebtBtn: document.getElementById('deleteDebtBtn'),
  saveDebtBtn: document.getElementById('saveDebtBtn'),
  debtIdInput: document.getElementById('debtIdInput'),
  debtDirectionInput: document.getElementById('debtDirectionInput'),
  debtDirButtons: Array.from(document.querySelectorAll('[data-debt-dir]')),
  debtPersonInput: document.getElementById('debtPersonInput'),
  debtDateInput: document.getElementById('debtDateInput'),
  debtAmountInput: document.getElementById('debtAmountInput'),
  debtQuickAmountBtns: Array.from(document.querySelectorAll('[data-debt-amount]')),
  debtReasonInput: document.getElementById('debtReasonInput'),
  debtDueDateInput: document.getElementById('debtDueDateInput'),
  debtNoteInput: document.getElementById('debtNoteInput'),
  debtFormError: document.getElementById('debtFormError'),

  paymentDialog: document.getElementById('paymentDialog'),
  closePaymentDialogBtn: document.getElementById('closePaymentDialogBtn'),
  closePaymentFooterBtn: document.getElementById('closePaymentFooterBtn'),
  paySummaryPerson: document.getElementById('paySummaryPerson'),
  paySummaryBadge: document.getElementById('paySummaryBadge'),
  paySummaryTotal: document.getElementById('paySummaryTotal'),
  paySummaryPaid: document.getElementById('paySummaryPaid'),
  paySummaryRemaining: document.getElementById('paySummaryRemaining'),
  paymentForm: document.getElementById('paymentForm'),
  payDebtIdInput: document.getElementById('payDebtIdInput'),
  payAmountInput: document.getElementById('payAmountInput'),
  payRatioBtns: Array.from(document.querySelectorAll('[data-pay-ratio]')),
  payDateInput: document.getElementById('payDateInput'),
  payNoteInput: document.getElementById('payNoteInput'),
  paymentFormError: document.getElementById('paymentFormError'),
  savePaymentBtn: document.getElementById('savePaymentBtn'),
  paymentSettledNotice: document.getElementById('paymentSettledNotice'),
  paymentHistoryCount: document.getElementById('paymentHistoryCount'),
  paymentHistoryList: document.getElementById('paymentHistoryList'),

  toastRegion: document.getElementById('toastRegion'),
};

const vndFormatter = new Intl.NumberFormat('vi-VN');

function formatVnd(amount) {
  return `${vndFormatter.format(Math.round(Number(amount) || 0))} ₫`;
}

function formatSignedVnd(amount) {
  const num = Math.round(Number(amount) || 0);
  if (num > 0) return `+${formatVnd(num)}`;
  if (num < 0) return `-${formatVnd(Math.abs(num))}`;
  return formatVnd(0);
}

function parseVndInput(raw) {
  const digits = String(raw || '').replace(/[^\d]/g, '');
  if (!digits) return null;
  const val = Number.parseInt(digits, 10);
  return Number.isFinite(val) && val > 0 ? val : null;
}

function pad2(n) {
  return String(n).padStart(2, '0');
}

function nowDatetimeLocal() {
  const d = new Date();
  return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}T${pad2(d.getHours())}:${pad2(d.getMinutes())}`;
}

function toDatetimeLocal(dbDateTime) {
  const raw = String(dbDateTime || '').trim();
  if (!raw) return nowDatetimeLocal();
  const normalized = raw.replace(' ', 'T');
  return normalized.length >= 16 ? normalized.slice(0, 16) : `${normalized}T12:00`;
}

function formatDisplayDate(dbDateTime) {
  const raw = String(dbDateTime || '').trim();
  const m = raw.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
  if (!m) return raw || '--';
  const datePart = `${m[3]}/${m[2]}/${m[1]}`;
  return m[4] && m[5] ? `${datePart} · ${m[4]}:${m[5]}` : datePart;
}

function createEl(tag, className = '', text = '') {
  const el = document.createElement(tag);
  if (className) el.className = className;
  if (text !== '') el.textContent = text;
  return el;
}

function showToast(message, variant = 'success') {
  const toast = createEl('div', `toast ${variant}`, message);
  els.toastRegion.appendChild(toast);
  setTimeout(() => toast.remove(), 4200);
}

function showGlobalError(title, text) {
  els.globalErrorTitle.textContent = title;
  els.globalErrorText.textContent = text;
  els.globalErrorBanner.classList.remove('hidden');
}

function hideGlobalError() {
  els.globalErrorBanner.classList.add('hidden');
}

function apiUrl(route, params = {}) {
  const sp = new URLSearchParams();
  sp.set('route', route);
  for (const [k, v] of Object.entries(params)) {
    if (v !== '' && v !== null && v !== undefined) {
      sp.set(k, String(v));
    }
  }
  return `api.php?${sp.toString()}`;
}

async function apiRequest(route, { method = 'GET', params = {}, body = null } = {}) {
  const upperMethod = method.toUpperCase();
  const headers = { Accept: 'application/json' };

  let fetchMethod = upperMethod;
  if (upperMethod === 'PATCH' || upperMethod === 'DELETE') {
    fetchMethod = 'POST';
    headers['X-HTTP-Method-Override'] = upperMethod;
  }

  let fetchBody;
  if (body !== null) {
    headers['Content-Type'] = 'application/json';
    fetchBody = JSON.stringify(body);
  }

  const res = await fetch(apiUrl(route, params), {
    method: fetchMethod,
    headers,
    body: fetchBody,
    cache: 'no-store',
  });

  let data = null;
  try {
    data = await res.json();
  } catch {
    data = null;
  }

  if (!res.ok) {
    throw new Error(data?.error || `Yêu cầu thất bại (HTTP ${res.status})`);
  }
  return data;
}

function renderLoadingSkeletons() {
  els.debtList.replaceChildren();
  for (let i = 0; i < 3; i += 1) {
    const sk = createEl('div', 'debt-card skeleton');
    sk.style.minHeight = '8.5rem';
    els.debtList.appendChild(sk);
  }
}

function renderSummary() {
  const s = state.summary || {};
  const rec = Number(s.receivable_remaining) || 0;
  const pay = Number(s.payable_remaining) || 0;
  const net = Number(s.net_balance) || 0;
  const openCount = Number(s.open_count) || 0;
  const settledCount = Number(s.settled_count) || 0;
  const recCount = Number(s.receivable_open_count) || 0;
  const payCount = Number(s.payable_open_count) || 0;

  els.kpiReceivableValue.textContent = formatVnd(rec);
  els.kpiReceivableMeta.textContent = `${recCount} khoản đang mở`;

  els.kpiPayableValue.textContent = formatVnd(pay);
  els.kpiPayableMeta.textContent = `${payCount} khoản đang mở`;

  els.kpiNetValue.textContent = formatSignedVnd(net);
  els.kpiNetValue.classList.remove('text-in', 'text-out');
  if (net > 0) els.kpiNetValue.classList.add('text-in');
  else if (net < 0) els.kpiNetValue.classList.add('text-out');

  els.kpiOpenCountValue.textContent = String(openCount);
  els.kpiSettledMeta.textContent = `${settledCount} khoản đã tất toán`;
}

function syncFilterChipsUi() {
  for (const chip of els.directionChips) {
    chip.classList.toggle('active', (chip.dataset.direction || '') === state.direction);
  }
  for (const chip of els.statusChips) {
    chip.classList.toggle('active', (chip.dataset.status ?? '') === state.status);
  }
}

function buildScopeSubtitle() {
  const dirMap = {
    '': 'Cả phải thu & phải trả',
    receivable: 'Chỉ người khác nợ tôi',
    payable: 'Chỉ tôi nợ người khác',
  };
  const statusMap = {
    open: 'Đang nợ',
    settled: 'Đã tất toán',
    '': 'Tất cả trạng thái',
  };
  const parts = [dirMap[state.direction] || dirMap[''], statusMap[state.status] || statusMap['']];
  if (state.searchQuery.trim()) {
    parts.push(`Tìm: "${state.searchQuery.trim()}"`);
  }
  return parts.join(' · ');
}

function renderDebtList() {
  els.debtListSubtitle.textContent = buildScopeSubtitle();
  els.debtCountBadge.textContent = `${state.items.length} khoản`;
  els.debtList.replaceChildren();

  if (!state.items.length) {
    const empty = createEl('div', 'empty-state');
    const hasFilter = Boolean(state.direction || state.searchQuery.trim() || state.status === 'settled');
    empty.appendChild(
      createEl('h3', '', hasFilter ? 'Không có khoản nợ nào khớp bộ lọc' : 'Sổ ghi nợ đang trống')
    );
    empty.appendChild(
      createEl(
        'p',
        '',
        hasFilter
          ? 'Thử đổi bộ lọc chiều nợ, trạng thái hoặc từ khóa tìm kiếm.'
          : 'Bắt đầu ghi lại khoản cho vay hoặc đi vay để theo dõi trả từng phần rõ ràng.'
      )
    );
    if (!hasFilter) {
      const cta = createEl('button', 'btn-candy btn-sm', '+ Ghi khoản nợ đầu tiên');
      cta.type = 'button';
      cta.addEventListener('click', () => openDebtModal(null));
      empty.appendChild(cta);
    }
    els.debtList.appendChild(empty);
    return;
  }

  for (const debt of state.items) {
    const isReceivable = debt.direction === 'receivable';
    const isSettled = debt.status === 'settled' || debt.remaining_amount <= 0;
    const pct = debt.amount > 0 ? Math.min(100, Math.round((debt.paid_amount / debt.amount) * 100)) : 0;

    const card = createEl('article', `debt-card${isSettled ? ' is-settled' : ''}`);

    // Top row
    const top = createEl('div', 'debt-card-top');
    const identity = createEl('div', 'debt-identity');
    identity.appendChild(
      createEl('span', `badge-status ${isReceivable ? 'badge-in' : 'badge-out'}`, isReceivable ? 'PHẢI THU' : 'PHẢI TRẢ')
    );
    identity.appendChild(
      createEl('span', `badge-status ${isSettled ? 'badge-in' : 'badge-warn'}`, isSettled ? 'ĐÃ TẤT TOÁN' : 'ĐANG NỢ')
    );
    if (!isSettled && debt.due_date) {
      if (debt.due_status === 'overdue') {
        const overdueDays = Math.abs(Number(debt.days_until_due) || 0);
        identity.appendChild(
          createEl('span', 'badge-status badge-out', `QUÁ HẠN ${overdueDays} NGÀY`)
        );
      } else if (debt.due_status === 'due_soon') {
        const leftDays = Number(debt.days_until_due) || 0;
        identity.appendChild(
          createEl('span', 'badge-status badge-warn', leftDays === 0 ? 'HẠN HÔM NAY' : `CÒN ${leftDays} NGÀY`)
        );
      } else {
        identity.appendChild(
          createEl('span', 'badge-status badge-neutral font-metric', `Hẹn ${formatDisplayDate(debt.due_date)}`)
        );
      }
    }
    identity.appendChild(createEl('strong', 'debt-person', debt.person_name));

    const dateEl = createEl('span', 'debt-date font-metric', formatDisplayDate(debt.debt_date));
    top.append(identity, dateEl);

    // Body: reason & note + remaining amount
    const mid = createEl('div', 'debt-card-mid');
    const desc = createEl('div', 'debt-desc');
    desc.appendChild(
      createEl('p', 'debt-reason', debt.reason || (isReceivable ? 'Khoản cho vay' : 'Khoản đi vay'))
    );
    if (debt.note) {
      desc.appendChild(createEl('p', 'debt-note', debt.note));
    }

    const amounts = createEl('div', 'debt-amounts');
    const remLabel = createEl('span', 'debt-amount-label', isSettled ? 'Đã tất toán' : 'Còn lại');
    const remVal = createEl(
      'strong',
      `debt-amount-remaining font-metric ${isSettled ? 'text-in' : isReceivable ? 'text-in' : 'text-out'}`,
      isSettled ? formatVnd(debt.amount) : formatVnd(debt.remaining_amount)
    );
    amounts.append(remLabel, remVal);
    mid.append(desc, amounts);

    // Progress bar
    const progWrap = createEl('div', 'debt-progress-wrap');
    const progMeta = createEl('div', 'debt-progress-meta font-metric');
    progMeta.appendChild(
      createEl('span', '', `Đã trả ${formatVnd(debt.paid_amount)} / ${formatVnd(debt.amount)}`)
    );
    progMeta.appendChild(createEl('span', '', `${pct}% · ${debt.payments_count} đợt`));

    const track = createEl('div', 'debt-progress-track');
    const fill = createEl('div', `debt-progress-fill ${isReceivable ? 'is-in' : 'is-out'}`);
    fill.style.width = `${pct}%`;
    track.appendChild(fill);
    progWrap.append(progMeta, track);

    // Actions row
    const actions = createEl('div', 'debt-card-actions');
    const leftActions = createEl('div', 'debt-actions-group');
    const rightActions = createEl('div', 'debt-actions-group');

    if (!isSettled) {
      const payBtn = createEl('button', 'btn-candy btn-sm', 'Ghi đợt trả');
      payBtn.type = 'button';
      payBtn.addEventListener('click', () => openPaymentModal(debt.id));

      const settleBtn = createEl('button', 'btn-glass btn-sm', 'Tất toán nhanh');
      settleBtn.type = 'button';
      settleBtn.addEventListener('click', () => handleQuickSettle(debt, settleBtn));

      leftActions.append(payBtn, settleBtn);
    }

    const historyBtn = createEl(
      'button',
      'btn-ghost btn-sm',
      `Lịch sử trả (${debt.payments_count})`
    );
    historyBtn.type = 'button';
    historyBtn.addEventListener('click', () => openPaymentModal(debt.id));

    const editBtn = createEl('button', 'btn-ghost btn-sm', 'Sửa');
    editBtn.type = 'button';
    editBtn.addEventListener('click', () => openDebtModal(debt));

    rightActions.append(historyBtn, editBtn);
    actions.append(leftActions, rightActions);

    card.append(top, mid, progWrap, actions);
    els.debtList.appendChild(card);
  }
}

async function loadDebts({ showSkeleton = false } = {}) {
  state.isLoading = true;
  hideGlobalError();
  if (showSkeleton) {
    renderLoadingSkeletons();
  }

  try {
    const data = await apiRequest('/debts', {
      params: {
        direction: state.direction,
        status: state.status,
        q: state.searchQuery.trim(),
      },
    });
    state.items = data.items || [];
    state.summary = data.summary || state.summary;
    renderSummary();
    renderDebtList();

    if (els.paymentDialog.open && state.activePaymentDebtId !== null) {
      const current = state.items.find((d) => d.id === state.activePaymentDebtId);
      if (current) {
        renderPaymentModalContent(current);
      }
    }
  } catch (err) {
    showGlobalError('Không thể tải danh sách công nợ', err.message);
    if (!state.items.length) {
      els.debtList.replaceChildren();
    }
  } finally {
    state.isLoading = false;
  }
}

function setDebtDirectionUi(dir) {
  els.debtDirectionInput.value = dir;
  for (const btn of els.debtDirButtons) {
    const active = btn.dataset.debtDir === dir;
    btn.classList.toggle('active', active);
    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
  }
}

function openDebtModal(debt) {
  els.debtFormError.classList.add('hidden');
  els.debtFormError.textContent = '';

  if (debt) {
    els.debtDialogTitle.textContent = 'Chỉnh sửa khoản nợ';
    els.debtDialogSubtitle.textContent = 'Cập nhật thông tin gốc của khoản nợ';
    els.debtIdInput.value = String(debt.id);
    setDebtDirectionUi(debt.direction);
    els.debtPersonInput.value = debt.person_name || '';
    els.debtAmountInput.value = vndFormatter.format(debt.amount || 0);
    els.debtDateInput.value = toDatetimeLocal(debt.debt_date);
    els.debtReasonInput.value = debt.reason || '';
    if (els.debtDueDateInput) els.debtDueDateInput.value = debt.due_date || '';
    els.debtNoteInput.value = debt.note || '';
    els.deleteDebtBtn.classList.remove('hidden');
    els.saveDebtBtn.textContent = 'Cập nhật';
  } else {
    els.debtDialogTitle.textContent = 'Ghi khoản nợ mới';
    els.debtDialogSubtitle.textContent = 'Lưu thông tin cho vay hoặc đi vay độc lập với nhật ký ngân hàng';
    els.debtIdInput.value = '';
    setDebtDirectionUi(state.direction === 'payable' ? 'payable' : 'receivable');
    els.debtPersonInput.value = '';
    els.debtAmountInput.value = '';
    els.debtDateInput.value = nowDatetimeLocal();
    els.debtReasonInput.value = '';
    if (els.debtDueDateInput) els.debtDueDateInput.value = '';
    els.debtNoteInput.value = '';
    els.deleteDebtBtn.classList.add('hidden');
    els.saveDebtBtn.textContent = 'Lưu khoản nợ';
  }

  els.debtDialog.showModal();
  els.debtPersonInput.focus();
}

async function handleSaveDebt(e) {
  e.preventDefault();
  els.debtFormError.classList.add('hidden');

  const id = els.debtIdInput.value.trim();
  const direction = els.debtDirectionInput.value;
  const personName = els.debtPersonInput.value.trim();
  const amount = parseVndInput(els.debtAmountInput.value);
  const debtDate = els.debtDateInput.value.trim();
  const dueDate = els.debtDueDateInput ? els.debtDueDateInput.value.trim() : '';
  const reason = els.debtReasonInput.value.trim();
  const note = els.debtNoteInput.value.trim();

  if (!personName) {
    els.debtFormError.textContent = 'Vui lòng nhập tên người liên quan.';
    els.debtFormError.classList.remove('hidden');
    els.debtPersonInput.focus();
    return;
  }

  if (amount === null) {
    els.debtFormError.textContent = 'Số tiền gốc phải là số nguyên dương (VNĐ).';
    els.debtFormError.classList.remove('hidden');
    els.debtAmountInput.focus();
    return;
  }

  els.saveDebtBtn.disabled = true;
  els.saveDebtBtn.setAttribute('aria-busy', 'true');

  try {
    const payload = {
      direction,
      person_name: personName,
      amount,
      debt_date: debtDate,
      due_date: dueDate || null,
      reason,
      note,
    };

    if (id) {
      await apiRequest(`/debts/${id}`, { method: 'PATCH', body: payload });
      showToast('Đã cập nhật khoản nợ.');
    } else {
      await apiRequest('/debts', { method: 'POST', body: payload });
      showToast('Đã ghi nhận khoản nợ mới.');
    }

    els.debtDialog.close();
    await loadDebts();
  } catch (err) {
    els.debtFormError.textContent = err.message;
    els.debtFormError.classList.remove('hidden');
  } finally {
    els.saveDebtBtn.disabled = false;
    els.saveDebtBtn.removeAttribute('aria-busy');
  }
}

async function handleDeleteDebt() {
  const id = els.debtIdInput.value.trim();
  if (!id) return;
  if (!window.confirm('Bạn có chắc muốn xóa vĩnh viễn khoản nợ này cùng toàn bộ lịch sử trả?')) {
    return;
  }

  els.deleteDebtBtn.disabled = true;
  try {
    await apiRequest(`/debts/${id}`, { method: 'DELETE' });
    els.debtDialog.close();
    showToast('Đã xóa khoản nợ.');
    await loadDebts();
  } catch (err) {
    els.debtFormError.textContent = err.message;
    els.debtFormError.classList.remove('hidden');
  } finally {
    els.deleteDebtBtn.disabled = false;
  }
}

async function handleQuickSettle(debt, btn) {
  const msg = `Xác nhận tất toán toàn bộ phần còn lại ${formatVnd(debt.remaining_amount)} cho "${debt.person_name}"?`;
  if (!window.confirm(msg)) return;

  btn.disabled = true;
  btn.setAttribute('aria-busy', 'true');
  try {
    await apiRequest(`/debts/${debt.id}/payments`, {
      method: 'POST',
      body: {
        settle_all: true,
        paid_at: nowDatetimeLocal(),
        note: 'Tất toán nhanh',
      },
    });
    showToast(`Đã tất toán xong khoản nợ của ${debt.person_name}.`);
    await loadDebts();
  } catch (err) {
    showToast(err.message, 'error');
  } finally {
    btn.disabled = false;
    btn.removeAttribute('aria-busy');
  }
}

function renderPaymentModalContent(debt) {
  const isReceivable = debt.direction === 'receivable';
  const isSettled = debt.status === 'settled' || debt.remaining_amount <= 0;

  els.payDebtIdInput.value = String(debt.id);
  els.paySummaryPerson.textContent = debt.person_name;
  els.paySummaryBadge.textContent = isReceivable ? 'PHẢI THU' : 'PHẢI TRẢ';
  els.paySummaryBadge.className = `badge-status ${isReceivable ? 'badge-in' : 'badge-out'}`;
  els.paySummaryTotal.textContent = formatVnd(debt.amount);
  els.paySummaryPaid.textContent = formatVnd(debt.paid_amount);
  els.paySummaryRemaining.textContent = formatVnd(debt.remaining_amount);

  els.paymentFormError.classList.add('hidden');
  els.paymentFormError.textContent = '';

  if (isSettled) {
    els.paymentForm.classList.add('hidden');
    els.paymentSettledNotice.classList.remove('hidden');
  } else {
    els.paymentForm.classList.remove('hidden');
    els.paymentSettledNotice.classList.add('hidden');
    els.payDateInput.value = nowDatetimeLocal();
    els.payAmountInput.value = '';
    els.payNoteInput.value = '';
  }

  const payments = Array.isArray(debt.payments) ? debt.payments : [];
  els.paymentHistoryCount.textContent = `${payments.length} đợt`;
  els.paymentHistoryList.replaceChildren();

  if (!payments.length) {
    const empty = createEl('div', 'empty-state debt-history-empty');
    empty.appendChild(createEl('p', '', 'Chưa có đợt trả nợ nào được ghi nhận.'));
    els.paymentHistoryList.appendChild(empty);
    return;
  }

  for (const p of payments) {
    const row = createEl('div', 'debt-history-item');
    const info = createEl('div', 'debt-history-info');
    info.appendChild(createEl('strong', 'font-metric text-in', `+${formatVnd(p.amount)}`));
    const metaParts = [formatDisplayDate(p.paid_at)];
    if (p.transaction_id) metaParts.push(`GD #${p.transaction_id}`);
    if (p.note) metaParts.push(p.note);
    info.appendChild(createEl('span', 'debt-history-meta', metaParts.join(' · ')));

    const delBtn = createEl('button', 'btn-danger-ghost btn-sm', 'Xóa');
    delBtn.type = 'button';
    delBtn.addEventListener('click', () => handleDeletePayment(debt.id, p.id, delBtn));

    row.append(info, delBtn);
    els.paymentHistoryList.appendChild(row);
  }
}

async function openPaymentModal(debtId) {
  state.activePaymentDebtId = debtId;
  let debt = state.items.find((d) => d.id === debtId) || null;
  if (!debt) {
    try {
      const res = await apiRequest(`/debts/${debtId}`);
      debt = res.item;
    } catch (err) {
      showToast(err.message, 'error');
      return;
    }
  }

  renderPaymentModalContent(debt);
  els.paymentDialog.showModal();
  if (debt.remaining_amount > 0) {
    els.payAmountInput.focus();
  }
}

async function handleSavePayment(e) {
  e.preventDefault();
  els.paymentFormError.classList.add('hidden');

  const debtId = Number(els.payDebtIdInput.value);
  const amount = parseVndInput(els.payAmountInput.value);
  const paidAt = els.payDateInput.value.trim();
  const note = els.payNoteInput.value.trim();

  if (!debtId || amount === null) {
    els.paymentFormError.textContent = 'Vui lòng nhập số tiền trả hợp lệ (số nguyên dương VNĐ).';
    els.paymentFormError.classList.remove('hidden');
    els.payAmountInput.focus();
    return;
  }

  els.savePaymentBtn.disabled = true;
  els.savePaymentBtn.setAttribute('aria-busy', 'true');
  try {
    const res = await apiRequest(`/debts/${debtId}/payments`, {
      method: 'POST',
      body: { amount, paid_at: paidAt, note },
    });

    const updatedDebt = res.item;
    if (updatedDebt) {
      renderPaymentModalContent(updatedDebt);
    }
    showToast(
      updatedDebt?.status === 'settled'
        ? 'Đã ghi nhận đợt trả cuối và tất toán khoản nợ!'
        : `Đã ghi nhận đợt trả ${formatVnd(amount)}.`
    );
    await loadDebts();
  } catch (err) {
    els.paymentFormError.textContent = err.message;
    els.paymentFormError.classList.remove('hidden');
  } finally {
    els.savePaymentBtn.disabled = false;
    els.savePaymentBtn.removeAttribute('aria-busy');
  }
}

async function handleDeletePayment(debtId, paymentId, btn) {
  if (!window.confirm('Xóa đợt trả nợ này? Nếu khoản nợ đã tất toán, trạng thái sẽ tự mở lại.')) {
    return;
  }

  btn.disabled = true;
  try {
    const res = await apiRequest(`/debts/${debtId}/payments/${paymentId}`, { method: 'DELETE' });
    if (res.item) {
      renderPaymentModalContent(res.item);
    }
    showToast('Đã xóa đợt trả nợ.');
    await loadDebts();
  } catch (err) {
    showToast(err.message, 'error');
    btn.disabled = false;
  }
}

function attachAmountAutoFormat(inputEl) {
  inputEl.addEventListener('input', () => {
    const digits = inputEl.value.replace(/[^\d]/g, '');
    if (!digits) {
      inputEl.value = '';
      return;
    }
    const parsed = Number.parseInt(digits, 10);
    if (Number.isFinite(parsed)) {
      inputEl.value = vndFormatter.format(parsed);
    }
  });
}

function bindEvents() {
  els.openAddDebtBtn.addEventListener('click', () => openDebtModal(null));
  els.retryLoadBtn.addEventListener('click', () => loadDebts({ showSkeleton: true }));

  els.kpiReceivableCard.addEventListener('click', () => {
    state.direction = state.direction === 'receivable' ? '' : 'receivable';
    state.status = 'open';
    syncFilterChipsUi();
    loadDebts();
  });
  els.kpiReceivableCard.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      els.kpiReceivableCard.click();
    }
  });

  els.kpiPayableCard.addEventListener('click', () => {
    state.direction = state.direction === 'payable' ? '' : 'payable';
    state.status = 'open';
    syncFilterChipsUi();
    loadDebts();
  });
  els.kpiPayableCard.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      els.kpiPayableCard.click();
    }
  });

  for (const chip of els.directionChips) {
    chip.addEventListener('click', () => {
      state.direction = chip.dataset.direction || '';
      syncFilterChipsUi();
      loadDebts();
    });
  }

  for (const chip of els.statusChips) {
    chip.addEventListener('click', () => {
      state.status = chip.dataset.status ?? '';
      syncFilterChipsUi();
      loadDebts();
    });
  }

  let searchTimer = null;
  els.debtSearchInput.addEventListener('input', () => {
    state.searchQuery = els.debtSearchInput.value;
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => loadDebts(), 220);
  });

  // Debt dialog events
  for (const btn of els.debtDirButtons) {
    btn.addEventListener('click', () => setDebtDirectionUi(btn.dataset.debtDir));
  }
  for (const chip of els.debtQuickAmountBtns) {
    chip.addEventListener('click', () => {
      const val = Number(chip.dataset.debtAmount || 0);
      if (val > 0) els.debtAmountInput.value = vndFormatter.format(val);
    });
  }
  attachAmountAutoFormat(els.debtAmountInput);
  attachAmountAutoFormat(els.payAmountInput);

  els.debtForm.addEventListener('submit', handleSaveDebt);
  els.deleteDebtBtn.addEventListener('click', handleDeleteDebt);
  els.closeDebtDialogBtn.addEventListener('click', () => els.debtDialog.close());
  els.cancelDebtBtn.addEventListener('click', () => els.debtDialog.close());

  // Payment dialog events
  for (const chip of els.payRatioBtns) {
    chip.addEventListener('click', () => {
      const debt = state.items.find((d) => d.id === state.activePaymentDebtId);
      if (!debt || debt.remaining_amount <= 0) return;
      const ratio = Number(chip.dataset.payRatio || 0);
      const computed = ratio >= 1 ? debt.remaining_amount : Math.max(1, Math.round(debt.remaining_amount * ratio));
      els.payAmountInput.value = vndFormatter.format(computed);
    });
  }

  els.paymentForm.addEventListener('submit', handleSavePayment);
  els.closePaymentDialogBtn.addEventListener('click', () => {
    state.activePaymentDebtId = null;
    els.paymentDialog.close();
  });
  els.closePaymentFooterBtn.addEventListener('click', () => {
    state.activePaymentDebtId = null;
    els.paymentDialog.close();
  });
  els.paymentDialog.addEventListener('close', () => {
    state.activePaymentDebtId = null;
  });
}

bindEvents();
syncFilterChipsUi();
loadDebts({ showSkeleton: true });
