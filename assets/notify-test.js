const state = {
  info: null,
  oneSignalInstance: null,
};

const els = {
  subscribeDeviceBtn: document.getElementById('subscribeDeviceBtn'),
  diagServerBadge: document.getElementById('diagServerBadge'),
  diagServerValue: document.getElementById('diagServerValue'),
  diagServerMeta: document.getElementById('diagServerMeta'),
  diagDeviceBadge: document.getElementById('diagDeviceBadge'),
  diagDeviceValue: document.getElementById('diagDeviceValue'),
  diagDeviceMeta: document.getElementById('diagDeviceMeta'),
  diagUnannotatedValue: document.getElementById('diagUnannotatedValue'),
  diagUnannotatedMeta: document.getElementById('diagUnannotatedMeta'),
  diagRemindInterval: document.getElementById('diagRemindInterval'),
  diagLastRemind: document.getElementById('diagLastRemind'),

  customPushForm: document.getElementById('customPushForm'),
  customTitleInput: document.getElementById('customTitleInput'),
  customMessageInput: document.getElementById('customMessageInput'),
  customUrlInput: document.getElementById('customUrlInput'),
  customFormError: document.getElementById('customFormError'),
  customFormSuccess: document.getElementById('customFormSuccess'),
  sendCustomBtn: document.getElementById('sendCustomBtn'),
  quickFillChips: Array.from(document.querySelectorAll('[data-fill-msg]')),

  presetBtns: Array.from(document.querySelectorAll('.preset-send-btn')),
  sendAllPresetsBtn: document.getElementById('sendAllPresetsBtn'),

  refreshLogsBtn: document.getElementById('refreshLogsBtn'),
  notifyLogsList: document.getElementById('notifyLogsList'),
  toastRegion: document.getElementById('toastRegion'),
};

function createEl(tag, className = '', text = '') {
  const el = document.createElement(tag);
  if (className) el.className = className;
  if (text !== '') el.textContent = text;
  return el;
}

function showToast(message, variant = 'success') {
  const toast = createEl('div', `toast ${variant}`, message);
  els.toastRegion.appendChild(toast);
  setTimeout(() => toast.remove(), 4500);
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

function isIosDevice() {
  return /iPad|iPhone|iPod/i.test(navigator.userAgent) ||
    (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
}

function isStandalonePwa() {
  return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
}

function getOneSignalState() {
  return window.__knfOneSignalState || { instance: null, error: '', scriptFailed: false };
}

function renderDeviceDiagnostic() {
  const osState = getOneSignalState();
  const isHttps = window.location.protocol === 'https:' || window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
  const iosNeedsPin = isIosDevice() && !isStandalonePwa();

  if (osState.error) {
    els.diagDeviceBadge.textContent = 'LỖI SDK';
    els.diagDeviceBadge.className = 'badge-status badge-out';
    els.diagDeviceValue.textContent = 'Lỗi kết nối';
    els.diagDeviceMeta.textContent = osState.error;
    return;
  }

  if (iosNeedsPin) {
    els.diagDeviceBadge.textContent = 'CHƯA GHIM';
    els.diagDeviceBadge.className = 'badge-status badge-warn';
    els.diagDeviceValue.textContent = 'Safari thường';
    els.diagDeviceMeta.textContent = 'Hãy bấm Chia sẻ → Thêm vào Màn hình chính rồi mở từ icon KNF.';
    return;
  }

  if (!isHttps) {
    els.diagDeviceBadge.textContent = 'CẦN HTTPS';
    els.diagDeviceBadge.className = 'badge-status badge-out';
    els.diagDeviceValue.textContent = 'HTTP thường';
    els.diagDeviceMeta.textContent = 'Bật AutoSSL trên cPanel để iPhone nhận push.';
    return;
  }

  if (!state.oneSignalInstance) {
    els.diagDeviceBadge.textContent = state.info?.onesignal_configured ? 'ĐANG TẢI' : 'CHƯA BẬT';
    els.diagDeviceBadge.className = 'badge-status badge-neutral';
    els.diagDeviceValue.textContent = state.info?.onesignal_configured ? 'Đang khởi tạo...' : 'Chưa có App ID';
    els.diagDeviceMeta.textContent = state.info?.onesignal_configured
      ? 'Đang kết nối OneSignal SDK v16...'
      : 'Điền ONESIGNAL_APP_ID vào .env trước.';
    return;
  }

  const optedIn = Boolean(state.oneSignalInstance.User?.PushSubscription?.optedIn);
  const subId = state.oneSignalInstance.User?.PushSubscription?.id || '';
  if (optedIn) {
    els.diagDeviceBadge.textContent = 'SẴN SÀNG';
    els.diagDeviceBadge.className = 'badge-status badge-in';
    els.diagDeviceValue.textContent = 'Đã đăng ký';
    els.diagDeviceMeta.textContent = subId ? `Subscription: ${subId.slice(0, 12)}...` : 'Thiết bị sẵn sàng nhận push.';
    els.subscribeDeviceBtn.textContent = 'Thiết bị đã bật TB ✓';
  } else {
    els.diagDeviceBadge.textContent = 'CHƯA CHO PHÉP';
    els.diagDeviceBadge.className = 'badge-status badge-warn';
    els.diagDeviceValue.textContent = 'Chưa bật TB';
    els.diagDeviceMeta.textContent = 'Bấm nút "Bật thông báo thiết bị này" ở góc trên.';
    els.subscribeDeviceBtn.textContent = 'Bật thông báo thiết bị này';
  }
}

function renderServerInfoAndLogs(data) {
  state.info = data;

  if (data.onesignal_configured) {
    els.diagServerBadge.textContent = 'ĐÃ CẤU HÌNH';
    els.diagServerBadge.className = 'badge-status badge-in';
    els.diagServerValue.textContent = 'Sẵn sàng';
    els.diagServerMeta.textContent = `App ID: ${String(data.onesignal_app_id || '').slice(0, 13)}...`;
  } else {
    els.diagServerBadge.textContent = 'THIẾU KEY';
    els.diagServerBadge.className = 'badge-status badge-out';
    els.diagServerValue.textContent = 'Chưa cấu hình';
    els.diagServerMeta.textContent = 'Thiếu ONESIGNAL_APP_ID hoặc ONESIGNAL_REST_API_KEY trong .env';
  }

  els.diagUnannotatedValue.textContent = String(data.unannotated_count ?? 0);
  els.diagRemindInterval.textContent = `${data.remind_interval_minutes || 60} phút`;
  els.diagLastRemind.textContent = `Lần nhắc gần nhất: ${data.last_remind_at || 'Chưa gửi'}`;

  if (!els.customUrlInput.value.trim() && data.app_public_url) {
    els.customUrlInput.value = `${data.app_public_url}/?filter=unannotated`;
  }

  renderDeviceDiagnostic();
  renderLogs(data.logs || []);
}

function kindLabel(kind) {
  const map = {
    custom: 'TỰ NHẬP',
    preset_new_tx: 'MẪU GD MỚI',
    preset_hourly_reminder: 'MẪU NHẮC 1H',
    preset_income: 'MẪU TIỀN VÀO',
    preset_expense: 'MẪU TIỀN RA',
    preset_connection_test: 'MẪU PING',
    quick_test: 'TEST NHANH',
    cron_new_tx: 'CRON GD MỚI',
    cron_reminder: 'CRON NHẮC 1H',
    sync_new_tx: 'ĐỒNG BỘ GD MỚI',
    debt_created: 'GHI NỢ MỚI',
  };
  return map[kind] || String(kind || 'PUSH').toUpperCase();
}

function renderLogs(logs) {
  els.notifyLogsList.replaceChildren();

  if (!logs.length) {
    const empty = createEl('div', 'empty-state');
    empty.appendChild(createEl('h3', '', 'Chưa có thông báo nào được gửi'));
    empty.appendChild(createEl('p', '', 'Hãy bấm một mẫu bên trái hoặc nhập nội dung tùy chỉnh để gửi thử ngay.'));
    els.notifyLogsList.appendChild(empty);
    return;
  }

  for (const log of logs) {
    const isOk = log.status === 'sent';
    const card = createEl('article', 'tx-card');

    const top = createEl('div', 'tx-top');
    const titleWrap = createEl('div', 'tx-reason-wrap');
    titleWrap.appendChild(createEl('p', 'tx-reason', log.title || '(Không tiêu đề)'));
    const statusBadge = createEl(
      'span',
      `badge-status ${isOk ? 'badge-in' : 'badge-out'}`,
      isOk ? 'ĐÃ GỬI' : 'LỖI',
    );
    top.append(titleWrap, statusBadge);
    card.appendChild(top);

    card.appendChild(createEl('p', 'tx-note', log.message || ''));

    if (log.error_text) {
      card.appendChild(createEl('p', 'tx-memo font-metric text-out', `Lỗi: ${log.error_text}`));
    } else if (log.target_url) {
      card.appendChild(createEl('p', 'tx-memo font-metric', `URL: ${log.target_url}`));
    }

    const footer = createEl('div', 'tx-footer');
    const tags = createEl('div', 'tx-tags');
    tags.appendChild(createEl('span', 'badge-status badge-neutral', kindLabel(log.kind)));
    if (log.provider_id) {
      tags.appendChild(createEl('span', 'badge-status badge-neutral', `ID: ${log.provider_id.slice(0, 8)}`));
    }
    footer.append(tags, createEl('span', 'tx-time font-metric', log.created_at || ''));
    card.appendChild(footer);

    els.notifyLogsList.appendChild(card);
  }
}

async function loadStatusAndLogs() {
  try {
    const data = await apiRequest('/notifications/logs');
    renderServerInfoAndLogs(data);
  } catch (err) {
    showToast(`Không tải được dữ liệu: ${err.message}`, 'error');
  }
}

async function sendPreset(preset, btn = null) {
  if (btn) btn.disabled = true;
  try {
    const res = await apiRequest('/notifications/send', {
      method: 'POST',
      body: { mode: 'preset', preset },
    });
    showToast(`Đã gửi: "${res.title}"`);
    await loadStatusAndLogs();
    return true;
  } catch (err) {
    showToast(`Gửi thất bại: ${err.message}`, 'error');
    await loadStatusAndLogs();
    return false;
  } finally {
    if (btn) btn.disabled = false;
  }
}

function bindOneSignal(OneSignal) {
  if (!OneSignal) return;
  state.oneSignalInstance = OneSignal;
  renderDeviceDiagnostic();
  OneSignal.User?.PushSubscription?.addEventListener?.('change', () => {
    renderDeviceDiagnostic();
  });
}

function bindEvents() {
  els.refreshLogsBtn.addEventListener('click', () => loadStatusAndLogs());

  for (const chip of els.quickFillChips) {
    chip.addEventListener('click', () => {
      if (chip.dataset.fillTitle) els.customTitleInput.value = chip.dataset.fillTitle;
      if (chip.dataset.fillMsg) els.customMessageInput.value = chip.dataset.fillMsg;
      els.customMessageInput.focus();
    });
  }

  els.customPushForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    els.customFormError.classList.add('hidden');
    els.customFormSuccess.classList.add('hidden');

    const title = els.customTitleInput.value.trim();
    const message = els.customMessageInput.value.trim();
    const url = els.customUrlInput.value.trim();

    if (!title || !message) {
      els.customFormError.textContent = 'Vui lòng nhập đầy đủ tiêu đề và nội dung thông báo.';
      els.customFormError.classList.remove('hidden');
      return;
    }

    els.sendCustomBtn.disabled = true;
    els.sendCustomBtn.textContent = 'Đang gửi...';
    try {
      const res = await apiRequest('/notifications/send', {
        method: 'POST',
        body: { mode: 'custom', title, message, url },
      });
      els.customFormSuccess.textContent = `Đã gửi thành công!${res.provider_id ? ` (ID: ${res.provider_id})` : ''}`;
      els.customFormSuccess.classList.remove('hidden');
      showToast('Đã gửi thông báo tự nhập thành công!');
      await loadStatusAndLogs();
    } catch (err) {
      els.customFormError.textContent = err.message;
      els.customFormError.classList.remove('hidden');
      await loadStatusAndLogs();
    } finally {
      els.sendCustomBtn.disabled = false;
      els.sendCustomBtn.textContent = 'Gửi thông báo ngay';
    }
  });

  for (const btn of els.presetBtns) {
    btn.addEventListener('click', () => sendPreset(btn.dataset.preset, btn));
  }

  els.sendAllPresetsBtn.addEventListener('click', async () => {
    const presets = ['new_tx', 'hourly_reminder', 'income', 'expense', 'connection_test'];
    if (!window.confirm('Gửi lần lượt cả 5 mẫu thông báo test về thiết bị đã đăng ký?')) return;

    els.sendAllPresetsBtn.disabled = true;
    els.sendAllPresetsBtn.textContent = 'Đang gửi 5 mẫu...';
    let okCount = 0;
    try {
      for (const preset of presets) {
        const ok = await sendPreset(preset);
        if (ok) okCount += 1;
        await new Promise((r) => setTimeout(r, 1100));
      }
      showToast(`Hoàn tất gửi hàng loạt: ${okCount}/${presets.length} mẫu thành công.`);
    } finally {
      els.sendAllPresetsBtn.disabled = false;
      els.sendAllPresetsBtn.textContent = 'Gửi lần lượt cả 5 mẫu';
    }
  });

  els.subscribeDeviceBtn.addEventListener('click', async () => {
    const osState = getOneSignalState();
    if (osState.error) {
      showToast(`Lỗi OneSignal: ${osState.error}`, 'error');
      return;
    }
    if (isIosDevice() && !isStandalonePwa()) {
      showToast('Trên iPhone, hãy bấm Chia sẻ → Thêm vào Màn hình chính rồi mở từ icon KNF.', 'error');
      return;
    }
    if (!state.oneSignalInstance && osState.instance) {
      bindOneSignal(osState.instance);
    }
    if (!state.oneSignalInstance) {
      showToast('OneSignal chưa sẵn sàng. Kiểm tra cấu hình Site URL, OneSignalSDKWorker.js hoặc AdBlock.', 'error');
      return;
    }

    try {
      await state.oneSignalInstance.Notifications.requestPermission();
      renderDeviceDiagnostic();
      if (state.oneSignalInstance.User?.PushSubscription?.optedIn) {
        showToast('Đã bật thông báo trên thiết bị này!');
      } else {
        showToast('Bạn chưa cấp quyền thông báo cho ứng dụng.', 'error');
      }
    } catch (err) {
      showToast(`Không thể bật thông báo: ${err?.message || 'Lỗi trình duyệt'}`, 'error');
    }
  });
}

async function init() {
  bindEvents();

  const osState = getOneSignalState();
  if (osState.instance) {
    bindOneSignal(osState.instance);
  } else {
    window.addEventListener('knf:onesignal-ready', () => bindOneSignal(getOneSignalState().instance), { once: true });
    window.addEventListener('knf:onesignal-error', () => renderDeviceDiagnostic(), { once: true });
  }

  await loadStatusAndLogs();
}

init();
