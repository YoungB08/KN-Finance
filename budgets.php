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
    <title>KN Finance — Ngân sách, Hóa đơn &amp; Xu hướng</title>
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
      <header class="top-bar glass-panel" aria-label="Điều hướng ngân sách và phân tích">
        <div class="brand-group">
          <div class="brand-mark">
            <img src="assets/icons/logo-knf.png" alt="KN Finance" class="brand-logo-img" width="44" height="44" />
          </div>
          <div>
            <h1 class="brand-title">Ngân sách &amp; Hóa đơn</h1>
            <p class="brand-sub">Hạn mức chi tiêu tháng, hóa đơn định kỳ &amp; biểu đồ xu hướng 6 tháng</p>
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
            <button type="button" id="todayBtn" class="btn-ghost btn-sm">Tháng này</button>
          </div>

          <div class="header-actions">
            <a href="index.php" class="btn-glass btn-link-reset">← Lịch chi tiêu</a>
            <a href="savings.php" class="btn-glass btn-link-reset">Tiết kiệm</a>
            <a href="paylater.php" class="btn-glass btn-link-reset">Trả sau</a>
            <a href="debts.php" class="btn-glass btn-link-reset">Sổ nợ</a>
          </div>
        </div>
      </header>

      <section id="globalErrorBanner" class="error-banner glass-panel hidden" role="alert">
        <div class="error-banner-body">
          <strong id="globalErrorTitle">Không thể tải dữ liệu</strong>
          <p id="globalErrorText"></p>
        </div>
        <button type="button" id="retryLoadBtn" class="btn-glass btn-sm">Thử lại</button>
      </section>

      <!-- KPI Summary -->
      <section class="kpi-grid" aria-label="Tổng quan ngân sách">
        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Tổng ngân sách tháng</span>
            <span class="badge-status badge-candy">HẠN MỨC</span>
          </div>
          <p id="kpiBudgetLimit" class="kpi-value font-metric">0 ₫</p>
          <p id="kpiBudgetCount" class="kpi-meta font-metric">0 danh mục đã đặt</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Đã chi (trong hạn mức)</span>
            <span class="badge-status badge-out">ĐÃ CHI</span>
          </div>
          <p id="kpiBudgetSpent" class="kpi-value font-metric text-out">0 ₫</p>
          <p id="kpiBudgetPct" class="kpi-meta font-metric">0% hạn mức</p>
        </article>

        <article class="kpi-card glass-panel-candy">
          <div class="kpi-head">
            <span class="kpi-label">Ngân sách còn lại</span>
            <span class="badge-status badge-in">CÒN LẠI</span>
          </div>
          <p id="kpiBudgetRemaining" class="kpi-value font-metric">0 ₫</p>
          <p id="kpiBudgetStatus" class="kpi-meta">Trong mức an toàn</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Hóa đơn định kỳ</span>
            <span class="badge-status badge-warn">ĐỊNH KỲ</span>
          </div>
          <p id="kpiBillsPending" class="kpi-value font-metric text-warn">0</p>
          <p id="kpiBillsMeta" class="kpi-meta font-metric">0 ₫ chưa đóng tháng này</p>
        </article>
      </section>

      <!-- Row 1: Monthly Budgets & Recurring Bills -->
      <section class="ai-workspace-grid">
        <!-- Left: Monthly Budgets -->
        <section class="ai-panel glass-panel" aria-labelledby="budgetHeading">
          <div class="section-header">
            <div>
              <h2 id="budgetHeading" class="section-title">Ngân sách theo danh mục</h2>
              <p class="section-subtitle">Cảnh báo tự động qua OneSignal khi chạm 80% hoặc vượt 100%</p>
            </div>
            <button type="button" id="copyPrevBudgetsBtn" class="btn-ghost btn-sm">Chép tháng trước</button>
          </div>

          <form id="budgetForm" class="inline-form-grid" novalidate>
            <select id="budgetCategorySelect" class="select-glass" aria-label="Danh mục ngân sách"></select>
            <input
              type="text"
              inputmode="numeric"
              id="budgetLimitInput"
              class="input-glass font-metric"
              placeholder="Hạn mức (VD: 3000000)"
              required
            />
            <button type="submit" id="saveBudgetBtn" class="btn-candy btn-sm">Đặt hạn mức</button>
          </form>

          <div id="budgetsList" class="budgets-list" aria-live="polite"></div>
        </section>

        <!-- Right: Recurring Bills -->
        <section class="ai-panel glass-panel" aria-labelledby="billsHeading">
          <div class="section-header">
            <div>
              <h2 id="billsHeading" class="section-title">Hóa đơn định kỳ hàng tháng</h2>
              <p class="section-subtitle">Tiền nhà, điện, nước, mạng... nhắc trước ngày đóng 3 ngày</p>
            </div>
          </div>

          <form id="billForm" class="form-stack" novalidate>
            <div class="form-row-2">
              <input type="text" id="billTitleInput" class="input-glass" placeholder="VD: Tiền mạng FPT, Tiền nhà..." maxlength="160" required />
              <input type="text" inputmode="numeric" id="billAmountInput" class="input-glass font-metric" placeholder="Số tiền dự kiến (VNĐ)" required />
            </div>
            <div class="inline-form-grid">
              <select id="billCategorySelect" class="select-glass" aria-label="Danh mục hóa đơn"></select>
              <input type="number" id="billDueDayInput" class="input-glass font-metric" min="1" max="31" value="5" placeholder="Ngày đóng (1-31)" required />
              <button type="submit" id="saveBillBtn" class="btn-candy btn-sm">+ Thêm hóa đơn</button>
            </div>
          </form>

          <div id="billsList" class="rules-list" aria-live="polite"></div>
        </section>
      </section>

      <!-- Row 2: Multi-Month Cashflow Chart & MoM Category Comparison -->
      <section class="ai-workspace-grid">
        <section class="ai-panel glass-panel" aria-labelledby="trendHeading">
          <div class="section-header">
            <div>
              <h2 id="trendHeading" class="section-title">Biểu đồ dòng tiền 6 tháng gần nhất</h2>
              <p class="section-subtitle">So sánh Thu (xanh) và Chi (đỏ) đã loại trừ giao dịch nội bộ</p>
            </div>
          </div>
          <div id="trendChartBox" class="trend-chart-box" aria-live="polite"></div>
        </section>

        <section class="ai-panel glass-panel" aria-labelledby="compareHeading">
          <div class="section-header">
            <div>
              <h2 id="compareHeading" class="section-title">So sánh danh mục với tháng trước</h2>
              <p id="compareSubtitle" class="section-subtitle font-metric">--</p>
            </div>
          </div>
          <div id="categoryCompareList" class="rules-list" aria-live="polite"></div>
        </section>
      </section>
    </div>

    <div id="toastRegion" class="toast-region" aria-live="polite" aria-atomic="true"></div>
    <script defer src="assets/shell.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/shell.js'); ?>"></script>
    <script type="module" src="assets/budgets.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/budgets.js'); ?>"></script>
  </body>
</html>
