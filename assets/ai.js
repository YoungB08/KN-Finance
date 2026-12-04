const now = new Date();
const state = {
  year: now.getFullYear(),
  month: now.getMonth() + 1,
  configured: false,
  model: 'claude-sonnet-5-5',
  messages: [],
  isAnalyzing: false,
  isChatting: false,
};

const els = {
  prevMonthBtn: document.getElementById('aiPrevMonthBtn'),
  nextMonthBtn: document.getElementById('aiNextMonthBtn'),
  todayBtn: document.getElementById('aiTodayBtn'),
  currentMonthLabel: document.getElementById('aiCurrentMonthLabel'),
  modelBadge: document.getElementById('aiModelBadge'),
  configNotice: document.getElementById('aiConfigNotice'),

  globalErrorBanner: document.getElementById('globalErrorBanner'),
  globalErrorTitle: document.getElementById('globalErrorTitle'),
  globalErrorText: document.getElementById('globalErrorText'),
  retryLoadBtn: document.getElementById('retryLoadBtn'),

  kpiIn: document.getElementById('aiKpiIn'),
  kpiInMeta: document.getElementById('aiKpiInMeta'),
  kpiOut: document.getElementById('aiKpiOut'),
  kpiOutMeta: document.getElementById('aiKpiOutMeta'),
  kpiNet: document.getElementById('aiKpiNet'),
  kpiUnannotatedMeta: document.getElementById('aiKpiUnannotatedMeta'),
  kpiDebtNet: document.getElementById('aiKpiDebtNet'),
  kpiDebtMeta: document.getElementById('aiKpiDebtMeta'),

  runAnalyzeBtn: document.getElementById('runAnalyzeBtn'),
  analyzeMeta: document.getElementById('aiAnalyzeMeta'),
  analysisBody: document.getElementById('aiAnalysisBody'),

  clearChatBtn: document.getElementById('clearChatBtn'),
  quickPromptBtns: Array.from(document.querySelectorAll('[data-prompt]')),
  chatThread: document.getElementById('aiChatThread'),
  chatForm: document.getElementById('aiChatForm'),
  chatInput: document.getElementById('aiChatInput'),
  sendBtn: document.getElementById('aiSendBtn'),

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

function pad2(n) {
  return String(n).padStart(2, '0');
}

function currentMonthKey() {
  return `${state.year}-${pad2(state.month)}`;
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
  const headers = { Accept: 'application/json' };
  let fetchBody;
  if (body !== null) {
    headers['Content-Type'] = 'application/json';
    fetchBody = JSON.stringify(body);
  }

  const res = await fetch(apiUrl(route, params), {
    method: method.toUpperCase(),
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

/**
 * Safely render simple markdown (headings, bullet lists, bold **text**) using DOM nodes (no innerHTML).
 */
function appendInlineFormatted(parent, text) {
  const parts = String(text || '').split(/(\*\*[^*]+\*\*)/g);
  for (const part of parts) {
    if (part.startsWith('**') && part.endsWith('**') && part.length > 4) {
      parent.appendChild(createEl('strong', '', part.slice(2, -2)));
    } else if (part) {
      parent.appendChild(document.createTextNode(part));
    }
  }
}

function renderFormattedText(container, markdownText) {
  container.replaceChildren();
  const lines = String(markdownText || '').split(/\r?\n/);
  let currentList = null;

  const flushList = () => {
    if (currentList) {
      container.appendChild(currentList);
      currentList = null;
    }
  };

  for (const rawLine of lines) {
    const line = rawLine.trim();
    if (!line) {
      flushList();
      continue;
    }

    const headingMatch = line.match(/^#{1,4}\s+(.+)$/);
    if (headingMatch) {
      flushList();
      const h = createEl('h3', 'ai-md-heading');
      appendInlineFormatted(h, headingMatch[1]);
      container.appendChild(h);
      continue;
    }

    const bulletMatch = line.match(/^(?:[-*•]|\d+[.)])\s+(.+)$/);
    if (bulletMatch) {
      if (!currentList) {
        currentList = createEl('ul', 'ai-md-list');
      }
      const li = createEl('li');
      appendInlineFormatted(li, bulletMatch[1]);
      currentList.appendChild(li);
      continue;
    }

    flushList();
    const p = createEl('p', 'ai-md-p');
    appendInlineFormatted(p, line);
    container.appendChild(p);
  }

  flushList();
}

function updateMonthHeader() {
  els.currentMonthLabel.textContent = `Tháng ${pad2(state.month)} / ${state.year}`;
}

async function loadStatus() {
  updateMonthHeader();
  hideGlobalError();

  try {
    const data = await apiRequest('/ai/status', {
      params: { month: currentMonthKey() },
    });

    state.configured = Boolean(data.configured);
    state.model = data.model || 'claude-sonnet-5-5';

    if (state.configured) {
      els.modelBadge.textContent = `${state.model} · SẴN SÀNG`;
      els.modelBadge.className = 'badge-status badge-in font-metric';
      els.configNotice.classList.add('hidden');
    } else {
      els.modelBadge.textContent = 'THIẾU AI_API_KEY';
      els.modelBadge.className = 'badge-status badge-out font-metric';
      els.configNotice.classList.remove('hidden');
    }

    const t = data.totals || {};
    els.kpiIn.textContent = formatVnd(t.total_in || 0);
    els.kpiInMeta.textContent = `${t.count_in || 0} giao dịch`;

    els.kpiOut.textContent = formatVnd(t.total_out || 0);
    els.kpiOutMeta.textContent = `${t.count_out || 0} giao dịch`;

    const net = Number(t.net) || 0;
    els.kpiNet.textContent = formatSignedVnd(net);
    els.kpiNet.classList.remove('text-in', 'text-out');
    if (net > 0) els.kpiNet.classList.add('text-in');
    else if (net < 0) els.kpiNet.classList.add('text-out');
    els.kpiUnannotatedMeta.textContent = `${t.unannotated_count || 0} GD chưa gắn lý do`;

    const ds = data.debt_summary || {};
    const debtNet = Number(ds.net_balance) || 0;
    els.kpiDebtNet.textContent = formatSignedVnd(debtNet);
    els.kpiDebtNet.classList.remove('text-in', 'text-out');
    if (debtNet > 0) els.kpiDebtNet.classList.add('text-in');
    else if (debtNet < 0) els.kpiDebtNet.classList.add('text-out');
    els.kpiDebtMeta.textContent = `Thu ${formatVnd(ds.receivable_remaining || 0)} · Trả ${formatVnd(ds.payable_remaining || 0)}`;
  } catch (err) {
    showGlobalError('Không thể tải tổng quan tài chính', err.message);
  }
}

async function runAnalysis() {
  if (state.isAnalyzing) return;
  state.isAnalyzing = true;
  els.runAnalyzeBtn.disabled = true;
  els.runAnalyzeBtn.setAttribute('aria-busy', 'true');
  els.runAnalyzeBtn.textContent = 'Đang phân tích...';

  els.analysisBody.replaceChildren();
  for (let i = 0; i < 4; i += 1) {
    const sk = createEl('div', 'skeleton ai-skeleton-line');
    els.analysisBody.appendChild(sk);
  }

  try {
    const data = await apiRequest('/ai/analyze', {
      method: 'POST',
      body: { month: currentMonthKey() },
    });

    const wrap = createEl('div', 'ai-md-content');
    renderFormattedText(wrap, data.analysis || '');
    els.analysisBody.replaceChildren(wrap);
    els.analyzeMeta.textContent = `Model ${data.model || state.model} · Cập nhật lúc ${data.generated_at || '--'}`;
    showToast('Đã hoàn tất phân tích tài chính!');
  } catch (err) {
    const errBox = createEl('div', 'form-error', err.message);
    els.analysisBody.replaceChildren(errBox);
    showToast(err.message, 'error');
  } finally {
    state.isAnalyzing = false;
    els.runAnalyzeBtn.disabled = false;
    els.runAnalyzeBtn.removeAttribute('aria-busy');
    els.runAnalyzeBtn.textContent = 'Phân tích tháng này';
  }
}

function renderChatThread() {
  els.chatThread.replaceChildren();

  if (!state.messages.length) {
    const empty = createEl('div', 'empty-state ai-chat-empty');
    empty.appendChild(createEl('h3', '', 'Bắt đầu trò chuyện với Trợ lý Tài chính'));
    empty.appendChild(
      createEl(
        'p',
        '',
        'Chọn 1 câu hỏi gợi ý bên trên hoặc nhập câu hỏi bất kỳ về chi tiêu, tiết kiệm hay sổ nợ của bạn.'
      )
    );
    els.chatThread.appendChild(empty);
    return;
  }

  for (const msg of state.messages) {
    const bubble = createEl('div', `ai-bubble ${msg.role === 'user' ? 'is-user' : 'is-assistant'}`);
    const roleTag = createEl('span', 'ai-bubble-role font-metric', msg.role === 'user' ? 'BẠN' : 'AI ADVISOR');
    const body = createEl('div', 'ai-bubble-body');
    if (msg.role === 'assistant') {
      renderFormattedText(body, msg.content);
    } else {
      body.textContent = msg.content;
    }
    bubble.append(roleTag, body);
    els.chatThread.appendChild(bubble);
  }

  if (state.isChatting) {
    const typing = createEl('div', 'ai-bubble is-assistant is-loading');
    typing.appendChild(createEl('span', 'ai-bubble-role font-metric', 'AI ADVISOR'));
    typing.appendChild(createEl('p', 'ai-md-p', 'Đang suy nghĩ dựa trên số liệu của bạn...'));
    els.chatThread.appendChild(typing);
  }

  els.chatThread.scrollTop = els.chatThread.scrollHeight;
}

async function sendChatMessage(rawText) {
  const text = String(rawText || '').trim();
  if (!text || state.isChatting) return;

  state.messages.push({ role: 'user', content: text });
  els.chatInput.value = '';
  state.isChatting = true;
  els.sendBtn.disabled = true;
  els.sendBtn.setAttribute('aria-busy', 'true');
  renderChatThread();

  try {
    const data = await apiRequest('/ai/chat', {
      method: 'POST',
      body: {
        month: currentMonthKey(),
        messages: state.messages.slice(-10),
      },
    });

    state.messages.push({
      role: 'assistant',
      content: data.reply || 'Không có phản hồi.',
    });
  } catch (err) {
    state.messages.push({
      role: 'assistant',
      content: `⚠️ Lỗi: ${err.message}`,
    });
    showToast(err.message, 'error');
  } finally {
    state.isChatting = false;
    els.sendBtn.disabled = false;
    els.sendBtn.removeAttribute('aria-busy');
    renderChatThread();
    els.chatInput.focus();
  }
}

function shiftMonth(delta) {
  let m = state.month + delta;
  let y = state.year;
  if (m < 1) {
    m = 12;
    y -= 1;
  } else if (m > 12) {
    m = 1;
    y += 1;
  }
  state.year = y;
  state.month = m;
  loadStatus();
}

function bindEvents() {
  els.prevMonthBtn.addEventListener('click', () => shiftMonth(-1));
  els.nextMonthBtn.addEventListener('click', () => shiftMonth(1));
  els.todayBtn.addEventListener('click', () => {
    const d = new Date();
    state.year = d.getFullYear();
    state.month = d.getMonth() + 1;
    loadStatus();
  });

  els.retryLoadBtn.addEventListener('click', () => loadStatus());
  els.runAnalyzeBtn.addEventListener('click', () => runAnalysis());

  els.clearChatBtn.addEventListener('click', () => {
    state.messages = [];
    renderChatThread();
  });

  for (const btn of els.quickPromptBtns) {
    btn.addEventListener('click', () => {
      const prompt = btn.dataset.prompt || '';
      if (prompt) sendChatMessage(prompt);
    });
  }

  els.chatForm.addEventListener('submit', (e) => {
    e.preventDefault();
    sendChatMessage(els.chatInput.value);
  });
}

bindEvents();
renderChatThread();
loadStatus();
