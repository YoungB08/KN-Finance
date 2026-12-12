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
    <title>KN Finance — Quỹ Tiết Kiệm TPBank</title>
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
      <header class="top-bar glass-panel" aria-label="Điều hướng quỹ tiết kiệm TPBank">
        <div class="brand-group">
          <div class="brand-mark">
            <img src="assets/icons/logo-knf.png" alt="KN Finance" class="brand-logo-img" width="44" height="44" />
          </div>
          <div>
            <h1 class="brand-title">Quỹ Tiết Kiệm TPBank</h1>
            <p id="savingsSubtitle" class="brand-sub">Đồng bộ riêng TK TPBank qua SePay &amp; chia hũ mục tiêu độc lập</p>
          </div>
        </div>

        <div class="header-actions">
          <a href="index.php" class="btn-glass btn-link-reset">← Lịch chi tiêu</a>
          <a href="budgets.php" class="btn-glass btn-link-reset">Ngân sách</a>
          <a href="paylater.php" class="btn-glass btn-link-reset">Trả sau</a>
          <button type="button" id="syncTpbankBtn" class="btn-glass">Đồng bộ TPBank</button>
          <button type="button" id="openGoalDialogBtn" class="btn-candy">+ Tạo hũ mới</button>
        </div>
      </header>

      <section id="tpbankConfigNotice" class="config-notice hidden" role="status">
        <strong>Chưa cấu hình SEPAY_SAVINGS_BANK_ACCOUNT_ID trong .env</strong>
        <p>
          Thêm dòng <code>SEPAY_SAVINGS_BANK_ACCOUNT_ID=&lt;id_tai_khoan_TPBank_tren_SePay&gt;</code> vào file <code>.env</code> để tự động kéo số dư và biến động TK TPBank. Bạn vẫn có thể tạo và quản lý các hũ tiết kiệm thủ công bên dưới.
        </p>
      </section>

      <section id="globalErrorBanner" class="error-banner glass-panel hidden" role="alert">
        <div class="error-banner-body">
          <strong id="globalErrorTitle">Không thể tải dữ liệu</strong>
          <p id="globalErrorText"></p>
        </div>
        <button type="button" id="retryLoadBtn" class="btn-glass btn-sm">Thử lại</button>
      </section>

      <!-- KPI Strip -->
      <section class="kpi-grid" aria-label="Tổng quan quỹ tiết kiệm TPBank">
        <article class="kpi-card glass-panel-candy">
          <div class="kpi-head">
            <span class="kpi-label">Số dư TPBank (SePay)</span>
            <span class="badge-status badge-candy">TPBANK</span>
          </div>
          <p id="kpiTpbankBalance" class="kpi-value font-metric text-in">0 ₫</p>
          <p id="kpiTpbankMeta" class="kpi-meta font-metric">Chưa đồng bộ</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Đã chia vào các hũ</span>
            <span class="badge-status badge-in">ĐÃ PHÂN BỔ</span>
          </div>
          <p id="kpiAllocatedTotal" class="kpi-value font-metric text-in">0 ₫</p>
          <p id="kpiGoalsCount" class="kpi-meta font-metric">0 hũ mục tiêu</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Chưa phân bổ (TPBank)</span>
            <span class="badge-status badge-warn">CHƯA CHIA</span>
          </div>
          <p id="kpiUnallocated" class="kpi-value font-metric">0 ₫</p>
          <p class="kpi-meta">Số dư TPBank trừ tổng các hũ</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Tiến độ tổng mục tiêu</span>
            <span class="badge-status badge-neutral">MỤC TIÊU</span>
          </div>
          <p id="kpiOverallPct" class="kpi-value font-metric">0%</p>
          <p id="kpiTargetTotal" class="kpi-meta font-metric">Mục tiêu: 0 ₫</p>
        </article>
      </section>

      <main class="ai-workspace-grid">
        <!-- Left: Saving Jars -->
        <section class="ai-panel glass-panel" aria-labelledby="goalsHeading">
          <div class="section-header">
            <div>
              <h2 id="goalsHeading" class="section-title">Các hũ mục tiêu tiết kiệm</h2>
              <p class="section-subtitle">Chia tiền trong TPBank vào từng hũ để không tiêu lẹm</p>
            </div>
          </div>
          <div id="goalsList" class="debt-list" aria-live="polite"></div>
        </section>

        <!-- Right: TPBank Transactions -->
        <section class="ai-panel glass-panel" aria-labelledby="tpbankTxHeading">
          <div class="section-header">
            <div>
              <h2 id="tpbankTxHeading" class="section-title">Biến động TK TPBank (SePay)</h2>
              <p class="section-subtitle">Tách biệt hoàn toàn khỏi Lịch chi tiêu MBBank</p>
            </div>
            <span id="tpbankTxCount" class="badge-status badge-neutral font-metric">0 GD</span>
          </div>
          <div id="tpbankTxList" class="rules-list" aria-live="polite"></div>
        </section>
      </main>
    </div>

    <!-- Modal: Create / Edit Saving Goal -->
    <dialog id="goalDialog" class="glass-dialog" aria-labelledby="goalDialogTitle">
      <form id="goalForm" method="dialog" class="dialog-inner" novalidate>
        <div class="dialog-header">
          <div>
            <h2 id="goalDialogTitle" class="dialog-title">Tạo hũ tiết kiệm mới</h2>
            <p class="dialog-subtitle">VD: Quỹ khẩn cấp, Du lịch, Mua laptop...</p>
          </div>
          <button type="button" id="closeGoalDialogBtn" class="btn-icon" aria-label="Đóng">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>

        <input type="hidden" id="goalIdInput" />
        <div class="form-stack">
          <div class="field">
            <label for="goalNameInput" class="field-label">Tên hũ tiết kiệm *</label>
            <input type="text" id="goalNameInput" class="input-glass" placeholder="VD: Quỹ khẩn cấp 6 tháng" maxlength="120" required />
          </div>
          <div class="form-row-2">
            <div class="field">
              <label for="goalTargetInput" class="field-label">Số tiền mục tiêu (VNĐ) *</label>
              <input type="text" inputmode="numeric" id="goalTargetInput" class="input-glass font-metric" placeholder="VD: 30000000" required />
            </div>
            <div class="field">
              <label for="goalDateInput" class="field-label">Ngày đích (tùy chọn)</label>
              <input type="date" id="goalDateInput" class="input-glass font-metric" />
            </div>
          </div>
          <div class="field">
            <label for="goalNoteInput" class="field-label">Ghi chú</label>
            <textarea id="goalNoteInput" class="input-glass textarea-glass" rows="2" maxlength="400"></textarea>
          </div>
        </div>

        <p id="goalFormError" class="form-error hidden" role="alert"></p>
        <div class="dialog-footer">
          <button type="button" id="deleteGoalBtn" class="btn-danger-ghost hidden">Xóa hũ</button>
          <div class="dialog-footer-right">
            <button type="button" id="cancelGoalBtn" class="btn-ghost">Hủy</button>
            <button type="submit" id="saveGoalBtn" class="btn-candy">Lưu hũ</button>
          </div>
        </div>
      </form>
    </dialog>

    <!-- Modal: Deposit / Withdraw Allocation -->
    <dialog id="allocDialog" class="glass-dialog" aria-labelledby="allocDialogTitle">
      <div class="dialog-inner">
        <div class="dialog-header">
          <div>
            <h2 id="allocDialogTitle" class="dialog-title">Nạp / Rút hũ tiết kiệm</h2>
            <p id="allocDialogSubtitle" class="dialog-subtitle">--</p>
          </div>
          <button type="button" id="closeAllocDialogBtn" class="btn-icon" aria-label="Đóng">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>

        <form id="allocForm" class="form-stack" novalidate>
          <input type="hidden" id="allocGoalIdInput" />
          <input type="hidden" id="allocTxIdInput" />
          <div class="segmented-control" role="radiogroup" aria-label="Loại thao tác">
            <button type="button" class="seg-btn active" data-alloc-type="deposit">Nạp vào hũ</button>
            <button type="button" class="seg-btn" data-alloc-type="withdraw">Rút khỏi hũ</button>
          </div>
          <input type="hidden" id="allocTypeInput" value="deposit" />

          <div class="form-row-2">
            <div class="field">
              <label for="allocAmountInput" class="field-label">Số tiền (VNĐ) *</label>
              <input type="text" inputmode="numeric" id="allocAmountInput" class="input-glass font-metric" placeholder="VD: 2000000" required />
            </div>
            <div class="field">
              <label for="allocNoteInput" class="field-label">Ghi chú</label>
              <input type="text" id="allocNoteInput" class="input-glass" placeholder="VD: Trích lương tháng 12..." maxlength="300" />
            </div>
          </div>

          <p id="allocFormError" class="form-error hidden" role="alert"></p>
          <div class="notify-actions-row">
            <button type="submit" id="saveAllocBtn" class="btn-candy btn-sm">Xác nhận</button>
          </div>
        </form>

        <div class="debt-history-block">
          <div class="breakdown-head">
            <h3 class="breakdown-title">Lịch sử nạp / rút hũ này</h3>
            <span id="allocHistoryCount" class="font-metric breakdown-count">0 lượt</span>
          </div>
          <div id="allocHistoryList" class="debt-history-list"></div>
        </div>

        <div class="dialog-footer">
          <div class="dialog-footer-right">
            <button type="button" id="closeAllocFooterBtn" class="btn-ghost">Đóng</button>
          </div>
        </div>
      </div>
    </dialog>

    <div id="toastRegion" class="toast-region" aria-live="polite" aria-atomic="true"></div>
    <script defer src="assets/shell.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/shell.js'); ?>"></script>
    <script type="module" src="assets/savings.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/savings.js'); ?>"></script>
  </body>
</html>
