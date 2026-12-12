<?php
declare(strict_types=1);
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
    <title>KN Finance — Sổ Ghi Nợ</title>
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
  </head>
  <body class="app-backdrop">
    <div class="app-shell">
      <!-- Top Bar -->
      <header class="top-bar glass-panel" aria-label="Điều hướng sổ ghi nợ">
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
            <h1 class="brand-title">Sổ Ghi Nợ</h1>
            <p class="brand-sub">Theo dõi cho vay, đi vay &amp; trả từng phần độc lập với SePay</p>
          </div>
        </div>

        <div class="header-actions">
          <a href="index.php" class="btn-glass btn-link-reset">← Về Lịch chi tiêu</a>
          <button type="button" id="openAddDebtBtn" class="btn-candy">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M12 5v14M5 12h14" />
            </svg>
            <span>Ghi nợ mới</span>
          </button>
        </div>
      </header>

      <!-- Global Error Banner -->
      <section id="globalErrorBanner" class="error-banner glass-panel hidden" role="alert">
        <div class="error-banner-body">
          <strong id="globalErrorTitle">Không thể tải sổ nợ</strong>
          <p id="globalErrorText"></p>
        </div>
        <button type="button" id="retryLoadBtn" class="btn-glass btn-sm">Thử lại</button>
      </section>

      <!-- KPI Summary Grid -->
      <section class="kpi-grid" aria-label="Tổng quan công nợ">
        <article class="kpi-card glass-panel kpi-interactive" id="kpiReceivableCard" role="button" tabindex="0" aria-label="Lọc các khoản người khác nợ tôi">
          <div class="kpi-head">
            <span class="kpi-label">Người khác nợ tôi</span>
            <span class="badge-status badge-in">PHẢI THU</span>
          </div>
          <p id="kpiReceivableValue" class="kpi-value font-metric text-in">0 ₫</p>
          <p id="kpiReceivableMeta" class="kpi-meta font-metric">0 khoản đang mở</p>
        </article>

        <article class="kpi-card glass-panel kpi-interactive" id="kpiPayableCard" role="button" tabindex="0" aria-label="Lọc các khoản tôi nợ người khác">
          <div class="kpi-head">
            <span class="kpi-label">Tôi nợ người khác</span>
            <span class="badge-status badge-out">PHẢI TRẢ</span>
          </div>
          <p id="kpiPayableValue" class="kpi-value font-metric text-out">0 ₫</p>
          <p id="kpiPayableMeta" class="kpi-meta font-metric">0 khoản đang mở</p>
        </article>

        <article class="kpi-card glass-panel-candy">
          <div class="kpi-head">
            <span class="kpi-label">Công nợ ròng (Net)</span>
            <span class="badge-status badge-candy">CHÊNH LỆCH</span>
          </div>
          <p id="kpiNetValue" class="kpi-value font-metric">0 ₫</p>
          <p id="kpiNetMeta" class="kpi-meta">Phải thu trừ phải trả còn lại</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Trạng thái sổ nợ</span>
            <span class="badge-status badge-warn">ĐANG MỞ</span>
          </div>
          <p id="kpiOpenCountValue" class="kpi-value font-metric text-warn">0</p>
          <p id="kpiSettledMeta" class="kpi-meta font-metric">0 khoản đã tất toán</p>
        </article>
      </section>

      <!-- Filter & Search Toolbar -->
      <section class="debt-toolbar glass-panel" aria-label="Bộ lọc và tìm kiếm sổ nợ">
        <div class="debt-toolbar-top">
          <div class="search-box debt-search-box">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <circle cx="11" cy="11" r="8" />
              <path d="m21 21-4.3-4.3" />
            </svg>
            <label class="sr-only" for="debtSearchInput">Tìm theo tên người, lý do hoặc ghi chú</label>
            <input
              type="search"
              id="debtSearchInput"
              class="input-search"
              placeholder="Tìm tên người, lý do, ghi chú..."
              autocomplete="off"
            />
          </div>

          <div class="debt-filter-groups">
            <div class="filter-chips" role="group" aria-label="Lọc theo chiều nợ">
              <button type="button" class="chip active" data-direction="">Tất cả chiều</button>
              <button type="button" class="chip" data-direction="receivable">Người khác nợ tôi</button>
              <button type="button" class="chip" data-direction="payable">Tôi nợ người khác</button>
            </div>

            <div class="filter-chips" role="group" aria-label="Lọc theo trạng thái">
              <button type="button" class="chip active" data-status="open">Đang nợ</button>
              <button type="button" class="chip" data-status="settled">Đã tất toán</button>
              <button type="button" class="chip" data-status="">Tất cả</button>
            </div>
          </div>
        </div>
      </section>

      <!-- Debts List -->
      <main class="debt-list-panel glass-panel" aria-labelledby="debtListHeading">
        <div class="section-header">
          <div>
            <h2 id="debtListHeading" class="section-title">Danh sách khoản nợ</h2>
            <p id="debtListSubtitle" class="section-subtitle font-metric">Đang tải dữ liệu...</p>
          </div>
          <span id="debtCountBadge" class="badge-status badge-neutral font-metric">0 khoản</span>
        </div>

        <div id="debtList" class="debt-list" aria-live="polite">
          <!-- Rendered by assets/debts.js -->
        </div>
      </main>
    </div>

    <!-- Modal 1: Add / Edit Debt -->
    <dialog id="debtDialog" class="glass-dialog" aria-labelledby="debtDialogTitle">
      <form id="debtForm" method="dialog" class="dialog-inner" novalidate>
        <div class="dialog-header">
          <div>
            <h2 id="debtDialogTitle" class="dialog-title">Ghi khoản nợ mới</h2>
            <p id="debtDialogSubtitle" class="dialog-subtitle">Lưu thông tin cho vay hoặc đi vay độc lập với nhật ký ngân hàng</p>
          </div>
          <button type="button" id="closeDebtDialogBtn" class="btn-icon" aria-label="Đóng hộp thoại">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>

        <input type="hidden" id="debtIdInput" />

        <div class="form-stack">
          <div class="segmented-control" role="radiogroup" aria-label="Chiều công nợ">
            <button type="button" class="seg-btn active" data-debt-dir="receivable" aria-pressed="true">
              Người khác nợ tôi (Phải thu)
            </button>
            <button type="button" class="seg-btn" data-debt-dir="payable" aria-pressed="false">
              Tôi nợ người khác (Phải trả)
            </button>
          </div>
          <input type="hidden" id="debtDirectionInput" value="receivable" />

          <div class="form-row-2">
            <div class="field">
              <label for="debtPersonInput" class="field-label">Tên người liên quan *</label>
              <input
                type="text"
                id="debtPersonInput"
                class="input-glass"
                placeholder="VD: Minh Anh, Quốc Bảo..."
                maxlength="120"
                required
              />
            </div>

            <div class="field">
              <label for="debtDateInput" class="field-label">Thời gian ghi nợ *</label>
              <input
                type="datetime-local"
                id="debtDateInput"
                class="input-glass font-metric"
                required
              />
            </div>
          </div>

          <div class="field">
            <label for="debtAmountInput" class="field-label">Số tiền gốc (VNĐ) *</label>
            <input
              type="text"
              inputmode="numeric"
              id="debtAmountInput"
              class="input-glass font-metric"
              placeholder="VD: 500000"
              required
            />
            <div class="quick-amounts" aria-label="Chọn nhanh số tiền">
              <button type="button" class="mini-chip" data-debt-amount="50000">50k</button>
              <button type="button" class="mini-chip" data-debt-amount="100000">100k</button>
              <button type="button" class="mini-chip" data-debt-amount="200000">200k</button>
              <button type="button" class="mini-chip" data-debt-amount="500000">500k</button>
              <button type="button" class="mini-chip" data-debt-amount="1000000">1M</button>
              <button type="button" class="mini-chip" data-debt-amount="5000000">5M</button>
            </div>
          </div>

          <div class="form-row-2">
            <div class="field">
              <label for="debtReasonInput" class="field-label">Lý do / Nội dung nợ</label>
              <input
                type="text"
                id="debtReasonInput"
                class="input-glass"
                placeholder="VD: Ứng tiền ăn tối, mượn đóng tiền nhà..."
                maxlength="240"
              />
            </div>

            <div class="field">
              <label for="debtDueDateInput" class="field-label">Ngày hẹn trả (nhắc OneSignal)</label>
              <input
                type="date"
                id="debtDueDateInput"
                class="input-glass font-metric"
              />
            </div>
          </div>

          <div class="field">
            <label for="debtNoteInput" class="field-label">Ghi chú thêm</label>
            <textarea
              id="debtNoteInput"
              class="input-glass textarea-glass"
              rows="2"
              maxlength="500"
              placeholder="Thông tin STK, lịch hẹn trả hoặc ghi chú tùy chọn..."
            ></textarea>
          </div>
        </div>

        <p id="debtFormError" class="form-error hidden" role="alert"></p>

        <div class="dialog-footer">
          <button type="button" id="deleteDebtBtn" class="btn-danger-ghost hidden">Xóa khoản nợ</button>
          <div class="dialog-footer-right">
            <button type="button" id="cancelDebtBtn" class="btn-ghost">Hủy</button>
            <button type="submit" id="saveDebtBtn" class="btn-candy">Lưu khoản nợ</button>
          </div>
        </div>
      </form>
    </dialog>

    <!-- Modal 2: Record Partial Payment & Payment History -->
    <dialog id="paymentDialog" class="glass-dialog" aria-labelledby="paymentDialogTitle">
      <div class="dialog-inner">
        <div class="dialog-header">
          <div>
            <h2 id="paymentDialogTitle" class="dialog-title">Trả nợ &amp; Lịch sử thanh toán</h2>
            <p id="paymentDialogSubtitle" class="dialog-subtitle">Ghi nhận đợt trả từng phần hoặc tất toán phần còn lại</p>
          </div>
          <button type="button" id="closePaymentDialogBtn" class="btn-icon" aria-label="Đóng hộp thoại trả nợ">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>

        <!-- Debt Summary Strip -->
        <div id="paymentDebtSummary" class="debt-modal-summary">
          <div class="debt-modal-summary-head">
            <strong id="paySummaryPerson" class="debt-person">--</strong>
            <span id="paySummaryBadge" class="badge-status badge-in">PHẢI THU</span>
          </div>
          <div class="debt-modal-metrics">
            <div>
              <span class="sync-strip-label">Gốc ban đầu</span>
              <strong id="paySummaryTotal" class="font-metric">0 ₫</strong>
            </div>
            <div>
              <span class="sync-strip-label">Đã trả</span>
              <strong id="paySummaryPaid" class="font-metric text-in">0 ₫</strong>
            </div>
            <div>
              <span class="sync-strip-label">Còn lại</span>
              <strong id="paySummaryRemaining" class="font-metric text-warn">0 ₫</strong>
            </div>
          </div>
        </div>

        <!-- Record New Payment Form -->
        <form id="paymentForm" class="form-stack" novalidate>
          <input type="hidden" id="payDebtIdInput" />

          <div class="form-row-2">
            <div class="field">
              <label for="payAmountInput" class="field-label">Số tiền đợt trả (VNĐ) *</label>
              <input
                type="text"
                inputmode="numeric"
                id="payAmountInput"
                class="input-glass font-metric"
                placeholder="Nhập số tiền trả..."
                required
              />
              <div class="quick-amounts" aria-label="Chọn nhanh số tiền trả">
                <button type="button" class="mini-chip" data-pay-ratio="0.25">25%</button>
                <button type="button" class="mini-chip" data-pay-ratio="0.5">50%</button>
                <button type="button" class="mini-chip" data-pay-ratio="1">Tất toán (100%)</button>
              </div>
            </div>

            <div class="field">
              <label for="payDateInput" class="field-label">Thời gian trả *</label>
              <input
                type="datetime-local"
                id="payDateInput"
                class="input-glass font-metric"
                required
              />
            </div>
          </div>

          <div class="field">
            <label for="payNoteInput" class="field-label">Ghi chú đợt trả</label>
            <input
              type="text"
              id="payNoteInput"
              class="input-glass"
              maxlength="300"
              placeholder="VD: Chuyển khoản MBBank, đưa tiền mặt..."
            />
          </div>

          <p id="paymentFormError" class="form-error hidden" role="alert"></p>

          <div class="notify-actions-row">
            <button type="submit" id="savePaymentBtn" class="btn-candy">Ghi nhận đợt trả</button>
          </div>
        </form>

        <!-- Settled notice when remaining is 0 -->
        <div id="paymentSettledNotice" class="sync-result-box hidden">
          Khoản nợ này đã được tất toán 100%. Nếu bạn xóa một đợt trả bên dưới, khoản nợ sẽ tự động mở lại.
        </div>

        <!-- Payment History List -->
        <div class="debt-history-block">
          <div class="breakdown-head">
            <h3 class="breakdown-title">Lịch sử các đợt trả</h3>
            <span id="paymentHistoryCount" class="font-metric breakdown-count">0 đợt</span>
          </div>
          <div id="paymentHistoryList" class="debt-history-list" aria-live="polite">
            <!-- Rendered by assets/debts.js -->
          </div>
        </div>

        <div class="dialog-footer">
          <div class="dialog-footer-right">
            <button type="button" id="closePaymentFooterBtn" class="btn-ghost">Đóng</button>
          </div>
        </div>
      </div>
    </dialog>

    <!-- Toast Container -->
    <div id="toastRegion" class="toast-region" aria-live="polite" aria-atomic="true"></div>

    <script defer src="assets/shell.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/shell.js'); ?>"></script>
    <script type="module" src="assets/debts.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/debts.js'); ?>"></script>
  </body>
</html>
