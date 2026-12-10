const state = {
  year: 0,
  month: 0,
  categories: [],
  budgets: [],
  budgetSummary: { total_limit: 0, total_spent: 0, remaining: 0, percent: 0 },
  bills: [],
  analytics: null,
};

const els = {
  prevMonthBtn: document.getElementById('prevMonthBtn'),
  nextMonthBtn: document.getElementById('nextMonthBtn'),
  todayBtn: document.getElementById('todayBtn'),
  currentMonthLabel: document.getElementById('currentMonthLabel'),
  globalErrorBanner: document.getElementById('globalErrorBanner'),
  globalErrorText: document.getElementById('globalErrorText'),
  retryLoadBtn: document.getElementById('retryLoadBtn'),

  kpiBudgetLimit: document.getElementById('kpiBudgetLimit'),
  kpiBudgetCount: document.getElementById('kpiBudgetCount'),
  kpiBudgetSpent: document.getElementById('kpiBudgetSpent'),
  kpiBudgetPct: document.getElementById('kpiBudgetPct'),
  kpiBudgetRemaining: document.getElementById('kpiBudgetRemaining'),
  kpiBudgetStatus: document.getElementById('kpiBudgetStatus'),
  kpiBillsPending: document.getElementById('kpiBillsPending'),
  kpiBillsMeta: document.getElementById('kpiBillsMeta'),

  copyPrevBudgetsBtn: document.getElementById('copyPrevBudgetsBtn'),
  budgetForm: document.getElementById('budgetForm'),
  budgetCategorySelect: document.getElementById('budgetCategorySelect'),
  budgetLimitInput: document.getElementById('budgetLimitInput'),
  saveBudgetBtn: document.getElementById('saveBudgetBtn'),
  budgetsList: document.getElementById('budgetsList'),

  billForm: document.getElementById('billForm'),
  billTitleInput: document.getElementById('billTitleInput'),
  billAmountInput: document.getElementById('billAmountInput'),
  billCategorySelect: document.getElementById('billCategorySelect'),
  billDueDayInput: document.getElementById('billDueDayInput'),
  saveBillBtn: document.getElementById('saveBillBtn'),
  billsList: document.getElementById('billsList'),

  trendChartBox: document.getElementById('trendChartBox'),
  compareSubtitle: document.getElementById('compareSubtitle'),
  categoryCompareList: document.getElementById('categoryCompareList'),
  toastRegion: document.getElementById('toastRegion'),
};

const vndFmt = new Intl.NumberFormat('vi-VN');
const pad2 = (n) => String(n).padStart(2, '0');
const ymStr = () => `${state.year}-${pad2(state.month)}`;
const formatVnd = (n) => `${vndFmt.format(Math.abs(Math.round(Number(n) || 0)))} ₫`;
const formatCompact = (n) => {
  const a = Math.abs(Math.round(Number(n) || 0));
  if (a >= 1_000_000_000) return `${(a / 1_000_000_000).toFixed(1).replace(/\.0$/, '')}B`;
  if (a >= 1_000_000) return `${(a / 1_000_000).toFixed(1).replace(/\.0$/, '')}M`;
  if (a >= 1_000) return `${Math.round(a / 1_000)}k`;
  return String(a);
};

function createEl(tag, className = '', text = '') {
  const el = document.createElement(tag);
  if (className) el.className = className;
  if (text !== '') el.textContent = text;
  return el;
}

function showToast(message, variant = 'success') {
  const t = createEl('div', `toast ${variant}`, message);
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
  const res = await fetch(`api.php?${sp.toString()}`, {
    method: fetchMethod,
    headers,
    body: fetchBody,
    cache: 'no-store',
  });
  const data = await res.json().catch(() => null);
  if (!res.ok) throw new Error(data?.error || `HTTP ${res.status}`);
  return data;
}

function populateCategorySelects() {
  const cats = state.categories.length ? state.categories : ['Ăn uống', 'Di chuyển', 'Hóa đơn', 'Mua sắm', 'Nhà cửa', 'Giải trí', 'Sức khỏe', 'Khác'];
  for (const select of [els.budgetCategorySelect, els.billCategorySelect]) {
    select.replaceChildren();
    for (const c of cats) {
      const opt = document.createElement('option');
      opt.value = c;
      opt.textContent = c;
      select.appendChild(opt);
    }
  }
  els.billCategorySelect.value = cats.includes('Hóa đơn') ? 'Hóa đơn' : cats[0];
}

function renderKpis() {
  els.currentMonthLabel.textContent = `Tháng ${pad2(state.month)} / ${state.year}`;
  const s = state.budgetSummary;
  els.kpiBudgetLimit.textContent = formatVnd(s.total_limit);
  els.kpiBudgetCount.textContent = `${state.budgets.length} danh mục đã đặt`;
  els.kpiBudgetSpent.textContent = formatVnd(s.total_spent);
  els.kpiBudgetPct.textContent = `${s.percent}% hạn mức`;

  const rem = Number(s.remaining) || 0;
  els.kpiBudgetRemaining.textContent = rem < 0 ? `-${formatVnd(rem)}` : formatVnd(rem);
  els.kpiBudgetRemaining.classList.toggle('text-in', rem >= 0);
  els.kpiBudgetRemaining.classList.toggle('text-out', rem < 0);
  els.kpiBudgetStatus.textContent = rem < 0 ? 'Đã vượt tổng ngân sách tháng!' : 'Trong mức an toàn';

  const pendingBills = state.bills.filter((b) => b.active && b.month_status === 'pending');
  const pendingTotal = pendingBills.reduce((acc, b) => acc + (Number(b.amount) || 0), 0);
  els.kpiBillsPending.textContent = String(pendingBills.length);
  els.kpiBillsMeta.textContent = `${formatVnd(pendingTotal)} chưa đóng tháng này`;
}

function renderBudgets() {
  els.budgetsList.replaceChildren();
  if (!state.budgets.length) {
    els.budgetsList.appendChild(
      createEl('p', 'section-subtitle', 'Chưa đặt hạn mức nào cho tháng này. Chọn danh mục ở trên hoặc bấm "Chép tháng trước".'),
    );
    return;
  }

  for (const b of state.budgets) {
    const item = createEl('div', 'budget-item');
    const head = createEl('div', 'budget-item-head');
    const left = createEl('div', 'rule-head');
    left.appendChild(createEl('strong', '', b.category));
    const badgeCls = b.status === 'exceeded' ? 'badge-out' : b.status === 'warning' ? 'badge-warn' : 'badge-in';
    const badgeText = b.status === 'exceeded' ? 'VƯỢT HẠN MỨC' : b.status === 'warning' ? 'SẮP CHẠM' : 'AN TOÀN';
    left.appendChild(createEl('span', `badge-status ${badgeCls}`, badgeText));

    const delBtn = createEl('button', 'btn-danger-ghost btn-sm', 'Xóa');
    delBtn.type = 'button';
    delBtn.addEventListener('click', async () => {
      if (!window.confirm(`Xóa hạn mức danh mục "${b.category}"?`)) return;
      try {
        await apiRequest(`/budgets/${b.id}`, { method: 'DELETE' });
        showToast('Đã xóa hạn mức.');
        await loadAll();
      } catch (err) {
        showToast(err.message, 'error');
      }
    });
    head.append(left, delBtn);

    const meta = createEl('div', 'breakdown-row font-metric');
    meta.appendChild(createEl('span', '', `${formatVnd(b.spent_amount)} / ${formatVnd(b.limit_amount)}`));
    meta.appendChild(createEl('strong', b.status === 'exceeded' ? 'text-out' : '', `${b.percent}%`));

    const track = createEl('div', 'breakdown-track');
    const fill = createEl('div', `breakdown-fill budget-fill-${b.status}`);
    fill.style.width = `${Math.min(100, Math.max(b.percent, 2))}%`;
    track.appendChild(fill);

    item.append(head, meta, track);
    els.budgetsList.appendChild(item);
  }
}

function renderBills() {
  els.billsList.replaceChildren();
  if (!state.bills.length) {
    els.billsList.appendChild(createEl('p', 'section-subtitle', 'Chưa có hóa đơn định kỳ nào.'));
    return;
  }

  for (const bill of state.bills) {
    const row = createEl('div', `rule-item${bill.month_status === 'paid' ? ' is-inactive' : ''}`);
    const info = createEl('div', 'rule-info');
    const head = createEl('div', 'rule-head');
    head.appendChild(createEl('strong', '', bill.title));
    head.appendChild(createEl('span', 'badge-status badge-neutral font-metric', `Ngày ${bill.due_day}`));

    if (bill.month_status === 'paid') {
      head.appendChild(createEl('span', 'badge-status badge-in', 'ĐÃ ĐÓNG'));
    } else if (bill.due_state === 'overdue') {
      head.appendChild(createEl('span', 'badge-status badge-out', `QUÁ HẠN ${Math.abs(bill.days_until_due || 0)} NGÀY`));
    } else if (bill.due_state === 'due_soon') {
      head.appendChild(createEl('span', 'badge-status badge-warn', bill.days_until_due === 0 ? 'ĐÓNG HÔM NAY' : `CÒN ${bill.days_until_due} NGÀY`));
    } else {
      head.appendChild(createEl('span', 'badge-status badge-neutral', 'CHƯA ĐÓNG'));
    }

    info.appendChild(head);
    info.appendChild(createEl('p', 'rule-reason font-metric', `${formatVnd(bill.amount)} · ${bill.category}`));

    const actions = createEl('div', 'rule-actions');
    const toggleBtn = createEl(
      'button',
      bill.month_status === 'paid' ? 'btn-ghost btn-sm' : 'btn-candy btn-sm',
      bill.month_status === 'paid' ? 'Bỏ đánh dấu' : 'Đã đóng',
    );
    toggleBtn.type = 'button';
    toggleBtn.addEventListener('click', async () => {
      toggleBtn.disabled = true;
      try {
        await apiRequest(`/bills/${bill.id}/status`, {
          method: 'POST',
          body: {
            year_month: ymStr(),
            status: bill.month_status === 'paid' ? 'pending' : 'paid',
            paid_amount: bill.amount,
          },
        });
        showToast(bill.month_status === 'paid' ? 'Đã chuyển về chưa đóng.' : `Đã đánh dấu đóng "${bill.title}".`);
        await loadAll();
      } catch (err) {
        showToast(err.message, 'error');
      } finally {
        toggleBtn.disabled = false;
      }
    });

    const delBtn = createEl('button', 'btn-danger-ghost btn-sm', 'Xóa');
    delBtn.type = 'button';
    delBtn.addEventListener('click', async () => {
      if (!window.confirm(`Xóa hóa đơn định kỳ "${bill.title}"?`)) return;
      try {
        await apiRequest(`/bills/${bill.id}`, { method: 'DELETE' });
        showToast('Đã xóa hóa đơn.');
        await loadAll();
      } catch (err) {
        showToast(err.message, 'error');
      }
    });

    actions.append(toggleBtn, delBtn);
    row.append(info, actions);
    els.billsList.appendChild(row);
  }
}

function renderTrendChart() {
  els.trendChartBox.replaceChildren();
  const months = state.analytics?.months || [];
  if (!months.length) {
    els.trendChartBox.appendChild(createEl('p', 'section-subtitle', 'Chưa có dữ liệu xu hướng.'));
    return;
  }

  const maxVal = Math.max(1, ...months.flatMap((m) => [m.total_in, m.total_out]));
  const width = 560;
  const height = 220;
  const padBottom = 34;
  const padTop = 24;
  const chartH = height - padBottom - padTop;
  const groupW = width / months.length;
  const barW = Math.min(26, groupW * 0.28);

  const svgNS = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(svgNS, 'svg');
  svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
  svg.setAttribute('class', 'trend-svg');

  months.forEach((m, idx) => {
    const cx = idx * groupW + groupW / 2;
    const hIn = Math.max(2, Math.round((m.total_in / maxVal) * chartH));
    const hOut = Math.max(2, Math.round((m.total_out / maxVal) * chartH));

    const rIn = document.createElementNS(svgNS, 'rect');
    rIn.setAttribute('x', String(cx - barW - 3));
    rIn.setAttribute('y', String(padTop + chartH - hIn));
    rIn.setAttribute('width', String(barW));
    rIn.setAttribute('height', String(hIn));
    rIn.setAttribute('rx', '5');
    rIn.setAttribute('fill', '#34d399');
    rIn.setAttribute('opacity', '0.85');
    svg.appendChild(rIn);

    const rOut = document.createElementNS(svgNS, 'rect');
    rOut.setAttribute('x', String(cx + 3));
    rOut.setAttribute('y', String(padTop + chartH - hOut));
    rOut.setAttribute('width', String(barW));
    rOut.setAttribute('height', String(hOut));
    rOut.setAttribute('rx', '5');
    rOut.setAttribute('fill', '#ff2e55');
    rOut.setAttribute('opacity', '0.9');
    svg.appendChild(rOut);

    const valOut = document.createElementNS(svgNS, 'text');
    valOut.setAttribute('x', String(cx + 3 + barW / 2));
    valOut.setAttribute('y', String(Math.max(12, padTop + chartH - hOut - 5)));
    valOut.setAttribute('text-anchor', 'middle');
    valOut.setAttribute('fill', '#fda4af');
    valOut.setAttribute('font-size', '10');
    valOut.textContent = m.total_out > 0 ? formatCompact(m.total_out) : '';
    svg.appendChild(valOut);

    const lbl = document.createElementNS(svgNS, 'text');
    lbl.setAttribute('x', String(cx));
    lbl.setAttribute('y', String(height - 10));
    lbl.setAttribute('text-anchor', 'middle');
    lbl.setAttribute('fill', '#a1a1aa');
    lbl.setAttribute('font-size', '11');
    lbl.textContent = `${m.month.slice(5)}/${m.month.slice(2, 4)}`;
    svg.appendChild(lbl);
  });

  els.trendChartBox.appendChild(svg);
}

function renderComparison() {
  const a = state.analytics;
  els.compareSubtitle.textContent = a ? `Tháng ${a.end_month} so với ${a.prev_month}` : '--';
  els.categoryCompareList.replaceChildren();
  const rows = a?.category_comparison || [];
  if (!rows.length) {
    els.categoryCompareList.appendChild(createEl('p', 'section-subtitle', 'Chưa có dữ liệu so sánh giữa 2 tháng.'));
    return;
  }

  for (const r of rows.slice(0, 8)) {
    const item = createEl('div', 'rule-item');
    const info = createEl('div', 'rule-info');
    info.appendChild(createEl('strong', '', r.category));
    info.appendChild(
      createEl('p', 'rule-reason font-metric', `Tháng này: ${formatVnd(r.current_out)} · Trước: ${formatVnd(r.prev_out)}`),
    );

    const badgeCls = r.diff > 0 ? 'badge-out' : r.diff < 0 ? 'badge-in' : 'badge-neutral';
    const sign = r.diff > 0 ? '+' : '';
    const badge = createEl('span', `badge-status ${badgeCls} font-metric`, `${sign}${r.diff_pct}%`);
    item.append(info, badge);
    els.categoryCompareList.appendChild(item);
  }
}

async function loadAll() {
  els.globalErrorBanner.classList.add('hidden');
  try {
    const ym = ymStr();
    const [bRes, billRes, anRes] = await Promise.all([
      apiRequest('/budgets', { params: { month: ym } }),
      apiRequest('/bills', { params: { month: ym } }),
      apiRequest('/analytics', { params: { month: ym, months: 6 } }),
    ]);
    state.budgets = bRes.items || [];
    state.budgetSummary = bRes.summary || state.budgetSummary;
    state.bills = billRes.items || [];
    state.analytics = anRes;

    renderKpis();
    renderBudgets();
    renderBills();
    renderTrendChart();
    renderComparison();
  } catch (err) {
    els.globalErrorText.textContent = err.message;
    els.globalErrorBanner.classList.remove('hidden');
  }
}

function bindEvents() {
  els.prevMonthBtn.addEventListener('click', () => {
    state.month -= 1;
    if (state.month < 1) {
      state.month = 12;
      state.year -= 1;
    }
    loadAll();
  });
  els.nextMonthBtn.addEventListener('click', () => {
    state.month += 1;
    if (state.month > 12) {
      state.month = 1;
      state.year += 1;
    }
    loadAll();
  });
  els.todayBtn.addEventListener('click', () => {
    const now = new Date();
    state.year = now.getFullYear();
    state.month = now.getMonth() + 1;
    loadAll();
  });
  els.retryLoadBtn.addEventListener('click', () => loadAll());

  els.budgetForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const raw = els.budgetLimitInput.value.replace(/[^\d]/g, '');
    const limit = Number.parseInt(raw, 10);
    if (!Number.isSafeInteger(limit) || limit <= 0) {
      showToast('Nhập hạn mức hợp lệ (số nguyên dương VNĐ).', 'error');
      return;
    }
    els.saveBudgetBtn.disabled = true;
    try {
      await apiRequest('/budgets', {
        method: 'POST',
        body: { year_month: ymStr(), category: els.budgetCategorySelect.value, limit_amount: limit },
      });
      els.budgetLimitInput.value = '';
      showToast('Đã lưu hạn mức ngân sách.');
      await loadAll();
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      els.saveBudgetBtn.disabled = false;
    }
  });

  els.copyPrevBudgetsBtn.addEventListener('click', async () => {
    els.copyPrevBudgetsBtn.disabled = true;
    try {
      const res = await apiRequest('/budgets/copy-prev', { method: 'POST', body: { year_month: ymStr() } });
      showToast(res.copied > 0 ? `Đã sao chép ${res.copied} hạn mức từ tháng trước.` : 'Tháng trước chưa có hạn mức mới để sao chép.');
      await loadAll();
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      els.copyPrevBudgetsBtn.disabled = false;
    }
  });

  els.billForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const title = els.billTitleInput.value.trim();
    const amount = Number.parseInt(els.billAmountInput.value.replace(/[^\d]/g, ''), 10);
    const dueDay = Number.parseInt(els.billDueDayInput.value, 10);
    if (!title || !Number.isSafeInteger(amount) || amount <= 0 || !dueDay) {
      showToast('Vui lòng nhập đầy đủ tên, số tiền và ngày đóng (1–31).', 'error');
      return;
    }
    els.saveBillBtn.disabled = true;
    try {
      await apiRequest('/bills', {
        method: 'POST',
        body: { title, amount, category: els.billCategorySelect.value, due_day: dueDay },
      });
      els.billTitleInput.value = '';
      els.billAmountInput.value = '';
      showToast('Đã thêm hóa đơn định kỳ.');
      await loadAll();
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      els.saveBillBtn.disabled = false;
    }
  });
}

async function init() {
  const now = new Date();
  state.year = now.getFullYear();
  state.month = now.getMonth() + 1;
  bindEvents();
  try {
    const h = await apiRequest('/health');
    state.categories = h.categories || [];
  } catch {
    state.categories = [];
  }
  populateCategorySelects();
  await loadAll();
}

init();
