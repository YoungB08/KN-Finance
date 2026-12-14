const state = {
  data: null,
};

const els = {
  globalErrorBanner: document.getElementById('globalErrorBanner'),
  globalErrorText: document.getElementById('globalErrorText'),
  retryLoadBtn: document.getElementById('retryLoadBtn'),

  kpiNetWorth: document.getElementById('kpiNetWorth'),
  kpiTotalAssets: document.getElementById('kpiTotalAssets'),
  kpiTotalLiabilities: document.getElementById('kpiTotalLiabilities'),
  kpiLiabMeta: document.getElementById('kpiLiabMeta'),
  kpiTpbank: document.getElementById('kpiTpbank'),
  kpiManualUpdated: document.getElementById('kpiManualUpdated'),

  manualBalanceForm: document.getElementById('manualBalanceForm'),
  mbBalanceInput: document.getElementById('mbBalanceInput'),
  mbAnchorAtInput: document.getElementById('mbAnchorAtInput'),
  mbLiveFormulaBox: document.getElementById('mbLiveFormulaBox'),
  cashBalanceInput: document.getElementById('cashBalanceInput'),
  saveBalancesBtn: document.getElementById('saveBalancesBtn'),
  nwBreakdownList: document.getElementById('nwBreakdownList'),

  exportMonthInput: document.getElementById('exportMonthInput'),
  exportCsvBtn: document.getElementById('exportCsvBtn'),
  saveSnapshotBtn: document.getElementById('saveSnapshotBtn'),
  nwChartBox: document.getElementById('nwChartBox'),
  nwSnapCount: document.getElementById('nwSnapCount'),
  nwSnapshotsList: document.getElementById('nwSnapshotsList'),
  toastRegion: document.getElementById('toastRegion'),
};

const vndFmt = new Intl.NumberFormat('vi-VN');
const formatVnd = (n) => `${vndFmt.format(Math.abs(Math.round(Number(n) || 0)))} ₫`;
const formatSigned = (n) => {
  const num = Math.round(Number(n) || 0);
  if (num === 0) return '0 ₫';
  return `${num > 0 ? '+' : '-'}${formatVnd(num)}`;
};
const formatCompact = (n) => {
  const a = Math.abs(Math.round(Number(n) || 0));
  const sign = n < 0 ? '-' : '';
  if (a >= 1_000_000_000) return `${sign}${(a / 1_000_000_000).toFixed(1).replace(/\.0$/, '')}B`;
  if (a >= 1_000_000) return `${sign}${(a / 1_000_000).toFixed(1).replace(/\.0$/, '')}M`;
  if (a >= 1_000) return `${sign}${Math.round(a / 1_000)}k`;
  return `${sign}${a}`;
};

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

async function apiRequest(route, { method = 'GET', body = null } = {}) {
  const headers = { Accept: 'application/json' };
  let fetchBody;
  if (body !== null) {
    headers['Content-Type'] = 'application/json';
    fetchBody = JSON.stringify(body);
  }
  const res = await fetch(`api.php?route=${encodeURIComponent(route)}`, {
    method,
    headers,
    body: fetchBody,
    cache: 'no-store',
  });
  const data = await res.json().catch(() => null);
  if (!res.ok) throw new Error(data?.error || `HTTP ${res.status}`);
  return data;
}

function render() {
  const d = state.data;
  if (!d) return;

  els.kpiNetWorth.textContent = formatSigned(d.net_worth);
  els.kpiNetWorth.classList.toggle('text-in', d.net_worth >= 0);
  els.kpiNetWorth.classList.toggle('text-out', d.net_worth < 0);

  els.kpiTotalAssets.textContent = formatVnd(d.total_assets);
  els.kpiTotalLiabilities.textContent = formatVnd(d.total_liabilities);
  els.kpiLiabMeta.textContent = `Sổ nợ ${formatVnd(d.payable_total)} · Trả sau ${formatVnd(d.paylater_total)}`;
  els.kpiTpbank.textContent = formatVnd(d.tpbank_balance);
  els.kpiManualUpdated.textContent = d.manual_updated_at
    ? `MB cập nhật: ${String(d.manual_updated_at).slice(0, 16)}`
    : 'MBBank: chưa nhập tay';

  els.mbBalanceInput.value = d.mb_anchor_balance ? String(d.mb_anchor_balance) : '';
  if (els.mbAnchorAtInput) {
    if (d.mb_anchor_at) {
      els.mbAnchorAtInput.value = String(d.mb_anchor_at).replace(' ', 'T').slice(0, 16);
    } else {
      const now = new Date();
      const pad = (n) => String(n).padStart(2, '0');
      els.mbAnchorAtInput.value = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}T${pad(now.getHours())}:${pad(now.getMinutes())}`;
    }
  }
  if (els.mbLiveFormulaBox) {
    if (d.mb_anchor_at) {
      const deltaStr = formatSigned(d.mb_delta_since_anchor || 0);
      els.mbLiveFormulaBox.textContent =
        `MBBank Realtime: Mốc ${formatVnd(d.mb_anchor_balance)} (${String(d.mb_anchor_at).slice(0, 16)}) ` +
        `+ Biến động ${deltaStr} (${d.mb_tx_count_since_anchor || 0} GD SePay) = ${formatVnd(d.mb_balance)}`;
      els.mbLiveFormulaBox.classList.remove('hidden');
    } else {
      els.mbLiveFormulaBox.classList.add('hidden');
    }
  }
  els.cashBalanceInput.value = d.cash_balance ? String(d.cash_balance) : '';

  const rows = [
    { label: `MBBank Realtime (${d.mb_tx_count_since_anchor || 0} GD sau mốc)`, val: d.mb_balance, sign: '+', cls: 'text-in' },
    { label: 'Tiền mặt / Ví khác (nhập tay)', val: d.cash_balance, sign: '+', cls: 'text-in' },
    { label: 'Quỹ tiết kiệm TPBank (SePay)', val: d.tpbank_balance, sign: '+', cls: 'text-in' },
    { label: 'Người khác nợ tôi (Phải thu)', val: d.receivable_total, sign: '+', cls: 'text-in' },
    { label: 'Tôi nợ người khác (Phải trả)', val: d.payable_total, sign: '-', cls: 'text-out' },
    { label: 'Dư nợ Trả sau (BNPL)', val: d.paylater_total, sign: '-', cls: 'text-out' },
  ];
  els.nwBreakdownList.replaceChildren();
  for (const r of rows) {
    const item = createEl('div', 'rule-item');
    item.append(
      createEl('span', '', r.label),
      createEl('strong', `font-metric ${r.cls}`, `${r.sign}${formatVnd(r.val)}`),
    );
    els.nwBreakdownList.appendChild(item);
  }

  renderChart(d.snapshots || []);
  renderSnapshots(d.snapshots || []);
}

function renderChart(snaps) {
  els.nwChartBox.replaceChildren();
  if (!snaps.length) {
    els.nwChartBox.appendChild(
      createEl('p', 'section-subtitle', 'Chưa có snapshot nào. Hãy bấm "Lưu Snapshot tháng này" để bắt đầu vẽ biểu đồ tăng trưởng.'),
    );
    return;
  }

  const width = 560;
  const height = 210;
  const padX = 42;
  const padTop = 26;
  const padBottom = 30;
  const chartW = width - padX * 2;
  const chartH = height - padTop - padBottom;

  const vals = snaps.map((s) => Number(s.net_worth) || 0);
  const minVal = Math.min(0, ...vals);
  const maxVal = Math.max(1, ...vals);
  const span = Math.max(1, maxVal - minVal);

  const svgNS = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(svgNS, 'svg');
  svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
  svg.setAttribute('class', 'trend-svg');

  const pts = snaps.map((s, idx) => {
    const x = snaps.length === 1 ? width / 2 : padX + (idx / (snaps.length - 1)) * chartW;
    const y = padTop + chartH - (((Number(s.net_worth) || 0) - minVal) / span) * chartH;
    return { x, y, s };
  });

  if (pts.length > 1) {
    const poly = document.createElementNS(svgNS, 'polyline');
    poly.setAttribute('fill', 'none');
    poly.setAttribute('stroke', '#e11d48');
    poly.setAttribute('stroke-width', '2.5');
    poly.setAttribute('points', pts.map((p) => `${p.x},${p.y}`).join(' '));
    svg.appendChild(poly);
  }

  for (const p of pts) {
    const c = document.createElementNS(svgNS, 'circle');
    c.setAttribute('cx', String(p.x));
    c.setAttribute('cy', String(p.y));
    c.setAttribute('r', '4.5');
    c.setAttribute('fill', '#e11d48');
    svg.appendChild(c);

    const valTxt = document.createElementNS(svgNS, 'text');
    valTxt.setAttribute('x', String(p.x));
    valTxt.setAttribute('y', String(Math.max(12, p.y - 10)));
    valTxt.setAttribute('text-anchor', 'middle');
    valTxt.setAttribute('fill', '#be123c');
    valTxt.setAttribute('font-size', '10');
    valTxt.textContent = formatCompact(p.s.net_worth);
    svg.appendChild(valTxt);

    const mTxt = document.createElementNS(svgNS, 'text');
    mTxt.setAttribute('x', String(p.x));
    mTxt.setAttribute('y', String(height - 8));
    mTxt.setAttribute('text-anchor', 'middle');
    mTxt.setAttribute('fill', '#64748b');
    mTxt.setAttribute('font-size', '11');
    mTxt.textContent = `${p.s.snapshot_month.slice(5)}/${p.s.snapshot_month.slice(2, 4)}`;
    svg.appendChild(mTxt);
  }

  els.nwChartBox.appendChild(svg);
}

function renderSnapshots(snaps) {
  els.nwSnapCount.textContent = `${snaps.length} tháng`;
  els.nwSnapshotsList.replaceChildren();
  if (!snaps.length) {
    els.nwSnapshotsList.appendChild(createEl('p', 'section-subtitle', 'Chưa có mốc snapshot nào được lưu.'));
    return;
  }

  for (const s of [...snaps].reverse()) {
    const row = createEl('div', 'rule-item');
    const info = createEl('div', 'rule-info');
    info.appendChild(createEl('strong', 'font-metric', `Tháng ${s.snapshot_month}`));
    info.appendChild(
      createEl('p', 'rule-reason font-metric', `MB ${formatVnd(s.mb_balance)} · TPB ${formatVnd(s.tpbank_balance)} · Nợ/Trả sau -${formatVnd(s.payable_total + s.paylater_total)}`),
    );
    row.append(
      info,
      createEl('strong', `font-metric ${s.net_worth >= 0 ? 'text-in' : 'text-out'}`, formatSigned(s.net_worth)),
    );
    els.nwSnapshotsList.appendChild(row);
  }
}

async function loadAll() {
  els.globalErrorBanner.classList.add('hidden');
  try {
    state.data = await apiRequest('/networth');
    render();
  } catch (err) {
    els.globalErrorText.textContent = err.message;
    els.globalErrorBanner.classList.remove('hidden');
  }
}

function bindEvents() {
  const nowYm = new Date().toISOString().slice(0, 7);
  els.exportMonthInput.value = nowYm;

  els.retryLoadBtn.addEventListener('click', () => loadAll());

  els.manualBalanceForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    els.saveBalancesBtn.disabled = true;
    try {
      state.data = await apiRequest('/networth/balances', {
        method: 'POST',
        body: {
          mb_balance: els.mbBalanceInput.value.replace(/[^\d]/g, '') || '0',
          mb_anchor_at: els.mbAnchorAtInput ? els.mbAnchorAtInput.value : '',
          cash_balance: els.cashBalanceInput.value.replace(/[^\d]/g, '') || '0',
        },
      });
      render();
      const totalTx = Number(state.data?.mb_recalculated_tx_count || 0);
      showToast(
        totalTx > 0
          ? `Đã lưu mốc & cập nhật số dư cuối cho ${totalTx} giao dịch MBBank!`
          : 'Đã cập nhật số dư MBBank & Tiền mặt!',
      );
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      els.saveBalancesBtn.disabled = false;
    }
  });

  els.saveSnapshotBtn.addEventListener('click', async () => {
    els.saveSnapshotBtn.disabled = true;
    try {
      state.data = await apiRequest('/networth/snapshot', {
        method: 'POST',
        body: { snapshot_month: nowYm },
      });
      render();
      showToast(`Đã lưu snapshot Tài sản ròng tháng ${nowYm}!`);
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      els.saveSnapshotBtn.disabled = false;
    }
  });

  els.exportCsvBtn.addEventListener('click', () => {
    const ym = els.exportMonthInput.value || nowYm;
    window.location.href = `api.php?route=/export/csv&month=${encodeURIComponent(ym)}`;
  });
}

bindEvents();
loadAll();
