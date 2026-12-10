const state = {
  statusFilter: 'open',
  items: [],
  summary: { open_plans: 0, total_remaining: 0, due_this_month: 0, overdue_count: 0, due_soon_count: 0 },
  selectedImageDataUrl: '',
};

const els = {
  globalErrorBanner: document.getElementById('globalErrorBanner'),
  globalErrorText: document.getElementById('globalErrorText'),
  retryLoadBtn: document.getElementById('retryLoadBtn'),

  kpiPlRemaining: document.getElementById('kpiPlRemaining'),
  kpiPlOpenPlans: document.getElementById('kpiPlOpenPlans'),
  kpiPlThisMonth: document.getElementById('kpiPlThisMonth'),
  kpiPlDueSoon: document.getElementById('kpiPlDueSoon'),
  kpiPlOverdue: document.getElementById('kpiPlOverdue'),

  manualNewPlanBtn: document.getElementById('manualNewPlanBtn'),
  plImageInput: document.getElementById('plImageInput'),
  plImagePreview: document.getElementById('plImagePreview'),
  plHintInput: document.getElementById('plHintInput'),
  plParseBtn: document.getElementById('plParseBtn'),
  plParseError: document.getElementById('plParseError'),

  plPlanForm: document.getElementById('plPlanForm'),
  plConfidenceBadge: document.getElementById('plConfidenceBadge'),
  plRawJsonInput: document.getElementById('plRawJsonInput'),
  plProviderInput: document.getElementById('plProviderInput'),
  plPurchaseDateInput: document.getElementById('plPurchaseDateInput'),
  plTitleInput: document.getElementById('plTitleInput'),
  plTotalAmountInput: document.getElementById('plTotalAmountInput'),
  plFeeAmountInput: document.getElementById('plFeeAmountInput'),
  addInstallmentRowBtn: document.getElementById('addInstallmentRowBtn'),
  plInstallmentsEditor: document.getElementById('plInstallmentsEditor'),
  plNoteInput: document.getElementById('plNoteInput'),
  plSaveError: document.getElementById('plSaveError'),
  plSaveBtn: document.getElementById('plSaveBtn'),

  statusChips: Array.from(document.querySelectorAll('[data-pl-status]')),
  plPlansList: document.getElementById('plPlansList'),
  toastRegion: document.getElementById('toastRegion'),
};

const vndFmt = new Intl.NumberFormat('vi-VN');
const formatVnd = (n) => `${vndFmt.format(Math.abs(Math.round(Number(n) || 0)))} ₫`;
const todayYmd = () => new Date().toISOString().slice(0, 10);

function createEl(tag, className = '', text = '') {
  const el = document.createElement(tag);
  if (className) el.className = className;
  if (text !== '') el.textContent = text;
  return el;
}

function showToast(msg, variant = 'success') {
  const t = createEl('div', `toast ${variant}`, msg);
  els.toastRegion.appendChild(t);
  setTimeout(() => t.remove(), 4200);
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

/**
 * Compress uploaded image client-side via Canvas to max 1400px JPEG for fast upload & lower AI token usage.
 */
function compressImageFile(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onerror = () => reject(new Error('Không đọc được file ảnh.'));
    reader.onload = () => {
      const img = new Image();
      img.onerror = () => reject(new Error('File không phải ảnh hợp lệ.'));
      img.onload = () => {
        const maxDim = 1400;
        let { width, height } = img;
        if (width > maxDim || height > maxDim) {
          const ratio = Math.min(maxDim / width, maxDim / height);
          width = Math.round(width * ratio);
          height = Math.round(height * ratio);
        }
        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        const ctx = canvas.getContext('2d');
        ctx.drawImage(img, 0, 0, width, height);
        resolve(canvas.toDataURL('image/jpeg', 0.85));
      };
      img.src = String(reader.result);
    };
    reader.readAsDataURL(file);
  });
}

function addInstallmentEditorRow(inst = {}) {
  const idx = els.plInstallmentsEditor.children.length + 1;
  const row = createEl('div', 'installment-edit-row');

  const dueInput = document.createElement('input');
  dueInput.type = 'date';
  dueInput.className = 'input-glass font-metric';
  dueInput.value = inst.due_date || todayYmd();
  dueInput.required = true;
  dueInput.dataset.field = 'due_date';

  const amtInput = document.createElement('input');
  amtInput.type = 'text';
  amtInput.inputMode = 'numeric';
  amtInput.className = 'input-glass font-metric';
  amtInput.placeholder = 'Số tiền kỳ (VNĐ)';
  amtInput.value = inst.amount ? String(inst.amount) : '';
  amtInput.required = true;
  amtInput.dataset.field = 'amount';

  const statusSel = document.createElement('select');
  statusSel.className = 'select-glass';
  statusSel.dataset.field = 'status';
  statusSel.innerHTML = '<option value="pending">Chưa trả</option><option value="paid">Đã trả</option>';
  statusSel.value = inst.status === 'paid' ? 'paid' : 'pending';

  const rmBtn = createEl('button', 'btn-danger-ghost btn-sm', '×');
  rmBtn.type = 'button';
  rmBtn.title = 'Xóa kỳ này';
  rmBtn.addEventListener('click', () => {
    if (els.plInstallmentsEditor.children.length > 1) {
      row.remove();
    }
  });

  row.append(
    createEl('span', 'font-metric inst-period-lbl', `Kỳ ${inst.period_no || idx}`),
    dueInput,
    amtInput,
    statusSel,
    rmBtn,
  );
  els.plInstallmentsEditor.appendChild(row);
}

function fillPreviewForm(parsed, rawJson = '', badgeText = 'AI JSON') {
  els.plSaveError.classList.add('hidden');
  els.plPlanForm.classList.remove('hidden');
  els.plConfidenceBadge.textContent = badgeText;
  els.plRawJsonInput.value = rawJson;
  els.plProviderInput.value = parsed.provider || 'SPayLater';
  els.plPurchaseDateInput.value = parsed.purchase_date || todayYmd();
  els.plTitleInput.value = parsed.title || '';
  els.plTotalAmountInput.value = parsed.total_amount ? String(parsed.total_amount) : '';
  els.plFeeAmountInput.value = String(parsed.fee_amount || 0);
  els.plNoteInput.value = parsed.notes || '';

  els.plInstallmentsEditor.replaceChildren();
  const insts = Array.isArray(parsed.installments) && parsed.installments.length
    ? parsed.installments
    : [{ period_no: 1, due_date: todayYmd(), amount: parsed.total_amount || '', status: 'pending' }];
  for (const inst of insts) {
    addInstallmentEditorRow(inst);
  }
}

function renderSummary() {
  const s = state.summary;
  els.kpiPlRemaining.textContent = formatVnd(s.total_remaining);
  els.kpiPlOpenPlans.textContent = `${s.open_plans} khoản đang mở`;
  els.kpiPlThisMonth.textContent = formatVnd(s.due_this_month);
  els.kpiPlDueSoon.textContent = String(s.due_soon_count);
  els.kpiPlOverdue.textContent = String(s.overdue_count);
}

function renderPlans() {
  els.plPlansList.replaceChildren();
  if (!state.items.length) {
    const empty = createEl('div', 'empty-state');
    empty.appendChild(createEl('h3', '', 'Chưa có khoản trả sau nào'));
    empty.appendChild(createEl('p', '', 'Upload ảnh hóa đơn trả sau ở cột bên trái để AI tự động trích xuất vào DB.'));
    els.plPlansList.appendChild(empty);
    return;
  }

  for (const plan of state.items) {
    const isSettled = plan.status === 'settled' || plan.remaining_amount <= 0;
    const card = createEl('article', `debt-card${isSettled ? ' is-settled' : ''}`);

    const top = createEl('div', 'debt-card-top');
    const idWrap = createEl('div', 'debt-identity');
    idWrap.appendChild(createEl('span', 'badge-status badge-candy', plan.provider));
    idWrap.appendChild(createEl('span', `badge-status ${isSettled ? 'badge-in' : 'badge-warn'}`, isSettled ? 'ĐÃ XONG' : `${plan.paid_count}/${plan.installments_count} KỲ`));
    idWrap.appendChild(createEl('strong', 'debt-person', plan.title));
    top.append(idWrap, createEl('span', 'debt-date font-metric', plan.purchase_date));

    const mid = createEl('div', 'debt-card-mid');
    const desc = createEl('div', 'debt-desc');
    const feeTxt = plan.fee_amount > 0 ? ` · Phí/lãi: ${formatVnd(plan.fee_amount)}` : '';
    desc.appendChild(createEl('p', 'debt-reason font-metric', `Tổng: ${formatVnd(plan.total_amount)}${feeTxt}`));
    if (plan.note) desc.appendChild(createEl('p', 'debt-note', plan.note));
    const amounts = createEl('div', 'debt-amounts');
    amounts.append(
      createEl('span', 'debt-amount-label', isSettled ? 'Đã thanh toán đủ' : 'Còn lại'),
      createEl('strong', `debt-amount-remaining font-metric ${isSettled ? 'text-in' : 'text-out'}`, isSettled ? formatVnd(plan.total_amount) : formatVnd(plan.remaining_amount)),
    );
    mid.append(desc, amounts);

    const instList = createEl('div', 'rules-list');
    for (const inst of plan.installments || []) {
      const iRow = createEl('div', `rule-item${inst.status === 'paid' ? ' is-inactive' : ''}`);
      const iInfo = createEl('div', 'rule-info');
      const iHead = createEl('div', 'rule-head');
      iHead.appendChild(createEl('strong', 'font-metric', `Kỳ ${inst.period_no} · ${formatVnd(inst.amount)}`));
      iHead.appendChild(createEl('span', 'badge-status badge-neutral font-metric', `Hạn ${inst.due_date}`));
      if (inst.status === 'paid') {
        iHead.appendChild(createEl('span', 'badge-status badge-in', 'ĐÃ TRẢ'));
      } else if (inst.due_state === 'overdue') {
        iHead.appendChild(createEl('span', 'badge-status badge-out', `QUÁ HẠN ${Math.abs(inst.days_until_due || 0)} NGÀY`));
      } else if (inst.due_state === 'due_soon') {
        iHead.appendChild(createEl('span', 'badge-status badge-warn', inst.days_until_due === 0 ? 'HÔM NAY' : `CÒN ${inst.days_until_due} NGÀY`));
      }
      iInfo.appendChild(iHead);

      const toggleBtn = createEl(
        'button',
        inst.status === 'paid' ? 'btn-ghost btn-sm' : 'btn-candy btn-sm',
        inst.status === 'paid' ? 'Mở lại' : 'Đã trả',
      );
      toggleBtn.type = 'button';
      toggleBtn.addEventListener('click', async () => {
        toggleBtn.disabled = true;
        try {
          await apiRequest(`/paylater/installments/${inst.id}/status`, {
            method: 'POST',
            body: { status: inst.status === 'paid' ? 'pending' : 'paid' },
          });
          showToast(inst.status === 'paid' ? 'Đã chuyển kỳ về chưa trả.' : `Đã đánh dấu trả Kỳ ${inst.period_no}.`);
          await loadPlans();
        } catch (err) {
          showToast(err.message, 'error');
        } finally {
          toggleBtn.disabled = false;
        }
      });

      iRow.append(iInfo, toggleBtn);
      instList.appendChild(iRow);
    }

    const actions = createEl('div', 'debt-card-actions');
    const delBtn = createEl('button', 'btn-danger-ghost btn-sm', 'Xóa khoản trả sau');
    delBtn.type = 'button';
    delBtn.addEventListener('click', async () => {
      if (!window.confirm(`Xóa khoản trả sau "${plan.title}"?`)) return;
      try {
        await apiRequest(`/paylater/plans/${plan.id}`, { method: 'DELETE' });
        showToast('Đã xóa khoản trả sau.');
        await loadPlans();
      } catch (err) {
        showToast(err.message, 'error');
      }
    });
    actions.appendChild(delBtn);

    card.append(top, mid, instList, actions);
    els.plPlansList.appendChild(card);
  }
}

async function loadPlans() {
  els.globalErrorBanner.classList.add('hidden');
  try {
    const res = await apiRequest('/paylater/plans', { params: { status: state.statusFilter } });
    state.items = res.items || [];
    state.summary = res.summary || state.summary;
    renderSummary();
    renderPlans();
  } catch (err) {
    els.globalErrorText.textContent = err.message;
    els.globalErrorBanner.classList.remove('hidden');
  }
}

function bindEvents() {
  els.retryLoadBtn.addEventListener('click', () => loadPlans());

  for (const chip of els.statusChips) {
    chip.addEventListener('click', () => {
      state.statusFilter = chip.dataset.plStatus ?? '';
      for (const c of els.statusChips) c.classList.toggle('active', c === chip);
      loadPlans();
    });
  }

  els.manualNewPlanBtn.addEventListener('click', () => {
    fillPreviewForm({ provider: 'SPayLater', purchase_date: todayYmd(), title: '', total_amount: 0, fee_amount: 0, installments: [] }, '', 'NHẬP TAY');
  });

  els.plImageInput.addEventListener('change', async () => {
    els.plParseError.classList.add('hidden');
    const file = els.plImageInput.files?.[0];
    if (!file) return;
    try {
      const dataUrl = await compressImageFile(file);
      state.selectedImageDataUrl = dataUrl;
      els.plImagePreview.src = dataUrl;
      els.plImagePreview.classList.remove('hidden');
      els.plParseBtn.disabled = false;
    } catch (err) {
      els.plParseError.textContent = err.message;
      els.plParseError.classList.remove('hidden');
    }
  });

  els.plParseBtn.addEventListener('click', async () => {
    if (!state.selectedImageDataUrl) return;
    els.plParseError.classList.add('hidden');
    els.plParseBtn.disabled = true;
    els.plParseBtn.textContent = 'AI đang đọc ảnh...';
    try {
      const res = await apiRequest('/paylater/parse-image', {
        method: 'POST',
        body: {
          image_data_url: state.selectedImageDataUrl,
          hint: els.plHintInput.value.trim(),
        },
      });
      const confPct = Math.round((Number(res.parsed?.confidence) || 0.8) * 100);
      fillPreviewForm(res.parsed, res.raw_json || '', `AI ${confPct}% · ${res.model || ''}`);
      showToast('AI đã trích xuất xong JSON chuẩn! Hãy kiểm tra lại rồi bấm Lưu vào DB.');
    } catch (err) {
      els.plParseError.textContent = err.message;
      els.plParseError.classList.remove('hidden');
    } finally {
      els.plParseBtn.disabled = false;
      els.plParseBtn.textContent = 'AI phân tích ảnh';
    }
  });

  els.addInstallmentRowBtn.addEventListener('click', () => addInstallmentEditorRow());

  els.plPlanForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    els.plSaveError.classList.add('hidden');

    const installments = [];
    let pNo = 1;
    for (const row of Array.from(els.plInstallmentsEditor.children)) {
      const due = row.querySelector('[data-field="due_date"]')?.value || '';
      const amt = Number.parseInt((row.querySelector('[data-field="amount"]')?.value || '').replace(/[^\d]/g, ''), 10);
      const st = row.querySelector('[data-field="status"]')?.value || 'pending';
      if (!due || !Number.isSafeInteger(amt) || amt <= 0) {
        els.plSaveError.textContent = `Kỳ #${pNo} chưa có ngày đến hạn hoặc số tiền hợp lệ.`;
        els.plSaveError.classList.remove('hidden');
        return;
      }
      installments.push({ period_no: pNo, due_date: due, amount: amt, status: st });
      pNo++;
    }

    const total = Number.parseInt(els.plTotalAmountInput.value.replace(/[^\d]/g, ''), 10);
    const fee = Number.parseInt((els.plFeeAmountInput.value || '0').replace(/[^\d]/g, ''), 10) || 0;
    if (!els.plTitleInput.value.trim() || !Number.isSafeInteger(total) || total <= 0) {
      els.plSaveError.textContent = 'Vui lòng nhập tên đơn hàng và tổng số tiền hợp lệ.';
      els.plSaveError.classList.remove('hidden');
      return;
    }

    els.plSaveBtn.disabled = true;
    try {
      await apiRequest('/paylater/plans', {
        method: 'POST',
        body: {
          provider: els.plProviderInput.value.trim() || 'Khác',
          title: els.plTitleInput.value.trim(),
          total_amount: total,
          fee_amount: fee,
          purchase_date: els.plPurchaseDateInput.value || todayYmd(),
          installments,
          raw_ai_json: els.plRawJsonInput.value,
          note: els.plNoteInput.value.trim(),
        },
      });
      els.plPlanForm.classList.add('hidden');
      els.plImagePreview.classList.add('hidden');
      els.plImageInput.value = '';
      state.selectedImageDataUrl = '';
      els.plParseBtn.disabled = true;
      showToast('Đã lưu khoản trả sau vào cơ sở dữ liệu!');
      await loadPlans();
    } catch (err) {
      els.plSaveError.textContent = err.message;
      els.plSaveError.classList.remove('hidden');
    } finally {
      els.plSaveBtn.disabled = false;
    }
  });
}

bindEvents();
loadPlans();
