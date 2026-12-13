<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/config.php';
$pageConfig = loadAppConfig(__DIR__);
$onesignalAppId = (string) ($pageConfig['onesignal_app_id'] ?? '');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
?>
<!DOCTYPE html>
<html lang="vi" data-theme="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
    <meta name="color-scheme" content="light" />
    <meta name="theme-color" content="#f7f7f9" />
    <meta name="apple-mobile-web-app-capable" content="yes" />
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />
    <meta name="apple-mobile-web-app-title" content="KN Finance" />
    <title>KN Finance — Nhật ký chi tiêu &amp; Dòng tiền SePay</title>
    <link rel="icon" href="favicon.ico" sizes="any" />
    <link rel="icon" type="image/png" sizes="32x32" href="assets/icons/favicon-32x32.png" />
    <link rel="icon" type="image/png" sizes="16x16" href="assets/icons/favicon-16x16.png" />
    <link rel="apple-touch-icon" sizes="180x180" href="assets/icons/apple-touch-icon.png" />
    <link rel="manifest" href="manifest.webmanifest" />
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link
      href="https://fonts.googleapis.com/css2?family=Azeret+Mono:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap"
      rel="stylesheet"
    />
    <link rel="stylesheet" href="assets/styles.css?v=<?php echo (int) @filemtime(__DIR__ . '/assets/styles.css'); ?>" />
<?php if ($onesignalAppId !== ''): ?>
    <script>
      window.__knfOneSignalState = { instance: null, error: '', scriptFailed: false };
      window.OneSignalDeferred = window.OneSignalDeferred || [];
      window.OneSignalDeferred.push(async function (OneSignal) {
        try {
          const isLocal = window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
          await OneSignal.init({
            appId: <?php echo json_encode($onesignalAppId, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>,
            allowLocalhostAsSecureOrigin: isLocal,
          });
          window.__knfOneSignalState.instance = OneSignal;
          window.dispatchEvent(new CustomEvent('knf:onesignal-ready'));
        } catch (err) {
          window.__knfOneSignalState.error = (err && err.message) ? String(err.message) : String(err || 'Init failed');
          window.dispatchEvent(new CustomEvent('knf:onesignal-error'));
        }
      });
    </script>
    <script
      src="https://cdn.onesignal.com/sdks/web/v16/OneSignalSDK.page.js"
      defer
      onerror="window.__knfOneSignalState.scriptFailed = true; window.__knfOneSignalState.error = 'Không tải được OneSignal SDK (kiểm tra AdBlock hoặc kết nối mạng).';"
    ></script>
<?php endif; ?>
  </head>
  <body class="app-backdrop">
    <div class="app-shell">
      <!-- Top Header -->
      <header class="top-bar glass-panel" aria-label="Điều hướng chính">
        <div class="brand-group">
          <div class="brand-mark">
            <img
              src="assets/icons/logo-knf.png"
              alt="KN Finance"
              class="brand-logo-img"
              width="44"
              height="44"
            />
          </div>
          <div>
            <h1 class="brand-title">KN Finance</h1>
            <p class="brand-sub">Ghi log chi tiêu &amp; dòng tiền SePay</p>
          </div>
        </div>

        <div class="header-controls">
          <div class="month-switcher" role="group" aria-label="Chọn tháng">
            <button type="button" id="prevMonthBtn" class="btn-icon" aria-label="Tháng trước">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
            </button>
            <span id="currentMonthLabel" class="month-label font-metric">Tháng -- / ----</span>
            <button type="button" id="nextMonthBtn" class="btn-icon" aria-label="Tháng sau">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg>
            </button>
            <button type="button" id="todayBtn" class="btn-ghost btn-sm">Hôm nay</button>
          </div>

          <div class="header-actions">
            <label class="sr-only" for="bankFilterSelect">Lọc tài khoản ngân hàng</label>
            <select id="bankFilterSelect" class="select-glass" aria-label="Lọc theo tài khoản ngân hàng">
              <option value="">Tất cả tài khoản</option>
            </select>

            <button type="button" id="openSyncBtn" class="btn-glass">
              <svg id="syncBtnIcon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8" />
                <path d="M3 3v5h5" />
                <path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16" />
                <path d="M16 16h5v5" />
              </svg>
              <span id="syncBtnLabel">Đồng bộ SePay</span>
              <span id="sepayStatusDot" class="status-dot" title="Trạng thái cấu hình SePay"></span>
            </button>

            <button type="button" id="notifyToggleBtn" class="btn-glass" title="Bật thông báo nhắc phân loại giao dịch trên iPhone">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9" />
                <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0" />
              </svg>
              <span id="notifyBtnLabel">Nhắc nhở</span>
            </button>

            <button type="button" id="openRulesBtn" class="btn-glass" title="Quản lý quy tắc tự động phân loại giao dịch SePay">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M12 3l1.9 5.8L20 11l-6.1 2.2L12 19l-1.9-5.8L4 11l6.1-2.2L12 3z" />
              </svg>
              <span>Quy tắc</span>
            </button>

            <a href="budgets.php" class="btn-glass btn-link-reset" title="Ngân sách tháng, Hóa đơn &amp; Biểu đồ">
              <span>Ngân sách</span>
            </a>

            <a href="savings.php" class="btn-glass btn-link-reset" title="Quỹ Tiết Kiệm TPBank &amp; Hũ mục tiêu">
              <span>Tiết kiệm</span>
            </a>

            <a href="paylater.php" class="btn-glass btn-link-reset" title="Quản lý Trả sau bằng AI đọc ảnh">
              <span>Trả sau</span>
            </a>

            <a href="networth.php" class="btn-glass btn-link-reset" title="Tài sản ròng (Net Worth) &amp; Sao lưu dữ liệu">
              <span>Tài sản</span>
            </a>

            <a href="debts.php" class="btn-glass btn-link-reset" title="Mở trang Sổ ghi nợ">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20" />
                <path d="M8 7h6" />
                <path d="M8 11h8" />
              </svg>
              <span>Sổ nợ</span>
            </a>

            <a href="ai.php" class="btn-glass btn-link-reset" title="Mở Trợ lý AI tư vấn tài chính">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z" />
                <path d="M19 3v4M21 5h-4" />
              </svg>
              <span>Trợ lý AI</span>
            </a>

            <button type="button" id="openAddBtn" class="btn-candy">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M12 5v14M5 12h14" />
              </svg>
              <span>Ghi chi tiêu</span>
            </button>
          </div>
        </div>
      </header>

      <!-- Global Error Banner -->
      <section id="globalErrorBanner" class="error-banner glass-panel hidden" role="alert">
        <div class="error-banner-body">
          <strong id="globalErrorTitle">Không thể tải dữ liệu</strong>
          <p id="globalErrorText"></p>
        </div>
        <button type="button" id="retryLoadBtn" class="btn-glass btn-sm">Thử lại</button>
      </section>

      <!-- KPI Summary Grid -->
      <section class="kpi-grid" aria-label="Tổng quan dòng tiền tháng">
        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Tổng tiền vào</span>
            <span class="badge-status badge-in">VÀO</span>
          </div>
          <p id="kpiInValue" class="kpi-value font-metric text-in">0 ₫</p>
          <p id="kpiInMeta" class="kpi-meta font-metric">0 giao dịch</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Tổng tiền ra</span>
            <span class="badge-status badge-out">RA</span>
          </div>
          <p id="kpiOutValue" class="kpi-value font-metric text-out">0 ₫</p>
          <p id="kpiOutMeta" class="kpi-meta font-metric">0 giao dịch</p>
        </article>

        <article class="kpi-card glass-panel-candy">
          <div class="kpi-head">
            <span class="kpi-label">Dòng tiền ròng (Net)</span>
            <span class="badge-status badge-candy">THÁNG</span>
          </div>
          <p id="kpiNetValue" class="kpi-value font-metric">0 ₫</p>
          <p id="kpiNetMeta" class="kpi-meta">Chênh lệch thu - chi</p>
        </article>

        <article class="kpi-card glass-panel kpi-interactive" id="kpiUnannotatedCard" role="button" tabindex="0" aria-label="Lọc các giao dịch chưa gắn lý do chi tiêu">
          <div class="kpi-head">
            <span class="kpi-label">Chưa gắn lý do</span>
            <span class="badge-status badge-warn">CẦN GHI</span>
          </div>
          <p id="kpiUnannotatedValue" class="kpi-value font-metric text-warn">0</p>
          <p id="kpiUnannotatedMeta" class="kpi-meta">Bấm để lọc nhanh giao dịch SePay</p>
        </article>
      </section>

      <!-- Main Workspace -->
      <main class="workspace-grid">
        <!-- Left: Cashflow Calendar -->
        <section class="calendar-section glass-panel" aria-labelledby="calendarHeading">
          <div class="section-header">
            <div>
              <h2 id="calendarHeading" class="section-title">Lịch dòng tiền vào / ra</h2>
              <p id="syncMetaSubtitle" class="section-subtitle">Tự động đồng bộ SePay mỗi khi tải trang</p>
            </div>
            <div class="calendar-legend" aria-label="Chú thích màu">
              <span class="legend-item"><i class="dot dot-in"></i>Vào</span>
              <span class="legend-item"><i class="dot dot-out"></i>Ra</span>
              <span class="legend-item"><i class="dot dot-warn"></i>Thiếu lý do</span>
            </div>
          </div>

          <div class="calendar-weekdays" aria-hidden="true">
            <span>T2</span>
            <span>T3</span>
            <span>T4</span>
            <span>T5</span>
            <span>T6</span>
            <span>T7</span>
            <span>CN</span>
          </div>

          <div id="calendarGrid" class="calendar-grid" role="grid" aria-label="Lịch biến động số dư theo ngày">
            <!-- Rendered by assets/app.js -->
          </div>
        </section>

        <!-- Right: Daily Ledger & Reasons -->
        <aside class="ledger-section glass-panel" aria-labelledby="ledgerHeading">
          <div class="ledger-header">
            <div>
              <h2 id="ledgerHeading" class="section-title">Nhật ký chi tiêu</h2>
              <p id="selectedScopeLabel" class="section-subtitle font-metric">Đang tải...</p>
            </div>
            <button type="button" id="toggleScopeBtn" class="btn-ghost btn-sm">Xem cả tháng</button>
          </div>

          <!-- Selected Scope Mini Totals -->
          <div class="scope-summary">
            <div class="scope-pill">
              <span class="scope-pill-label">Vào</span>
              <strong id="scopeIn" class="font-metric text-in">+0 ₫</strong>
            </div>
            <div class="scope-pill">
              <span class="scope-pill-label">Ra</span>
              <strong id="scopeOut" class="font-metric text-out">-0 ₫</strong>
            </div>
            <div class="scope-pill">
              <span class="scope-pill-label">Ròng</span>
              <strong id="scopeNet" class="font-metric">0 ₫</strong>
            </div>
          </div>

          <!-- Search & Filter Bar -->
          <div class="ledger-filters">
            <div class="search-box">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="11" cy="11" r="8" />
                <path d="m21 21-4.3-4.3" />
              </svg>
              <label class="sr-only" for="searchInput">Tìm theo lý do chi tiêu hoặc nội dung chuyển khoản</label>
              <input
                type="search"
                id="searchInput"
                class="input-search"
                placeholder="Tìm lý do chi tiêu, nội dung CK (nd)..."
                autocomplete="off"
              />
            </div>

            <div class="filter-chips" role="group" aria-label="Bộ lọc giao dịch">
              <button type="button" class="chip active" data-filter="all">Tất cả</button>
              <button type="button" class="chip" data-filter="out">Tiền ra</button>
              <button type="button" class="chip" data-filter="in">Tiền vào</button>
              <button type="button" class="chip" data-filter="unannotated">Chưa có lý do</button>
              <button type="button" id="aiSuggestBtn" class="chip" title="Nhờ AI gợi ý lý do &amp; danh mục cho các GD chưa gắn lý do">✨ AI gợi ý</button>
            </div>
          </div>

          <!-- Transactions List -->
          <div id="transactionList" class="tx-list" aria-live="polite">
            <!-- Rendered by assets/app.js -->
          </div>

          <!-- Category Spending Breakdown -->
          <div class="breakdown-box">
            <div class="breakdown-head">
              <h3 class="breakdown-title">Phân bổ tiền ra trong tháng</h3>
              <span id="breakdownCount" class="font-metric breakdown-count">0 nhóm</span>
            </div>
            <div id="categoryBreakdown" class="breakdown-list">
              <!-- Rendered by assets/app.js -->
            </div>
          </div>
        </aside>
      </main>
    </div>

    <!-- Modal: Add / Edit Transaction & Spending Reason -->
    <dialog id="txDialog" class="glass-dialog" aria-labelledby="txDialogTitle">
      <form id="txForm" method="dialog" class="dialog-inner" novalidate>
        <div class="dialog-header">
          <div>
            <h2 id="txDialogTitle" class="dialog-title">Ghi nhận chi tiêu</h2>
            <p id="txDialogSubtitle" class="dialog-subtitle">Lưu giao dịch kèm lý do chi tiêu rõ ràng</p>
          </div>
          <button type="button" id="closeTxDialogBtn" class="btn-icon" aria-label="Đóng hộp thoại">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>

        <input type="hidden" id="txIdInput" />
        <input type="hidden" id="txSourceInput" value="manual" />

        <!-- Locked Bank Info Banner (shown only when editing a SePay transaction) -->
        <div id="sepayReadonlyCard" class="sepay-readonly-card hidden">
          <div class="sepay-readonly-top">
            <span class="badge-status badge-candy">SEPAY BANK RECORD</span>
            <span id="sepayReadonlyAmount" class="font-metric sepay-readonly-amount"></span>
          </div>
          <p id="sepayReadonlyMeta" class="sepay-readonly-meta font-metric"></p>
          <div class="sepay-memo-box">
            <span class="sepay-memo-label">Nội dung biến động số dư (ND):</span>
            <p id="sepayReadonlyContent" class="font-metric sepay-memo-text"></p>
          </div>
        </div>

        <!-- Manual-only fields -->
        <div id="manualFieldsGroup" class="form-stack">
          <div class="segmented-control" role="radiogroup" aria-label="Loại dòng tiền">
            <button type="button" class="seg-btn active" data-type="out" aria-pressed="true">
              Tiền ra (Chi tiêu)
            </button>
            <button type="button" class="seg-btn" data-type="in" aria-pressed="false">
              Tiền vào (Thu nhập)
            </button>
          </div>
          <input type="hidden" id="txTypeInput" value="out" />

          <div class="form-row-2">
            <div class="field">
              <label for="txAmountInput" class="field-label">Số tiền (VNĐ) *</label>
              <input
                type="text"
                inputmode="numeric"
                id="txAmountInput"
                class="input-glass font-metric"
                placeholder="VD: 85000"
                required
              />
              <div class="quick-amounts" aria-label="Chọn nhanh số tiền">
                <button type="button" class="mini-chip" data-amount="50000">50k</button>
                <button type="button" class="mini-chip" data-amount="100000">100k</button>
                <button type="button" class="mini-chip" data-amount="200000">200k</button>
                <button type="button" class="mini-chip" data-amount="500000">500k</button>
                <button type="button" class="mini-chip" data-amount="1000000">1M</button>
              </div>
            </div>

            <div class="field">
              <label for="txDateInput" class="field-label">Thời gian giao dịch *</label>
              <input
                type="datetime-local"
                id="txDateInput"
                class="input-glass font-metric"
                required
              />
            </div>
          </div>

          <div class="form-row-2">
            <div class="field">
              <label for="txBankInput" class="field-label">Nguồn tiền / Ví</label>
              <input
                type="text"
                id="txBankInput"
                class="input-glass"
                placeholder="Tiền mặt, MoMo, MBBank..."
                value="Tiền mặt"
              />
            </div>

            <div class="field">
              <label for="txContentInput" class="field-label">Nội dung chuyển khoản (ND)</label>
              <input
                type="text"
                id="txContentInput"
                class="input-glass font-metric"
                placeholder="Tùy chọn..."
              />
            </div>
          </div>
        </div>

        <!-- Always editable personal annotation fields -->
        <div class="form-stack">
          <div class="field">
            <label for="txReasonInput" class="field-label">Lý do chi tiêu / Nguồn thu *</label>
            <input
              type="text"
              id="txReasonInput"
              class="input-glass"
              placeholder="VD: Ăn trưa cùng team, Tiền điện tháng 12, Lương tháng..."
              maxlength="240"
              required
            />
          </div>

          <div class="form-row-2">
            <div class="field">
              <label for="txCategorySelect" class="field-label">Danh mục</label>
              <select id="txCategorySelect" class="select-glass full-width"></select>
            </div>

            <div class="field">
              <label for="txTagsInput" class="field-label">Thẻ #tag sự kiện (tùy chọn)</label>
              <input
                type="text"
                id="txTagsInput"
                class="input-glass font-metric"
                placeholder="VD: #du-lich #cong-tac"
                maxlength="160"
              />
            </div>
          </div>

          <div class="field">
            <label for="txNoteInput" class="field-label">Ghi chú thêm</label>
            <textarea
              id="txNoteInput"
              class="input-glass textarea-glass"
              rows="2"
              maxlength="500"
              placeholder="Chi tiết hóa đơn, người đi cùng hoặc nhắc nhở..."
            ></textarea>
          </div>

          <label class="checkbox-glass-row" for="txExcludeStatsInput">
            <input type="checkbox" id="txExcludeStatsInput" />
            <span>
              <strong>Không tính vào tổng thu / chi tháng</strong>
              <small>Dùng cho chuyển khoản nội bộ (VD: sang TK tiết kiệm TPBank) hoặc chi hộ / hoàn tiền.</small>
            </span>
          </label>

          <!-- Optional: Link this saved transaction as a debt payment -->
          <div id="linkDebtBox" class="link-debt-box hidden">
            <div class="link-debt-head">
              <span class="field-label">Gắn giao dịch này vào Sổ nợ</span>
              <span class="section-subtitle">Tự động ghi nhận đợt trả nợ</span>
            </div>
            <div class="link-debt-controls">
              <select id="linkDebtSelect" class="select-glass">
                <option value="">-- Chọn khoản nợ đang mở --</option>
              </select>
              <button type="button" id="linkDebtBtn" class="btn-glass btn-sm">Gắn trả nợ</button>
            </div>
          </div>
        </div>

        <p id="txFormError" class="form-error hidden" role="alert"></p>

        <div class="dialog-footer">
          <button type="button" id="deleteTxBtn" class="btn-danger-ghost hidden">Xóa giao dịch</button>
          <div class="dialog-footer-right">
            <button type="button" id="cancelTxBtn" class="btn-ghost">Hủy</button>
            <button type="submit" id="saveTxBtn" class="btn-candy">Lưu giao dịch</button>
          </div>
        </div>
      </form>
    </dialog>

    <!-- Modal: SePay API v2 Sync -->
    <dialog id="syncDialog" class="glass-dialog" aria-labelledby="syncDialogTitle">
      <form id="syncForm" method="dialog" class="dialog-inner" novalidate>
        <div class="dialog-header">
          <div>
            <h2 id="syncDialogTitle" class="dialog-title">Đồng bộ biến động số dư SePay</h2>
            <p class="dialog-subtitle">Tự động kéo khi tải lại trang, hoặc đồng bộ thủ công theo khoảng ngày</p>
          </div>
          <button type="button" id="closeSyncDialogBtn" class="btn-icon" aria-label="Đóng hộp thoại đồng bộ">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>

        <div id="sepayConfigNotice" class="config-notice hidden">
          <strong>Chưa cấu hình SEPAY_API_KEY trên cPanel</strong>
          <p>
            Hãy tạo file <code>.env</code> từ <code>.env.example</code> ngay trong thư mục ứng dụng trên cPanel, lấy API Token tại
            <strong>my.sepay.vn → Cấu hình Công ty → API Access → + Thêm API</strong> rồi điền vào <code>SEPAY_API_KEY</code>.
          </p>
        </div>

        <div class="sync-status-strip">
          <div>
            <span class="sync-strip-label">Môi trường API</span>
            <strong id="syncEnvBadge" class="font-metric">PRODUCTION</strong>
          </div>
          <div>
            <span class="sync-strip-label">Lần đồng bộ gần nhất</span>
            <strong id="syncLastAt" class="font-metric">Chưa đồng bộ</strong>
          </div>
        </div>

        <div class="form-stack">
          <div class="field">
            <span class="field-label">Khoảng thời gian đồng bộ</span>
            <div class="filter-chips" role="group" aria-label="Chọn nhanh khoảng ngày đồng bộ">
              <button type="button" class="chip active" data-sync-preset="month">Tháng đang xem</button>
              <button type="button" class="chip" data-sync-preset="7d">7 ngày gần nhất</button>
              <button type="button" class="chip" data-sync-preset="30d">30 ngày gần nhất</button>
            </div>
          </div>

          <div class="form-row-2">
            <div class="field">
              <label for="syncFromInput" class="field-label">Từ ngày</label>
              <input type="date" id="syncFromInput" class="input-glass font-metric" required />
            </div>
            <div class="field">
              <label for="syncToInput" class="field-label">Đến ngày</label>
              <input type="date" id="syncToInput" class="input-glass font-metric" required />
            </div>
          </div>

          <div class="form-row-2">
            <div class="field">
              <label for="syncBankSelect" class="field-label">Tài khoản ngân hàng</label>
              <select id="syncBankSelect" class="select-glass full-width">
                <option value="">Tất cả tài khoản liên kết</option>
              </select>
            </div>

            <div class="field">
              <label for="syncTypeSelect" class="field-label">Chiều giao dịch</label>
              <select id="syncTypeSelect" class="select-glass full-width">
                <option value="">Cả tiền vào &amp; tiền ra</option>
                <option value="out">Chỉ tiền ra (chi tiêu)</option>
                <option value="in">Chỉ tiền vào (thu nhập)</option>
              </select>
            </div>
          </div>
        </div>

        <div id="syncResultBox" class="sync-result-box hidden" aria-live="polite"></div>
        <p id="syncFormError" class="form-error hidden" role="alert"></p>

        <div class="dialog-footer">
          <div class="header-actions">
            <button type="button" id="refreshAccountsBtn" class="btn-ghost btn-sm">Tải lại danh sách TK</button>
            <button type="button" id="dedupeSepayBtn" class="btn-ghost btn-sm" title="Quét và xóa các giao dịch SePay bị lặp (giữ lại bản đã gắn lý do)">Dọn GD trùng</button>
            <a href="notify-test.php" class="btn-ghost btn-sm btn-link-reset">Trang Test TB →</a>
          </div>
          <div class="dialog-footer-right">
            <button type="button" id="cancelSyncBtn" class="btn-ghost">Đóng</button>
            <button type="submit" id="runSyncBtn" class="btn-candy">Bắt đầu đồng bộ</button>
          </div>
        </div>
      </form>
    </dialog>

    <!-- Modal: Auto-categorization Rules -->
    <dialog id="rulesDialog" class="glass-dialog" aria-labelledby="rulesDialogTitle">
      <div class="dialog-inner">
        <div class="dialog-header">
          <div>
            <h2 id="rulesDialogTitle" class="dialog-title">Quy tắc tự động phân loại</h2>
            <p class="dialog-subtitle">Tự động gắn danh mục, lý do hoặc loại khỏi thu/chi khi đồng bộ SePay</p>
          </div>
          <button type="button" id="closeRulesDialogBtn" class="btn-icon" aria-label="Đóng hộp thoại quy tắc">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>

        <form id="ruleForm" class="form-stack" novalidate>
          <div class="form-row-2">
            <div class="field">
              <label for="ruleKeywordInput" class="field-label">Từ khóa trong nội dung CK (ngăn bằng |) *</label>
              <input
                type="text"
                id="ruleKeywordInput"
                class="input-glass font-metric"
                placeholder="VD: GRAB|XANHSM hoặc TPBANK"
                maxlength="160"
                required
              />
            </div>

            <div class="field">
              <label for="ruleTypeSelect" class="field-label">Áp dụng cho chiều</label>
              <select id="ruleTypeSelect" class="select-glass full-width">
                <option value="all">Cả tiền vào &amp; tiền ra</option>
                <option value="out">Chỉ tiền ra</option>
                <option value="in">Chỉ tiền vào</option>
              </select>
            </div>
          </div>

          <div class="form-row-2">
            <div class="field">
              <label for="ruleCategorySelect" class="field-label">Gắn vào danh mục</label>
              <select id="ruleCategorySelect" class="select-glass full-width"></select>
            </div>

            <div class="field">
              <label for="ruleReasonInput" class="field-label">Lý do tự điền (tùy chọn)</label>
              <input
                type="text"
                id="ruleReasonInput"
                class="input-glass"
                placeholder="VD: Đặt xe công nghệ, Chuyển quỹ TPBank..."
                maxlength="240"
              />
            </div>
          </div>

          <label class="checkbox-glass-row" for="ruleExcludeInput">
            <input type="checkbox" id="ruleExcludeInput" />
            <span>
              <strong>Tự động đánh dấu "Không tính vào tổng thu/chi"</strong>
              <small>Rất tiện cho giao dịch chuyển tiền sang TK tiết kiệm TPBank.</small>
            </span>
          </label>

          <p id="ruleFormError" class="form-error hidden" role="alert"></p>

          <div class="rules-form-actions">
            <button type="submit" id="saveRuleBtn" class="btn-candy btn-sm">+ Thêm quy tắc</button>
            <button type="button" id="applyRulesBtn" class="btn-glass btn-sm">Áp dụng cho GD chưa gắn lý do</button>
          </div>
        </form>

        <div class="debt-history-block">
          <div class="breakdown-head">
            <h3 class="breakdown-title">Danh sách quy tắc</h3>
            <span id="rulesCountBadge" class="font-metric breakdown-count">0 quy tắc</span>
          </div>
          <div id="rulesList" class="rules-list" aria-live="polite"></div>
        </div>

        <div class="debt-history-block">
          <div class="breakdown-head">
            <h3 class="breakdown-title">Danh mục tùy biến</h3>
            <span class="section-subtitle">Thêm danh mục riêng ngoài 13 danh mục mặc định</span>
          </div>
          <div class="link-debt-controls">
            <input type="text" id="customCategoryInput" class="input-glass" placeholder="VD: Thú cưng, Quà tặng, Từ thiện..." maxlength="60" />
            <button type="button" id="addCustomCategoryBtn" class="btn-glass btn-sm">+ Thêm danh mục</button>
          </div>
        </div>

        <div class="dialog-footer">
          <div class="dialog-footer-right">
            <button type="button" id="closeRulesFooterBtn" class="btn-ghost">Đóng</button>
          </div>
        </div>
      </div>
    </dialog>

    <!-- Toast Container -->
    <div id="toastRegion" class="toast-region" aria-live="polite" aria-atomic="true"></div>

    <script defer src="assets/shell.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/shell.js'); ?>"></script>
    <script type="module" src="assets/app.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/app.js'); ?>"></script>
  </body>
</html>
