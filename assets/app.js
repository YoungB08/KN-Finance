const state = {
  year: 0,
  month: 0, // 1..12
  selectedDay: '', // YYYY-MM-DD
  scopeMode: 'day', // 'day' | 'month'
  bankAccountId: '',
  filter: 'all', // 'all' | 'out' | 'in' | 'unannotated'
  searchQuery: '',
  health: {
    sepay_env: 'production',
    sepay_configured: false,
    default_bank_account_id: '',
    single_account_mode: false,
    auto_sync_on_reload: true,
    auto_sync_cooldown_seconds: 15,
    auto_sync_days: 30,
    last_sync_at: null,
    categories: [],
  },
  accounts: [],
  calendarSummary: null,
  transactions: [],
  isLoading: false,
  isSyncing: false,
};

const els = {
  prevMonthBtn: document.getElementById('prevMonthBtn'),
  nextMonthBtn: document.getElementById('nextMonthBtn'),
  todayBtn: document.getElementById('todayBtn'),
  currentMonthLabel: document.getElementById('currentMonthLabel'),
  bankFilterSelect: document.getElementById('bankFilterSelect'),
  openSyncBtn: document.getElementById('openSyncBtn'),
  syncBtnIcon: document.getElementById('syncBtnIcon'),
  syncBtnLabel: document.getElementById('syncBtnLabel'),
  sepayStatusDot: document.getElementById('sepayStatusDot'),
  notifyToggleBtn: document.getElementById('notifyToggleBtn'),
  notifyBtnLabel: document.getElementById('notifyBtnLabel'),
  openRulesBtn: document.getElementById('openRulesBtn'),
  openAddBtn: document.getElementById('openAddBtn'),

  globalErrorBanner: document.getElementById('globalErrorBanner'),
  globalErrorTitle: document.getElementById('globalErrorTitle'),
  globalErrorText: document.getElementById('globalErrorText'),
  retryLoadBtn: document.getElementById('retryLoadBtn'),

  kpiInValue: document.getElementById('kpiInValue'),
  kpiInMeta: document.getElementById('kpiInMeta'),
  kpiOutValue: document.getElementById('kpiOutValue'),
  kpiOutMeta: document.getElementById('kpiOutMeta'),
  kpiNetValue: document.getElementById('kpiNetValue'),
  kpiNetMeta: document.getElementById('kpiNetMeta'),
  kpiUnannotatedCard: document.getElementById('kpiUnannotatedCard'),
  kpiUnannotatedValue: document.getElementById('kpiUnannotatedValue'),
  kpiUnannotatedMeta: document.getElementById('kpiUnannotatedMeta'),

  syncMetaSubtitle: document.getElementById('syncMetaSubtitle'),
  calendarGrid: document.getElementById('calendarGrid'),

  selectedScopeLabel: document.getElementById('selectedScopeLabel'),
  toggleScopeBtn: document.getElementById('toggleScopeBtn'),
  scopeIn: document.getElementById('scopeIn'),
  scopeOut: document.getElementById('scopeOut'),
  scopeNet: document.getElementById('scopeNet'),
  searchInput: document.getElementById('searchInput'),
  filterChips: Array.from(document.querySelectorAll('.filter-chips [data-filter]')),
  transactionList: document.getElementById('transactionList'),
  breakdownCount: document.getElementById('breakdownCount'),
  categoryBreakdown: document.getElementById('categoryBreakdown'),

  txDialog: document.getElementById('txDialog'),
  txForm: document.getElementById('txForm'),
  txDialogTitle: document.getElementById('txDialogTitle'),
  txDialogSubtitle: document.getElementById('txDialogSubtitle'),
  closeTxDialogBtn: document.getElementById('closeTxDialogBtn'),
  cancelTxBtn: document.getElementById('cancelTxBtn'),
  deleteTxBtn: document.getElementById('deleteTxBtn'),
  saveTxBtn: document.getElementById('saveTxBtn'),
  txIdInput: document.getElementById('txIdInput'),
  txSourceInput: document.getElementById('txSourceInput'),
  txTypeInput: document.getElementById('txTypeInput'),
  txAmountInput: document.getElementById('txAmountInput'),
  txDateInput: document.getElementById('txDateInput'),
  txBankInput: document.getElementById('txBankInput'),
  txContentInput: document.getElementById('txContentInput'),
  txReasonInput: document.getElementById('txReasonInput'),
  txCategorySelect: document.getElementById('txCategorySelect'),
  txTagsInput: document.getElementById('txTagsInput'),
  txNoteInput: document.getElementById('txNoteInput'),
  txExcludeStatsInput: document.getElementById('txExcludeStatsInput'),
  linkDebtBox: document.getElementById('linkDebtBox'),
  linkDebtSelect: document.getElementById('linkDebtSelect'),
  linkDebtBtn: document.getElementById('linkDebtBtn'),
  aiSuggestBtn: document.getElementById('aiSuggestBtn'),
  customCategoryInput: document.getElementById('customCategoryInput'),
  addCustomCategoryBtn: document.getElementById('addCustomCategoryBtn'),
  txFormError: document.getElementById('txFormError'),
  manualFieldsGroup: document.getElementById('manualFieldsGroup'),
  sepayReadonlyCard: document.getElementById('sepayReadonlyCard'),
  sepayReadonlyAmount: document.getElementById('sepayReadonlyAmount'),
  sepayReadonlyMeta: document.getElementById('sepayReadonlyMeta'),
  sepayReadonlyContent: document.getElementById('sepayReadonlyContent'),
  segBtns: Array.from(document.querySelectorAll('.seg-btn')),
  quickAmountBtns: Array.from(document.querySelectorAll('.quick-amounts .mini-chip')),

  syncDialog: document.getElementById('syncDialog'),
  syncForm: document.getElementById('syncForm'),
  closeSyncDialogBtn: document.getElementById('closeSyncDialogBtn'),
  cancelSyncBtn: document.getElementById('cancelSyncBtn'),
  runSyncBtn: document.getElementById('runSyncBtn'),
  refreshAccountsBtn: document.getElementById('refreshAccountsBtn'),
  dedupeSepayBtn: document.getElementById('dedupeSepayBtn'),
  sepayConfigNotice: document.getElementById('sepayConfigNotice'),
  syncEnvBadge: document.getElementById('syncEnvBadge'),
  syncLastAt: document.getElementById('syncLastAt'),
  syncFromInput: document.getElementById('syncFromInput'),
  syncToInput: document.getElementById('syncToInput'),
  syncBankSelect: document.getElementById('syncBankSelect'),
  syncTypeSelect: document.getElementById('syncTypeSelect'),
  syncResultBox: document.getElementById('syncResultBox'),
  syncFormError: document.getElementById('syncFormError'),
  syncPresetBtns: Array.from(document.querySelectorAll('[data-sync-preset]')),

  rulesDialog: document.getElementById('rulesDialog'),
  closeRulesDialogBtn: document.getElementById('closeRulesDialogBtn'),
  closeRulesFooterBtn: document.getElementById('closeRulesFooterBtn'),
  ruleForm: document.getElementById('ruleForm'),
  ruleKeywordInput: document.getElementById('ruleKeywordInput'),
  ruleTypeSelect: document.getElementById('ruleTypeSelect'),
  ruleCategorySelect: document.getElementById('ruleCategorySelect'),
  ruleReasonInput: document.getElementById('ruleReasonInput'),
  ruleExcludeInput: document.getElementById('ruleExcludeInput'),
  ruleFormError: document.getElementById('ruleFormError'),
  saveRuleBtn: document.getElementById('saveRuleBtn'),
  applyRulesBtn: document.getElementById('applyRulesBtn'),
  rulesCountBadge: document.getElementById('rulesCountBadge'),
  rulesList: document.getElementById('rulesList'),

  toastRegion: document.getElementById('toastRegion'),
};

function apiUrl(route, params = {}) {
  const qs = new URLSearchParams({ route });
  for (const [k, v] of Object.entries(params)) {
    if (v !== undefined && v !== null && String(v) !== '') {
      qs.set(k, String(v));
    }
  }
  return `api.php?${qs.toString()}`;
}

function getVietnamTodayParts() {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Ho_Chi_Minh',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  }).formatToParts(new Date());
  const map = Object.fromEntries(parts.map((p) => [p.type, p.value]));
  return {
    year: Number(map.year),
    month: Number(map.month),
    day: Number(map.day),
    ymd: `${map.year}-${map.month}-${map.day}`,
    dateTimeLocal: `${map.year}-${map.month}-${map.day}T${map.hour}:${map.minute}`,
  };
}

function pad2(n) {
  return String(n).padStart(2, '0');
}

function getCurrentYearMonth() {
  return `${state.year}-${pad2(state.month)}`;
}

function getMonthBounds(year, month) {
  const lastDay = new Date(year, month, 0).getDate();
  return {
    start: `${year}-${pad2(month)}-01`,
    end: `${year}-${pad2(month)}-${pad2(lastDay)}`,
  };
}

function formatVnd(amount) {
  const num = Number(amount) || 0;
  return `${new Intl.NumberFormat('vi-VN').format(Math.abs(Math.round(num)))} ₫`;
}

function formatSignedVnd(amount, forceSign = true) {
  const num = Math.round(Number(amount) || 0);
  if (num === 0) return '0 ₫';
  const sign = num > 0 ? (forceSign ? '+' : '') : '-';
  return `${sign}${formatVnd(num)}`;
}

function formatCompactVnd(amount) {
  const abs = Math.abs(Math.round(Number(amount) || 0));
  if (abs >= 1_000_000_000) return `${(abs / 1_000_000_000).toFixed(1).replace(/\.0$/, '')}B`;
  if (abs >= 1_000_000) return `${(abs / 1_000_000).toFixed(1).replace(/\.0$/, '')}M`;
  if (abs >= 1_000) return `${Math.round(abs / 1_000)}k`;
  return String(abs);
}

function formatVietnameseDay(ymd) {
  const [y, m, d] = ymd.split('-').map(Number);
  if (!y || !m || !d) return ymd;
  const dt = new Date(Date.UTC(y, m - 1, d));
  const weekdays = ['Chủ nhật', 'Thứ 2', 'Thứ 3', 'Thứ 4', 'Thứ 5', 'Thứ 6', 'Thứ 7'];
  return `${weekdays[dt.getUTCDay()]}, ${pad2(d)}/${pad2(m)}/${y}`;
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
  setTimeout(() => {
    toast.remove();
  }, 4200);
}

function showGlobalError(message) {
  els.globalErrorText.textContent = message;
  els.globalErrorBanner.classList.remove('hidden');
}

function hideGlobalError() {
  els.globalErrorBanner.classList.add('hidden');
}

async function apiRequest(route, { method = 'GET', params = {}, body = null } = {}) {
  const upperMethod = method.toUpperCase();
  const headers = {
    Accept: 'application/json',
  };

  // Use POST + X-HTTP-Method-Override for PATCH/DELETE to ensure 100% compatibility on strict cPanel WAFs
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
    const err = new Error(data?.error || `Yêu cầu thất bại (HTTP ${res.status})`);
    err.status = res.status;
    err.code = data?.code || '';
    throw err;
  }

  return data;
}

function setSyncingUi(active, label = '') {
  state.isSyncing = active;
  els.syncBtnIcon.classList.toggle('spin', active);
  els.syncBtnLabel.textContent = active ? (label || 'Đang đồng bộ...') : 'Đồng bộ SePay';
}

function renderLoadingSkeletons() {
  els.calendarGrid.replaceChildren();
  for (let i = 0; i < 35; i += 1) {
    const sk = createEl('div', 'day-cell skeleton');
    els.calendarGrid.appendChild(sk);
  }

  els.transactionList.replaceChildren();
  for (let i = 0; i < 4; i += 1) {
    const card = createEl('div', 'tx-card skeleton');
    card.style.minHeight = '5.5rem';
    els.transactionList.appendChild(card);
  }
}

function populateCategories() {
  const categories = state.health.categories?.length
    ? state.health.categories
    : ['Ăn uống', 'Di chuyển', 'Hóa đơn', 'Mua sắm', 'Nhà cửa', 'Giải trí', 'Sức khỏe', 'Thu nhập', 'Khác'];

  const targets = [els.txCategorySelect, els.ruleCategorySelect].filter(Boolean);
  for (const select of targets) {
    select.replaceChildren();
    for (const cat of categories) {
      const opt = document.createElement('option');
      opt.value = cat;
      opt.textContent = cat;
      select.appendChild(opt);
    }
  }
}

function populateBankSelects() {
  const lockedId = state.health.default_bank_account_id || '';
  const isSingleMode = Boolean(lockedId);
  const selects = [els.bankFilterSelect, els.syncBankSelect];

  for (const select of selects) {
    const currentVal = select.value;
    select.replaceChildren();

    if (!isSingleMode) {
      const allOpt = document.createElement('option');
      allOpt.value = '';
      allOpt.textContent =
        select === els.bankFilterSelect ? 'Tất cả tài khoản' : 'Tất cả tài khoản liên kết';
      select.appendChild(allOpt);
    }

    for (const acc of state.accounts) {
      const opt = document.createElement('option');
      opt.value = acc.id;
      const bankName = acc.bank_short_name || 'Bank';
      const masked = acc.account_last4 ? `••••${acc.account_last4}` : '';
      const label = acc.label ? ` (${acc.label})` : '';
      opt.textContent = `${bankName} ${masked}${label}`.trim();
      select.appendChild(opt);
    }

    if (isSingleMode) {
      if (!state.accounts.length) {
        const fallbackOpt = document.createElement('option');
        fallbackOpt.value = lockedId;
        fallbackOpt.textContent = 'Tài khoản mặc định (cố định)';
        select.appendChild(fallbackOpt);
      }
      select.value = lockedId;
      select.disabled = true;
    } else {
      select.disabled = false;
      if (currentVal && state.accounts.some((a) => a.id === currentVal)) {
        select.value = currentVal;
      }
    }
  }
}

function renderHealthStatus() {
  const configured = Boolean(state.health.sepay_configured);
  els.sepayStatusDot.classList.toggle('online', configured);
  els.sepayStatusDot.title = configured
    ? `SePay API v2 đã cấu hình (${state.health.sepay_env})`
    : 'Chưa cấu hình SEPAY_API_KEY trong .env';

  els.syncEnvBadge.textContent = String(state.health.sepay_env || 'production').toUpperCase();
  els.syncLastAt.textContent = state.health.last_sync_at || 'Chưa đồng bộ';
  els.sepayConfigNotice.classList.toggle('hidden', configured);

  if (state.health.last_sync_at) {
    els.syncMetaSubtitle.textContent = `Đồng bộ SePay gần nhất: ${state.health.last_sync_at} · Tự đồng bộ khi tải trang`;
  } else {
    els.syncMetaSubtitle.textContent = configured
      ? 'Tự động đồng bộ SePay mỗi khi tải trang'
      : 'Chọn ngày để xem chi tiết hoặc cấu hình SEPAY_API_KEY trong .env';
  }
}

function renderKpis() {
  const totals = state.calendarSummary?.totals || {
    total_in: 0,
    total_out: 0,
    net: 0,
    count_in: 0,
    count_out: 0,
    unannotated_count: 0,
  };

  els.kpiInValue.textContent = `+${formatVnd(totals.total_in)}`;
  els.kpiInMeta.textContent = `${totals.count_in} giao dịch vào`;

  els.kpiOutValue.textContent = `-${formatVnd(totals.total_out)}`;
  els.kpiOutMeta.textContent = `${totals.count_out} giao dịch ra`;

  els.kpiNetValue.textContent = formatSignedVnd(totals.net);
  els.kpiNetValue.classList.toggle('text-in', totals.net > 0);
  els.kpiNetValue.classList.toggle('text-out', totals.net < 0);
  els.kpiNetMeta.textContent =
    totals.net >= 0 ? 'Dương dòng tiền trong tháng' : 'Chi vượt thu trong tháng';

  els.kpiUnannotatedValue.textContent = String(totals.unannotated_count);
  els.kpiUnannotatedMeta.textContent =
    totals.unannotated_count > 0
      ? 'Bấm để lọc & bổ sung lý do chi tiêu'
      : 'Tất cả giao dịch đã có lý do rõ ràng';
}

function renderCalendar() {
  els.currentMonthLabel.textContent = `Tháng ${pad2(state.month)} / ${state.year}`;
  els.calendarGrid.replaceChildren();

  const todayYmd = getVietnamTodayParts().ymd;
  const dayMap = new Map((state.calendarSummary?.days || []).map((d) => [d.day, d]));

  const firstOfMonth = new Date(state.year, state.month - 1, 1);
  const daysInMonth = new Date(state.year, state.month, 0).getDate();
  const startOffset = (firstOfMonth.getDay() + 6) % 7;
  const totalCells = Math.ceil((startOffset + daysInMonth) / 7) * 7;

  const prevMonthDate = new Date(state.year, state.month - 1, 0);
  const prevMonthDays = prevMonthDate.getDate();

  for (let i = 0; i < totalCells; i += 1) {
    let cellYear = state.year;
    let cellMonth = state.month;
    let cellDay = 1;
    let isOutside = false;

    if (i < startOffset) {
      isOutside = true;
      cellDay = prevMonthDays - startOffset + i + 1;
      cellMonth = state.month - 1;
      if (cellMonth < 1) {
        cellMonth = 12;
        cellYear -= 1;
      }
    } else if (i >= startOffset + daysInMonth) {
      isOutside = true;
      cellDay = i - (startOffset + daysInMonth) + 1;
      cellMonth = state.month + 1;
      if (cellMonth > 12) {
        cellMonth = 1;
        cellYear += 1;
      }
    } else {
      cellDay = i - startOffset + 1;
    }

    const ymd = `${cellYear}-${pad2(cellMonth)}-${pad2(cellDay)}`;
    const dayData = !isOutside ? dayMap.get(ymd) : null;

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'day-cell';
    if (isOutside) btn.classList.add('outside');
    if (ymd === todayYmd) btn.classList.add('today');
    if (state.scopeMode === 'day' && ymd === state.selectedDay) btn.classList.add('selected');
    btn.setAttribute('aria-label', `Ngày ${pad2(cellDay)}/${pad2(cellMonth)}/${cellYear}`);

    const topRow = createEl('div', 'day-top');
    topRow.appendChild(createEl('span', 'day-num', String(cellDay)));
    if (dayData && dayData.unannotated_count > 0) {
      const dot = createEl('span', 'day-unannotated');
      dot.title = `${dayData.unannotated_count} giao dịch chưa gắn lý do`;
      topRow.appendChild(dot);
    }
    btn.appendChild(topRow);

    const flows = createEl('div', 'day-flows');
    if (dayData) {
      if (dayData.total_in > 0) {
        flows.appendChild(
          createEl('span', 'day-flow-line text-in', `+${formatCompactVnd(dayData.total_in)}`),
        );
      }
      if (dayData.total_out > 0) {
        flows.appendChild(
          createEl('span', 'day-flow-line text-out', `-${formatCompactVnd(dayData.total_out)}`),
        );
      }
      const bar = createEl(
        'div',
        `day-bar ${dayData.net >= 0 ? 'day-bar-in' : 'day-bar-out'}`,
      );
      flows.appendChild(bar);
    }
    btn.appendChild(flows);

    btn.addEventListener('click', () => {
      if (isOutside) {
        state.year = cellYear;
        state.month = cellMonth;
        state.selectedDay = ymd;
        state.scopeMode = 'day';
        loadMonthAndTransactions();
        return;
      }
      state.selectedDay = ymd;
      state.scopeMode = 'day';
      renderCalendar();
      loadTransactionsOnly();
    });

    els.calendarGrid.appendChild(btn);
  }
}

function renderScopeSummary() {
  if (state.scopeMode === 'day') {
    els.selectedScopeLabel.textContent = formatVietnameseDay(state.selectedDay);
    els.toggleScopeBtn.textContent = 'Xem cả tháng';
  } else {
    els.selectedScopeLabel.textContent = `Toàn bộ Tháng ${pad2(state.month)}/${state.year}`;
    els.toggleScopeBtn.textContent = 'Về ngày đã chọn';
  }

  let totalIn = 0;
  let totalOut = 0;
  for (const tx of state.transactions) {
    if (tx.exclude_from_stats) continue;
    if (tx.transfer_type === 'in') totalIn += tx.amount;
    else totalOut += tx.amount;
  }

  els.scopeIn.textContent = `+${formatVnd(totalIn)}`;
  els.scopeOut.textContent = `-${formatVnd(totalOut)}`;
  const net = totalIn - totalOut;
  els.scopeNet.textContent = formatSignedVnd(net);
  els.scopeNet.classList.toggle('text-in', net > 0);
  els.scopeNet.classList.toggle('text-out', net < 0);
}

function renderTransactions() {
  renderScopeSummary();
  els.transactionList.replaceChildren();

  if (!state.transactions.length) {
    const empty = createEl('div', 'empty-state');
    const title =
      state.filter === 'unannotated'
        ? 'Không còn giao dịch thiếu lý do'
        : 'Chưa có giao dịch nào';
    const desc =
      state.scopeMode === 'day'
        ? 'Chưa ghi nhận biến động số dư hay chi tiêu thủ công trong ngày này.'
        : 'Chưa có dữ liệu khớp bộ lọc trong tháng hiện tại.';

    empty.appendChild(createEl('h3', '', title));
    empty.appendChild(createEl('p', '', desc));

    const actions = createEl('div', 'empty-actions');
    const addBtn = createEl('button', 'btn-candy btn-sm', '+ Ghi chi tiêu');
    addBtn.type = 'button';
    addBtn.addEventListener('click', () => openAddDialog());
    actions.appendChild(addBtn);

    const syncBtn = createEl('button', 'btn-glass btn-sm', 'Đồng bộ SePay');
    syncBtn.type = 'button';
    syncBtn.addEventListener('click', () => openSyncDialog());
    actions.appendChild(syncBtn);

    empty.appendChild(actions);
    els.transactionList.appendChild(empty);
    return;
  }

  for (const tx of state.transactions) {
    const isUnannotated = !tx.reason || !tx.reason.trim();
    const isExcluded = Boolean(tx.exclude_from_stats);
    const card = createEl(
      'article',
      `tx-card${isUnannotated ? ' unannotated' : ''}${isExcluded ? ' is-excluded' : ''}`,
    );

    const top = createEl('div', 'tx-top');
    const reasonWrap = createEl('div', 'tx-reason-wrap');
    if (isUnannotated) {
      reasonWrap.appendChild(
        createEl('p', 'tx-reason-missing', 'Chưa ghi lý do chi tiêu — bấm "Ghi lý do" để chú thích'),
      );
    } else {
      reasonWrap.appendChild(createEl('p', 'tx-reason', tx.reason));
    }

    const amountCol = createEl('div', 'tx-amount-col');
    const sign = tx.transfer_type === 'in' ? '+' : '-';
    const amountEl = createEl(
      'span',
      `tx-amount font-metric ${tx.transfer_type === 'in' ? 'text-in' : 'text-out'}`,
      `${sign}${formatVnd(tx.amount)}`,
    );
    amountCol.appendChild(amountEl);

    if (tx.accumulated !== null && tx.accumulated !== undefined) {
      const accPrefix = Number(tx.accumulated) < 0 ? '-' : '';
      amountCol.appendChild(
        createEl('span', 'tx-balance font-metric', `SD: ${accPrefix}${formatVnd(tx.accumulated)}`),
      );
    }

    top.append(reasonWrap, amountCol);
    card.appendChild(top);

    if (tx.transaction_content) {
      const memo = createEl('p', 'tx-memo font-metric', `ND: ${tx.transaction_content}`);
      card.appendChild(memo);
    }

    if (tx.note) {
      card.appendChild(createEl('p', 'tx-note', tx.note));
    }

    // Inline Quick-Classify bar for unannotated transactions (2-tap classification without opening modal)
    if (isUnannotated) {
      const quickBox = createEl('div', 'quick-classify-box');
      const quickCats = tx.transfer_type === 'in'
        ? ['Thu nhập', 'Chuyển khoản', 'Khác']
        : ['Ăn uống', 'Di chuyển', 'Mua sắm', 'Hóa đơn', 'Giải trí', 'Chuyển khoản'];
      let chosenCat = quickCats[0];

      const chipRow = createEl('div', 'quick-classify-chips');
      const chipBtns = [];
      for (const cat of quickCats) {
        const cBtn = createEl('button', `mini-chip${cat === chosenCat ? ' active' : ''}`, cat);
        cBtn.type = 'button';
        cBtn.addEventListener('click', () => {
          chosenCat = cat;
          for (const b of chipBtns) b.classList.toggle('active', b === cBtn);
          quickInput.focus();
        });
        chipBtns.push(cBtn);
        chipRow.appendChild(cBtn);
      }

      const inputRow = createEl('div', 'quick-classify-row');
      const quickInput = document.createElement('input');
      quickInput.type = 'text';
      quickInput.className = 'input-glass quick-classify-input';
      quickInput.placeholder = 'Gõ nhanh lý do chi tiêu (Enter để lưu)...';
      quickInput.maxLength = 240;

      const quickSaveBtn = createEl('button', 'btn-candy btn-sm', 'Lưu');
      quickSaveBtn.type = 'button';

      const submitQuick = async () => {
        const val = quickInput.value.trim();
        if (!val) {
          quickInput.focus();
          return;
        }
        quickSaveBtn.disabled = true;
        quickSaveBtn.textContent = '...';
        try {
          await apiRequest(`/transactions/${tx.id}`, {
            method: 'PATCH',
            body: { reason: val, category: chosenCat },
          });
          showToast(`Đã gắn nhanh: ${val} [${chosenCat}]`);
          await loadMonthAndTransactions({ silent: true });
        } catch (err) {
          showToast(err.message, 'error');
          quickSaveBtn.disabled = false;
          quickSaveBtn.textContent = 'Lưu';
        }
      };

      quickSaveBtn.addEventListener('click', submitQuick);
      quickInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
          e.preventDefault();
          submitQuick();
        }
      });

      inputRow.append(quickInput, quickSaveBtn);
      quickBox.append(chipRow, inputRow);
      card.appendChild(quickBox);
    }

    const footer = createEl('div', 'tx-footer');
    const tags = createEl('div', 'tx-tags');

    tags.appendChild(createEl('span', 'badge-status badge-neutral', tx.category || 'Khác'));
    if (isExcluded) {
      tags.appendChild(createEl('span', 'badge-status badge-warn', 'KHÔNG TÍNH THU/CHI'));
    }
    if (tx.tags && tx.tags.trim()) {
      tags.appendChild(createEl('span', 'badge-status badge-neutral font-metric', tx.tags.trim()));
    }
    tags.appendChild(
      createEl(
        'span',
        `badge-status ${tx.source === 'sepay' ? 'badge-candy' : 'badge-neutral'}`,
        tx.source === 'sepay' ? 'SEPAY' : 'THỦ CÔNG',
      ),
    );

    if (tx.bank_brand_name || tx.account_last4) {
      const bankLabel = [tx.bank_brand_name, tx.account_last4 ? `••••${tx.account_last4}` : '']
        .filter(Boolean)
        .join(' ');
      tags.appendChild(createEl('span', 'badge-status badge-neutral', bankLabel));
    }

    const timeText =
      state.scopeMode === 'day'
        ? String(tx.transaction_date || '').slice(11, 16)
        : `${String(tx.tx_day || '').slice(8, 10)}/${String(tx.tx_day || '').slice(5, 7)} ${String(tx.transaction_date || '').slice(11, 16)}`;
    tags.appendChild(createEl('span', 'tx-time font-metric', timeText));

    const editBtn = createEl('button', 'tx-edit-btn', isUnannotated ? 'Ghi lý do' : 'Sửa');
    editBtn.type = 'button';
    editBtn.addEventListener('click', () => openEditDialog(tx));

    footer.append(tags, editBtn);
    card.appendChild(footer);

    els.transactionList.appendChild(card);
  }
}

function renderCategoryBreakdown() {
  const categories = state.calendarSummary?.categories || [];
  const totalOut = state.calendarSummary?.totals?.total_out || 0;
  els.breakdownCount.textContent = `${categories.length} danh mục`;
  els.categoryBreakdown.replaceChildren();

  if (!categories.length) {
    els.categoryBreakdown.appendChild(
      createEl('p', 'section-subtitle', 'Chưa có khoản chi tiêu nào trong tháng này.'),
    );
    return;
  }

  for (const row of categories.slice(0, 6)) {
    const pct = totalOut > 0 ? Math.min(100, Math.round((row.total_out / totalOut) * 100)) : 0;
    const item = createEl('div', 'breakdown-item');

    const top = createEl('div', 'breakdown-row');
    top.appendChild(createEl('span', '', `${row.category} (${row.count})`));
    top.appendChild(createEl('strong', 'font-metric', `${formatVnd(row.total_out)} · ${pct}%`));

    const track = createEl('div', 'breakdown-track');
    const fill = createEl('div', 'breakdown-fill');
    fill.style.width = `${Math.max(pct, 3)}%`;
    track.appendChild(fill);

    item.append(top, track);
    els.categoryBreakdown.appendChild(item);
  }
}

async function loadTransactionsOnly() {
  try {
    const params = {};
    if (state.scopeMode === 'day' && state.selectedDay) {
      params.day = state.selectedDay;
    } else {
      params.month = getCurrentYearMonth();
    }
    if (state.bankAccountId) params.bank_account_id = state.bankAccountId;
    if (state.filter === 'in' || state.filter === 'out') {
      params.transfer_type = state.filter;
    } else if (state.filter === 'unannotated') {
      params.unannotated = '1';
    }
    if (state.searchQuery.trim()) {
      params.q = state.searchQuery.trim();
    }

    const res = await apiRequest('/transactions', { params });
    state.transactions = res.items || [];
    renderTransactions();
  } catch (err) {
    showGlobalError(err.message);
  }
}

async function loadMonthAndTransactions({ silent = false } = {}) {
  hideGlobalError();
  state.isLoading = true;
  if (!silent) {
    renderLoadingSkeletons();
  }

  try {
    const ym = getCurrentYearMonth();
    const calParams = { month: ym };
    if (state.bankAccountId) calParams.bank_account_id = state.bankAccountId;

    const txParams = {};
    if (state.scopeMode === 'day' && state.selectedDay.startsWith(ym)) {
      txParams.day = state.selectedDay;
    } else if (state.scopeMode === 'day') {
      state.selectedDay = `${ym}-01`;
      txParams.day = state.selectedDay;
    } else {
      txParams.month = ym;
    }
    if (state.bankAccountId) txParams.bank_account_id = state.bankAccountId;
    if (state.filter === 'in' || state.filter === 'out') {
      txParams.transfer_type = state.filter;
    } else if (state.filter === 'unannotated') {
      txParams.unannotated = '1';
    }
    if (state.searchQuery.trim()) {
      txParams.q = state.searchQuery.trim();
    }

    const [calendarData, txData] = await Promise.all([
      apiRequest('/calendar', { params: calParams }),
      apiRequest('/transactions', { params: txParams }),
    ]);

    state.calendarSummary = calendarData;
    state.transactions = txData.items || [];

    renderKpis();
    renderCalendar();
    renderTransactions();
    renderCategoryBreakdown();
  } catch (err) {
    showGlobalError(err.message);
  } finally {
    state.isLoading = false;
  }
}

/**
 * Automatically sync SePay API v2 (on reload, PWA resume from background, and periodic live refresh).
 * Pulls newest 50 transactions in 1 fast request and updates calendar/ledger immediately.
 */
async function triggerAutoSync({ quietWhenUnchanged = false } = {}) {
  if (!state.health.sepay_configured || !state.health.auto_sync_on_reload || state.isSyncing) {
    return;
  }

  setSyncingUi(true, 'Đang đồng bộ...');
  if (!quietWhenUnchanged) {
    els.syncMetaSubtitle.textContent = 'Đang tự động đồng bộ biến động số dư từ SePay...';
  }

  try {
    const res = await apiRequest('/sepay/sync', {
      method: 'POST',
      body: {
        auto: true,
        bank_account_id: state.bankAccountId || state.health.default_bank_account_id || '',
      },
    });

    if (res.synced_at) {
      state.health.last_sync_at = res.synced_at;
    }

    if (res.skipped_cooldown) {
      renderHealthStatus();
      return;
    }

    if (res.accounts_refreshed > 0) {
      const accountsRes = await apiRequest('/sepay/accounts');
      state.accounts = accountsRes.accounts || [];
      populateBankSelects();
    }

    // If current month is empty but SePay returned newer transactions in another month, jump there
    const currentMonthCount = state.calendarSummary?.totals?.total_count || 0;
    if (res.latest_tx_day && currentMonthCount === 0 && !res.latest_tx_day.startsWith(getCurrentYearMonth())) {
      const [ly, lm] = res.latest_tx_day.split('-').map(Number);
      if (ly && lm) {
        state.year = ly;
        state.month = lm;
        state.selectedDay = res.latest_tx_day;
        state.scopeMode = 'day';
      }
    }

    if (res.inserted > 0 || (res.latest_tx_day && currentMonthCount === 0)) {
      await loadMonthAndTransactions({ silent: true });
    }

    renderHealthStatus();
    if (res.inserted > 0) {
      showToast(`Đã tự đồng bộ SePay: +${res.inserted} giao dịch mới.`);
    } else if (!quietWhenUnchanged) {
      showToast('Đã tự đồng bộ SePay (dữ liệu đã mới nhất).');
    }
  } catch (err) {
    renderHealthStatus();
    if (!quietWhenUnchanged) {
      showToast(`Tự đồng bộ SePay thất bại: ${err.message}`, 'error');
    }
  } finally {
    setSyncingUi(false);
  }
}

let liveSyncTimerId = null;

function startLiveAutoSyncListeners() {
  if (!state.health.sepay_configured || !state.health.auto_sync_on_reload) {
    return;
  }

  // Trigger instant sync whenever user switches back to KNF PWA from MB Bank / lock screen
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      triggerAutoSync({ quietWhenUnchanged: true });
    }
  });

  // Trigger sync when restored from Safari/Chrome bfcache
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
      triggerAutoSync({ quietWhenUnchanged: true });
    }
  });

  // Lightweight live poll every 15s ONLY while the app is actively open on screen
  if (liveSyncTimerId) clearInterval(liveSyncTimerId);
  liveSyncTimerId = setInterval(() => {
    if (document.visibilityState === 'visible' && !state.isSyncing) {
      triggerAutoSync({ quietWhenUnchanged: true });
    }
  }, 15_000);
}

function setTransferTypeToggle(type) {
  els.txTypeInput.value = type;
  for (const btn of els.segBtns) {
    const active = btn.dataset.type === type;
    btn.classList.toggle('active', active);
    btn.setAttribute('aria-pressed', String(active));
  }
  if (type === 'in' && els.txCategorySelect.value === 'Chưa phân loại') {
    els.txCategorySelect.value = 'Thu nhập';
  }
}

let activeEditingTx = null;
let openDebtsCache = [];

async function loadOpenDebtsForLink(tx) {
  if (!els.linkDebtBox || !els.linkDebtSelect) return;
  els.linkDebtBox.classList.remove('hidden');
  els.linkDebtSelect.replaceChildren();
  const loadingOpt = document.createElement('option');
  loadingOpt.value = '';
  loadingOpt.textContent = 'Đang tải danh sách khoản nợ đang mở...';
  els.linkDebtSelect.appendChild(loadingOpt);

  try {
    const res = await apiRequest('/debts', { params: { status: 'open' } });
    openDebtsCache = res.items || [];
    els.linkDebtSelect.replaceChildren();
    const defaultOpt = document.createElement('option');
    defaultOpt.value = '';
    defaultOpt.textContent = openDebtsCache.length
      ? '-- Chọn khoản nợ để ghi nhận trả --'
      : 'Không có khoản nợ nào đang mở';
    els.linkDebtSelect.appendChild(defaultOpt);

    for (const d of openDebtsCache) {
      const dirLabel = d.direction === 'receivable' ? 'Phải thu' : 'Phải trả';
      const opt = document.createElement('option');
      opt.value = String(d.id);
      opt.textContent = `[${dirLabel}] ${d.person_name} — còn ${formatVnd(d.remaining_amount)}`;
      els.linkDebtSelect.appendChild(opt);
    }
    if (els.linkDebtBtn) {
      els.linkDebtBtn.disabled = openDebtsCache.length === 0;
    }
  } catch {
    els.linkDebtSelect.replaceChildren();
    const errOpt = document.createElement('option');
    errOpt.value = '';
    errOpt.textContent = 'Không tải được sổ nợ';
    els.linkDebtSelect.appendChild(errOpt);
  }
}

function openAddDialog() {
  activeEditingTx = null;
  els.txForm.reset();
  els.txFormError.classList.add('hidden');
  els.txIdInput.value = '';
  els.txSourceInput.value = 'manual';
  els.txDialogTitle.textContent = 'Ghi nhận chi tiêu / thu nhập';
  els.txDialogSubtitle.textContent = 'Thêm giao dịch thủ công kèm lý do chi tiêu rõ ràng';
  els.manualFieldsGroup.classList.remove('hidden');
  els.sepayReadonlyCard.classList.add('hidden');
  els.deleteTxBtn.classList.add('hidden');
  if (els.txExcludeStatsInput) els.txExcludeStatsInput.checked = false;
  if (els.linkDebtBox) els.linkDebtBox.classList.add('hidden');
  els.saveTxBtn.textContent = 'Lưu giao dịch';

  setTransferTypeToggle('out');
  const nowParts = getVietnamTodayParts();
  const targetDay = state.selectedDay || nowParts.ymd;
  const timeSuffix = nowParts.dateTimeLocal.slice(11, 16);
  els.txDateInput.value = `${targetDay}T${timeSuffix}`;
  els.txBankInput.value = 'Tiền mặt';
  els.txCategorySelect.value = 'Ăn uống';

  els.txDialog.showModal();
  els.txAmountInput.focus();
}

function openEditDialog(tx) {
  activeEditingTx = tx;
  els.txForm.reset();
  els.txFormError.classList.add('hidden');
  els.txIdInput.value = String(tx.id);
  els.txSourceInput.value = tx.source;
  els.txReasonInput.value = tx.reason || '';
  els.txCategorySelect.value = tx.category || 'Khác';
  if (els.txTagsInput) els.txTagsInput.value = tx.tags || '';
  els.txNoteInput.value = tx.note || '';
  if (els.txExcludeStatsInput) {
    els.txExcludeStatsInput.checked = Boolean(tx.exclude_from_stats);
  }
  loadOpenDebtsForLink(tx);

  if (tx.source === 'sepay') {
    els.txDialogTitle.textContent = 'Cập nhật lý do giao dịch SePay';
    els.txDialogSubtitle.textContent = 'Dữ liệu số tiền & nội dung ngân hàng được giữ nguyên để đối soát';
    els.manualFieldsGroup.classList.add('hidden');
    els.sepayReadonlyCard.classList.remove('hidden');
    els.deleteTxBtn.classList.add('hidden');

    const sign = tx.transfer_type === 'in' ? '+' : '-';
    els.sepayReadonlyAmount.textContent = `${sign}${formatVnd(tx.amount)}`;
    els.sepayReadonlyAmount.className = `font-metric sepay-readonly-amount ${tx.transfer_type === 'in' ? 'text-in' : 'text-out'
      }`;

    const bankMeta = [
      tx.bank_brand_name || 'Ngân hàng',
      tx.account_last4 ? `••••${tx.account_last4}` : '',
      tx.transaction_date,
      tx.reference_number ? `REF: ${tx.reference_number}` : '',
    ]
      .filter(Boolean)
      .join(' · ');
    els.sepayReadonlyMeta.textContent = bankMeta;
    els.sepayReadonlyContent.textContent = tx.transaction_content || '(Không có nội dung chuyển khoản)';
    els.saveTxBtn.textContent = 'Lưu lý do chi tiêu';
  } else {
    els.txDialogTitle.textContent = 'Chỉnh sửa giao dịch thủ công';
    els.txDialogSubtitle.textContent = 'Cập nhật số tiền, thời gian hoặc lý do chi tiêu';
    els.manualFieldsGroup.classList.remove('hidden');
    els.sepayReadonlyCard.classList.add('hidden');
    els.deleteTxBtn.classList.remove('hidden');

    setTransferTypeToggle(tx.transfer_type);
    els.txAmountInput.value = String(tx.amount);
    els.txDateInput.value = String(tx.transaction_date || '').slice(0, 16).replace(' ', 'T');
    els.txBankInput.value = tx.bank_brand_name || 'Tiền mặt';
    els.txContentInput.value = tx.transaction_content || '';
    els.saveTxBtn.textContent = 'Cập nhật';
  }

  els.txDialog.showModal();
  els.txReasonInput.focus();
}

function applySyncPreset(preset) {
  for (const btn of els.syncPresetBtns) {
    btn.classList.toggle('active', btn.dataset.syncPreset === preset);
  }

  const today = getVietnamTodayParts();
  if (preset === 'month') {
    const bounds = getMonthBounds(state.year, state.month);
    els.syncFromInput.value = bounds.start;
    els.syncToInput.value = bounds.end;
    return;
  }

  const endDate = new Date(Date.UTC(today.year, today.month - 1, today.day));
  const daysBack = preset === '7d' ? 6 : 29;
  const startDate = new Date(endDate.getTime() - daysBack * 86_400_000);
  const fmt = (d) =>
    `${d.getUTCFullYear()}-${pad2(d.getUTCMonth() + 1)}-${pad2(d.getUTCDate())}`;
  els.syncFromInput.value = fmt(startDate);
  els.syncToInput.value = fmt(endDate);
}

function openSyncDialog() {
  els.syncResultBox.classList.add('hidden');
  els.syncFormError.classList.add('hidden');
  applySyncPreset('month');
  if (state.bankAccountId) {
    els.syncBankSelect.value = state.bankAccountId;
  }
  renderHealthStatus();
  els.syncDialog.showModal();
}

function setActiveFilterChip(filter) {
  state.filter = filter;
  for (const chip of els.filterChips) {
    chip.classList.toggle('active', chip.dataset.filter === filter);
  }
}

function bindEvents() {
  els.prevMonthBtn.addEventListener('click', () => {
    state.month -= 1;
    if (state.month < 1) {
      state.month = 12;
      state.year -= 1;
    }
    state.selectedDay = `${getCurrentYearMonth()}-01`;
    loadMonthAndTransactions();
  });

  els.nextMonthBtn.addEventListener('click', () => {
    state.month += 1;
    if (state.month > 12) {
      state.month = 1;
      state.year += 1;
    }
    state.selectedDay = `${getCurrentYearMonth()}-01`;
    loadMonthAndTransactions();
  });

  els.todayBtn.addEventListener('click', () => {
    const today = getVietnamTodayParts();
    state.year = today.year;
    state.month = today.month;
    state.selectedDay = today.ymd;
    state.scopeMode = 'day';
    loadMonthAndTransactions();
  });

  els.bankFilterSelect.addEventListener('change', () => {
    state.bankAccountId = els.bankFilterSelect.value;
    loadMonthAndTransactions();
  });

  els.retryLoadBtn.addEventListener('click', () => loadMonthAndTransactions());

  els.toggleScopeBtn.addEventListener('click', () => {
    state.scopeMode = state.scopeMode === 'day' ? 'month' : 'day';
    renderCalendar();
    loadTransactionsOnly();
  });

  const openUnannotatedFilter = () => {
    state.scopeMode = 'month';
    setActiveFilterChip('unannotated');
    renderCalendar();
    loadTransactionsOnly();
  };

  els.kpiUnannotatedCard.addEventListener('click', openUnannotatedFilter);
  els.kpiUnannotatedCard.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      openUnannotatedFilter();
    }
  });

  for (const chip of els.filterChips) {
    chip.addEventListener('click', () => {
      setActiveFilterChip(chip.dataset.filter);
      loadTransactionsOnly();
    });
  }

  let searchTimer = null;
  els.searchInput.addEventListener('input', () => {
    state.searchQuery = els.searchInput.value;
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => loadTransactionsOnly(), 220);
  });

  // Add/Edit Dialog
  els.openAddBtn.addEventListener('click', () => openAddDialog());
  els.closeTxDialogBtn.addEventListener('click', () => els.txDialog.close());
  els.cancelTxBtn.addEventListener('click', () => els.txDialog.close());

  for (const btn of els.segBtns) {
    btn.addEventListener('click', () => setTransferTypeToggle(btn.dataset.type));
  }

  for (const chip of els.quickAmountBtns) {
    chip.addEventListener('click', () => {
      els.txAmountInput.value = chip.dataset.amount;
      els.txAmountInput.focus();
    });
  }

  els.txForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    els.txFormError.classList.add('hidden');

    const id = els.txIdInput.value.trim();
    const source = els.txSourceInput.value;
    const reason = els.txReasonInput.value.trim();
    const category = els.txCategorySelect.value;
    const tags = els.txTagsInput ? els.txTagsInput.value.trim() : '';
    const note = els.txNoteInput.value.trim();
    const excludeFromStats = els.txExcludeStatsInput ? els.txExcludeStatsInput.checked : false;

    if (!reason) {
      els.txFormError.textContent = 'Vui lòng nhập lý do chi tiêu / nguồn thu.';
      els.txFormError.classList.remove('hidden');
      els.txReasonInput.focus();
      return;
    }

    els.saveTxBtn.disabled = true;
    try {
      if (id && source === 'sepay') {
        await apiRequest(`/transactions/${id}`, {
          method: 'PATCH',
          body: { reason, category, tags, note, exclude_from_stats: excludeFromStats },
        });
        showToast('Đã cập nhật lý do chi tiêu cho giao dịch SePay.');
      } else {
        const rawAmount = els.txAmountInput.value.replace(/[.,\s₫đ]/g, '');
        const amount = Number.parseInt(rawAmount, 10);
        if (!Number.isSafeInteger(amount) || amount <= 0) {
          throw new Error('Số tiền phải là số nguyên dương (VNĐ).');
        }
        const payload = {
          transfer_type: els.txTypeInput.value,
          amount,
          transaction_date: els.txDateInput.value,
          bank_brand_name: els.txBankInput.value.trim() || 'Tiền mặt',
          transaction_content: els.txContentInput.value.trim(),
          reason,
          category,
          tags,
          note,
          exclude_from_stats: excludeFromStats,
        };

        if (id) {
          await apiRequest(`/transactions/${id}`, {
            method: 'PATCH',
            body: payload,
          });
          showToast('Đã cập nhật giao dịch.');
        } else {
          await apiRequest('/transactions', {
            method: 'POST',
            body: payload,
          });
          showToast('Đã ghi nhận giao dịch mới.');
        }
      }

      els.txDialog.close();
      await loadMonthAndTransactions();
    } catch (err) {
      els.txFormError.textContent = err.message;
      els.txFormError.classList.remove('hidden');
    } finally {
      els.saveTxBtn.disabled = false;
    }
  });

  els.deleteTxBtn.addEventListener('click', async () => {
    const id = els.txIdInput.value.trim();
    if (!id) return;
    if (!window.confirm('Bạn có chắc chắn muốn xóa giao dịch thủ công này?')) return;

    els.deleteTxBtn.disabled = true;
    try {
      await apiRequest(`/transactions/${id}`, { method: 'DELETE' });
      els.txDialog.close();
      showToast('Đã xóa giao dịch thủ công.');
      await loadMonthAndTransactions();
    } catch (err) {
      els.txFormError.textContent = err.message;
      els.txFormError.classList.remove('hidden');
    } finally {
      els.deleteTxBtn.disabled = false;
    }
  });

  // Sync Dialog (manual force sync bypasses auto-sync cooldown)
  els.openSyncBtn.addEventListener('click', () => openSyncDialog());
  els.closeSyncDialogBtn.addEventListener('click', () => els.syncDialog.close());
  els.cancelSyncBtn.addEventListener('click', () => els.syncDialog.close());

  for (const btn of els.syncPresetBtns) {
    btn.addEventListener('click', () => applySyncPreset(btn.dataset.syncPreset));
  }

  els.refreshAccountsBtn.addEventListener('click', async () => {
    els.syncFormError.classList.add('hidden');
    els.refreshAccountsBtn.disabled = true;
    try {
      const data = await apiRequest('/sepay/accounts', { params: { refresh: '1' } });
      state.accounts = data.accounts || [];
      populateBankSelects();
      showToast(`Đã tải ${state.accounts.length} tài khoản ngân hàng từ SePay.`);
    } catch (err) {
      els.syncFormError.textContent = err.message;
      els.syncFormError.classList.remove('hidden');
    } finally {
      els.refreshAccountsBtn.disabled = false;
    }
  });

  els.dedupeSepayBtn?.addEventListener('click', async () => {
    els.syncFormError.classList.add('hidden');
    els.dedupeSepayBtn.disabled = true;
    try {
      const preview = await apiRequest('/sepay/dedupe', { method: 'POST', body: { dry_run: true } });
      if (!preview.duplicates_found) {
        showToast('Không phát hiện giao dịch SePay nào bị trùng lặp.');
        return;
      }
      const ok = window.confirm(
        `Phát hiện ${preview.duplicates_found} bản ghi giao dịch SePay bị lặp (${preview.duplicate_groups} nhóm).\nHệ thống sẽ giữ lại bản đã gắn lý do (nếu có) và xóa ${preview.duplicates_found} bản thừa. Bạn muốn dọn ngay không?`,
      );
      if (!ok) return;
      const done = await apiRequest('/sepay/dedupe', { method: 'POST', body: { dry_run: false } });
      showToast(`Đã dọn sạch ${done.deleted} giao dịch bị trùng lặp!`);
      await loadMonthAndTransactions({ silent: true });
    } catch (err) {
      els.syncFormError.textContent = err.message;
      els.syncFormError.classList.remove('hidden');
    } finally {
      els.dedupeSepayBtn.disabled = false;
    }
  });

  els.syncForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    els.syncFormError.classList.add('hidden');
    els.syncResultBox.classList.add('hidden');

    els.runSyncBtn.disabled = true;
    setSyncingUi(true, 'Đang đồng bộ...');
    els.runSyncBtn.textContent = 'Đang đồng bộ...';

    try {
      const res = await apiRequest('/sepay/sync', {
        method: 'POST',
        body: {
          auto: false,
          date_from: els.syncFromInput.value,
          date_to: els.syncToInput.value,
          bank_account_id: els.syncBankSelect.value,
          transfer_type: els.syncTypeSelect.value,
        },
      });

      state.health.last_sync_at = res.synced_at;
      renderHealthStatus();

      const accountsRes = await apiRequest('/sepay/accounts');
      state.accounts = accountsRes.accounts || [];
      populateBankSelects();

      els.syncResultBox.textContent =
        `Đồng bộ thành công (${res.pages_fetched} trang): ` +
        `Thêm mới ${res.inserted} giao dịch, bỏ qua ${res.skipped} giao dịch đã có.` +
        (res.truncated ? ' (Dữ liệu nhiều hơn giới hạn 15 trang — hãy chia nhỏ khoảng ngày để kéo đủ.)' : '');
      els.syncResultBox.classList.remove('hidden');

      showToast(`Đã đồng bộ +${res.inserted} giao dịch mới từ SePay.`);
      await loadMonthAndTransactions({ silent: true });
    } catch (err) {
      els.syncFormError.textContent = err.message;
      els.syncFormError.classList.remove('hidden');
    } finally {
      els.runSyncBtn.disabled = false;
      setSyncingUi(false);
      els.runSyncBtn.textContent = 'Bắt đầu đồng bộ';
    }
  });

  // Link current editing transaction to an open debt payment
  els.linkDebtBtn?.addEventListener('click', async () => {
    if (!activeEditingTx) return;
    const debtId = Number(els.linkDebtSelect?.value || 0);
    if (!debtId) {
      showToast('Hãy chọn một khoản nợ đang mở trước.', 'error');
      return;
    }
    const debt = openDebtsCache.find((d) => d.id === debtId);
    if (!debt) return;

    const payAmount = Math.min(activeEditingTx.amount, debt.remaining_amount);
    if (!window.confirm(`Ghi nhận đợt trả ${formatVnd(payAmount)} cho khoản nợ "${debt.person_name}" từ giao dịch này?`)) {
      return;
    }

    els.linkDebtBtn.disabled = true;
    try {
      await apiRequest(`/debts/${debtId}/payments`, {
        method: 'POST',
        body: {
          amount: payAmount,
          paid_at: activeEditingTx.transaction_date,
          note: `Gắn từ GD #${activeEditingTx.id}${activeEditingTx.reason ? ' · ' + activeEditingTx.reason : ''}`.slice(0, 300),
          transaction_id: activeEditingTx.id,
        },
      });
      showToast(`Đã gắn giao dịch vào khoản nợ của ${debt.person_name} (${formatVnd(payAmount)}).`);
      await loadOpenDebtsForLink(activeEditingTx);
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      els.linkDebtBtn.disabled = false;
    }
  });

  // Auto-categorization Rules Dialog
  els.openRulesBtn?.addEventListener('click', () => openRulesDialog());
  els.closeRulesDialogBtn?.addEventListener('click', () => els.rulesDialog?.close());
  els.closeRulesFooterBtn?.addEventListener('click', () => els.rulesDialog?.close());

  els.ruleForm?.addEventListener('submit', async (e) => {
    e.preventDefault();
    els.ruleFormError.classList.add('hidden');
    const keyword = els.ruleKeywordInput.value.trim();
    if (!keyword) {
      els.ruleFormError.textContent = 'Vui lòng nhập từ khóa (VD: GRAB|XANHSM hoặc TPBANK).';
      els.ruleFormError.classList.remove('hidden');
      els.ruleKeywordInput.focus();
      return;
    }

    els.saveRuleBtn.disabled = true;
    try {
      await apiRequest('/rules', {
        method: 'POST',
        body: {
          keyword,
          transfer_type: els.ruleTypeSelect.value,
          category: els.ruleCategorySelect.value,
          default_reason: els.ruleReasonInput.value.trim(),
          exclude_from_stats: els.ruleExcludeInput.checked,
        },
      });
      els.ruleForm.reset();
      showToast('Đã thêm quy tắc tự động phân loại.');
      await loadRulesList();
    } catch (err) {
      els.ruleFormError.textContent = err.message;
      els.ruleFormError.classList.remove('hidden');
    } finally {
      els.saveRuleBtn.disabled = false;
    }
  });

  els.applyRulesBtn?.addEventListener('click', async () => {
    els.applyRulesBtn.disabled = true;
    try {
      const res = await apiRequest('/rules/apply', { method: 'POST', body: {} });
      showToast(
        res.updated > 0
          ? `Đã tự động phân loại ${res.updated} giao dịch chưa gắn lý do.`
          : 'Không có giao dịch chưa gắn lý do nào khớp quy tắc hiện tại.',
      );
      if (res.updated > 0) {
        await loadMonthAndTransactions({ silent: true });
      }
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      els.applyRulesBtn.disabled = false;
    }
  });

  // Add custom category
  els.addCustomCategoryBtn?.addEventListener('click', async () => {
    const name = (els.customCategoryInput?.value || '').trim();
    if (!name) {
      showToast('Nhập tên danh mục cần thêm.', 'error');
      return;
    }
    els.addCustomCategoryBtn.disabled = true;
    try {
      const res = await apiRequest('/categories', { method: 'POST', body: { name } });
      if (res.all) {
        state.health.categories = res.all;
        populateCategories();
      }
      els.customCategoryInput.value = '';
      showToast(`Đã thêm danh mục "${name}".`);
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      els.addCustomCategoryBtn.disabled = false;
    }
  });

  // AI batch suggestion for unannotated transactions in current month
  els.aiSuggestBtn?.addEventListener('click', async () => {
    els.aiSuggestBtn.disabled = true;
    const origLabel = els.aiSuggestBtn.textContent;
    els.aiSuggestBtn.textContent = '✨ Đang phân tích...';
    try {
      const res = await apiRequest('/ai/suggest-annotations', {
        method: 'POST',
        body: { month: getCurrentYearMonth() },
      });
      const list = res.suggestions || [];
      if (!list.length) {
        showToast('Không có giao dịch chưa gắn lý do nào để AI gợi ý trong tháng này.');
        return;
      }
      const preview = list.slice(0, 5).map((s) => `• #${s.id}: ${s.reason} [${s.category}]`).join('\n');
      const ok = window.confirm(
        `AI gợi ý phân loại cho ${list.length} giao dịch:\n${preview}${list.length > 5 ? '\n...' : ''}\n\nBạn có muốn áp dụng toàn bộ gợi ý này không?`,
      );
      if (!ok) return;
      for (const s of list) {
        await apiRequest(`/transactions/${s.id}`, {
          method: 'PATCH',
          body: { reason: s.reason, category: s.category },
        });
      }
      showToast(`Đã áp dụng gợi ý AI cho ${list.length} giao dịch!`);
      await loadMonthAndTransactions({ silent: true });
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      els.aiSuggestBtn.disabled = false;
      els.aiSuggestBtn.textContent = origLabel;
    }
  });
}

async function openRulesDialog() {
  if (!els.rulesDialog) return;
  els.ruleFormError.classList.add('hidden');
  els.rulesDialog.showModal();
  await loadRulesList();
}

async function loadRulesList() {
  if (!els.rulesList) return;
  els.rulesList.replaceChildren(createEl('p', 'section-subtitle', 'Đang tải quy tắc...'));
  try {
    const res = await apiRequest('/rules');
    const items = res.items || [];
    els.rulesCountBadge.textContent = `${items.length} quy tắc`;
    els.rulesList.replaceChildren();

    if (!items.length) {
      els.rulesList.appendChild(
        createEl('p', 'section-subtitle', 'Chưa có quy tắc nào. VD: thêm từ khóa GRAB|XANHSM → Di chuyển, hoặc TPBANK → Không tính thu/chi.'),
      );
      return;
    }

    const dirLabels = { all: 'Tất cả', out: 'Tiền ra', in: 'Tiền vào' };
    for (const rule of items) {
      const row = createEl('div', `rule-item${rule.active ? '' : ' is-inactive'}`);
      const info = createEl('div', 'rule-info');
      const head = createEl('div', 'rule-head');
      head.appendChild(createEl('code', 'font-metric rule-keyword', rule.keyword));
      head.appendChild(createEl('span', 'badge-status badge-neutral', rule.category));
      head.appendChild(createEl('span', 'badge-status badge-neutral', dirLabels[rule.transfer_type] || 'Tất cả'));
      if (rule.exclude_from_stats) {
        head.appendChild(createEl('span', 'badge-status badge-warn', 'KHÔNG TÍNH THU/CHI'));
      }
      info.appendChild(head);
      if (rule.default_reason) {
        info.appendChild(createEl('p', 'rule-reason', `Lý do tự điền: ${rule.default_reason}`));
      }

      const actions = createEl('div', 'rule-actions');
      const toggleBtn = createEl('button', 'btn-ghost btn-sm', rule.active ? 'Đang bật' : 'Đã tắt');
      toggleBtn.type = 'button';
      toggleBtn.addEventListener('click', async () => {
        toggleBtn.disabled = true;
        try {
          await apiRequest(`/rules/${rule.id}`, {
            method: 'PATCH',
            body: { active: !rule.active },
          });
          await loadRulesList();
        } catch (err) {
          showToast(err.message, 'error');
        }
      });

      const delBtn = createEl('button', 'btn-danger-ghost btn-sm', 'Xóa');
      delBtn.type = 'button';
      delBtn.addEventListener('click', async () => {
        if (!window.confirm(`Xóa quy tắc "${rule.keyword}"?`)) return;
        delBtn.disabled = true;
        try {
          await apiRequest(`/rules/${rule.id}`, { method: 'DELETE' });
          showToast('Đã xóa quy tắc.');
          await loadRulesList();
        } catch (err) {
          showToast(err.message, 'error');
        }
      });

      actions.append(toggleBtn, delBtn);
      row.append(info, actions);
      els.rulesList.appendChild(row);
    }
  } catch (err) {
    els.rulesList.replaceChildren(createEl('p', 'form-error', err.message));
  }
}

let oneSignalReadyInstance = null;

function isIosDevice() {
  return /iPad|iPhone|iPod/i.test(navigator.userAgent) ||
    (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
}

function isStandalonePwa() {
  return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
}

function updateNotifyButtonLabel(subscribed) {
  if (!els.notifyBtnLabel) return;
  if (!state.health.onesignal_configured) {
    els.notifyBtnLabel.textContent = 'Nhắc nhở';
    return;
  }
  els.notifyBtnLabel.textContent = subscribed ? 'Đã bật TB' : 'Bật TB';
}

function getOneSignalState() {
  return window.__knfOneSignalState || { instance: null, error: '', scriptFailed: false };
}

function bindOneSignalInstance(OneSignal) {
  if (!OneSignal) return;
  oneSignalReadyInstance = OneSignal;
  const optedIn = Boolean(OneSignal.User?.PushSubscription?.optedIn);
  updateNotifyButtonLabel(optedIn);

  OneSignal.User?.PushSubscription?.addEventListener?.('change', (ev) => {
    updateNotifyButtonLabel(Boolean(ev?.current?.optedIn));
  });
}

function initOneSignalIfConfigured() {
  const appId = state.health.onesignal_app_id || '';
  if (!appId) {
    // Only register our lightweight fallback SW when OneSignal isn't managing OneSignalSDKWorker.js
    if ('serviceWorker' in navigator && (window.location.protocol === 'https:' || window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1')) {
      navigator.serviceWorker.register('sw.js').catch(() => { });
    }
    return;
  }

  const osState = getOneSignalState();
  if (osState.instance) {
    bindOneSignalInstance(osState.instance);
    return;
  }

  window.addEventListener('knf:onesignal-ready', () => {
    bindOneSignalInstance(getOneSignalState().instance);
  }, { once: true });

  window.addEventListener('knf:onesignal-error', () => {
    updateNotifyButtonLabel(false);
  }, { once: true });
}

async function handleNotifyButtonClick() {
  if (!state.health.onesignal_configured) {
    showToast('Điền ONESIGNAL_APP_ID và ONESIGNAL_REST_API_KEY vào file .env trên cPanel để bật thông báo iPhone.', 'error');
    return;
  }

  if (isIosDevice() && !isStandalonePwa()) {
    showToast('Trên iPhone, hãy bấm Chia sẻ → Thêm vào Màn hình chính rồi mở từ icon KNF để bật thông báo.', 'error');
    return;
  }

  if (window.location.protocol !== 'https:' && window.location.hostname !== 'localhost' && window.location.hostname !== '127.0.0.1') {
    showToast('Thông báo đẩy trên iPhone yêu cầu chạy web qua HTTPS (bật AutoSSL trên cPanel).', 'error');
    return;
  }

  const osState = getOneSignalState();
  if (!oneSignalReadyInstance && osState.instance) {
    bindOneSignalInstance(osState.instance);
  }

  if (!oneSignalReadyInstance) {
    if (osState.error) {
      showToast(`Lỗi OneSignal: ${osState.error}`, 'error');
    } else if (window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1') {
      showToast('OneSignal chỉ chạy trên đúng Site URL (https://knf.kntech.co) trừ khi bật Local Testing trong OneSignal.', 'error');
    } else {
      showToast('Chưa tải xong OneSignal SDK. Hãy tắt AdBlock (nếu có), kiểm tra OneSignalSDKWorker.js ở root rồi tải lại trang.', 'error');
    }
    return;
  }

  const optedIn = Boolean(oneSignalReadyInstance.User?.PushSubscription?.optedIn);
  if (!optedIn) {
    try {
      await oneSignalReadyInstance.Notifications.requestPermission();
      const nowOptedIn = Boolean(oneSignalReadyInstance.User?.PushSubscription?.optedIn);
      updateNotifyButtonLabel(nowOptedIn);
      if (nowOptedIn) {
        showToast('Đã bật thông báo nhắc phân loại giao dịch cho thiết bị này!');
      } else {
        showToast('Bạn chưa cho phép thông báo. Hãy kiểm tra Cài đặt thông báo trên iPhone.', 'error');
      }
    } catch (err) {
      showToast(`Không thể bật thông báo: ${err?.message || 'Lỗi trình duyệt'}`, 'error');
    }
    return;
  }

  // Already subscribed -> allow 1-tap test push
  if (!window.confirm('Thiết bị này đã bật thông báo. Bạn muốn gửi thử 1 thông báo ngay bây giờ không?')) {
    return;
  }
  try {
    await apiRequest('/notifications/test', { method: 'POST', body: {} });
    showToast('Đã gửi thông báo thử! Kiểm tra màn hình iPhone của bạn.');
  } catch (err) {
    showToast(`Gửi thông báo thử thất bại: ${err.message}`, 'error');
  }
}

async function init() {
  const today = getVietnamTodayParts();
  state.year = today.year;
  state.month = today.month;
  state.selectedDay = today.ymd;

  // Support deep link from iPhone push notification: /?filter=unannotated
  const urlParams = new URLSearchParams(window.location.search);
  const initialFilter = urlParams.get('filter');
  if (initialFilter === 'unannotated' || initialFilter === 'in' || initialFilter === 'out') {
    state.scopeMode = 'month';
    setActiveFilterChip(initialFilter);
  }

  bindEvents();
  els.notifyToggleBtn?.addEventListener('click', () => handleNotifyButtonClick());
  renderLoadingSkeletons();

  try {
    const [health, accountsData] = await Promise.all([
      apiRequest('/health'),
      apiRequest('/sepay/accounts'),
    ]);
    state.health = health;
    state.bankAccountId = health.default_bank_account_id || '';
    state.accounts = accountsData.accounts || [];
    populateCategories();
    populateBankSelects();
    renderHealthStatus();
    updateNotifyButtonLabel(false);
    initOneSignalIfConfigured();
  } catch (err) {
    showGlobalError(err.message);
  }

  // Render cached SQLite data immediately, then auto-sync SePay + start live listeners
  await loadMonthAndTransactions();
  triggerAutoSync({ quietWhenUnchanged: false });
  startLiveAutoSyncListeners();
}

init();
