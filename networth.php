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
    <meta name="theme-color" content="#f2f4f8" />
    <meta name="apple-mobile-web-app-capable" content="yes" />
    <meta name="apple-mobile-web-app-status-bar-style" content="default" />
    <meta name="apple-mobile-web-app-title" content="KN Finance" />
    <title>KN Finance — Tài sản ròng (Net Worth) &amp; Sao lưu</title>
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
      <header class="top-bar glass-panel" aria-label="Điều hướng tài sản ròng">
        <div class="brand-group">
          <div class="brand-mark">
            <img src="assets/icons/logo-knf.png" alt="KN Finance" class="brand-logo-img" width="44" height="44" />
          </div>
          <div>
            <h1 class="brand-title">Tài sản ròng (Net Worth)</h1>
            <p class="brand-sub">Tổng hợp MBBank, Tiền mặt, Quỹ TPBank, Sổ nợ &amp; Trả sau + Sao lưu dữ liệu</p>
          </div>
        </div>

        <div class="header-actions">
          <a href="index.php" class="btn-glass btn-link-reset">← Lịch chi tiêu</a>
          <a href="savings.php" class="btn-glass btn-link-reset">Tiết kiệm</a>
          <a href="paylater.php" class="btn-glass btn-link-reset">Trả sau</a>
          <a href="ai.php" class="btn-glass btn-link-reset">Trợ lý AI</a>
        </div>
      </header>

      <section id="globalErrorBanner" class="error-banner glass-panel hidden" role="alert">
        <div class="error-banner-body">
          <strong id="globalErrorTitle">Không thể tải dữ liệu</strong>
          <p id="globalErrorText"></p>
        </div>
        <button type="button" id="retryLoadBtn" class="btn-glass btn-sm">Thử lại</button>
      </section>

      <!-- KPI Strip -->
      <section class="kpi-grid" aria-label="Tổng quan tài sản ròng">
        <article class="kpi-card glass-panel-candy">
          <div class="kpi-head">
            <span class="kpi-label">Tài sản ròng (Net Worth)</span>
            <span class="badge-status badge-candy">NET WORTH</span>
          </div>
          <p id="kpiNetWorth" class="kpi-value font-metric">0 ₫</p>
          <p class="kpi-meta">Tổng tài sản trừ nợ &amp; trả sau</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Tổng tài sản</span>
            <span class="badge-status badge-in">TÀI SẢN</span>
          </div>
          <p id="kpiTotalAssets" class="kpi-value font-metric text-in">0 ₫</p>
          <p class="kpi-meta">MBBank + Tiền mặt + TPBank + Phải thu</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Tổng nghĩa vụ nợ</span>
            <span class="badge-status badge-out">NỢ &amp; TRẢ SAU</span>
          </div>
          <p id="kpiTotalLiabilities" class="kpi-value font-metric text-out">0 ₫</p>
          <p id="kpiLiabMeta" class="kpi-meta font-metric">Sổ nợ 0 ₫ · Trả sau 0 ₫</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Quỹ TPBank (SePay)</span>
            <span class="badge-status badge-in">TỰ ĐỘNG</span>
          </div>
          <p id="kpiTpbank" class="kpi-value font-metric text-in">0 ₫</p>
          <p id="kpiManualUpdated" class="kpi-meta font-metric">MBBank: chưa cập nhật</p>
        </article>
      </section>

      <main class="ai-workspace-grid">
        <!-- Left: Manual MBBank/Cash Balances + Breakdown + Backup/Export -->
        <section class="ai-panel glass-panel" aria-labelledby="nwFormHeading">
          <div class="section-header">
            <div>
              <h2 id="nwFormHeading" class="section-title">Cập nhật số dư MBBank &amp; Tiền mặt</h2>
              <p class="section-subtitle">Vì MBBank API trên SePay không trả số dư, bạn nhập nhanh số dư thực tế tại đây</p>
            </div>
          </div>

          <form id="manualBalanceForm" class="form-stack" novalidate>
            <div class="form-row-2">
              <div class="field">
                <label for="mbBalanceInput" class="field-label">Mốc số dư MBBank (VNĐ)</label>
                <input type="text" inputmode="numeric" id="mbBalanceInput" class="input-glass font-metric" placeholder="VD: 12500000" />
              </div>
              <div class="field">
                <label for="mbAnchorAtInput" class="field-label">Tại thời điểm mốc (tự cộng/trừ GD sau mốc)</label>
                <input type="datetime-local" id="mbAnchorAtInput" class="input-glass font-metric" />
              </div>
            </div>
            <div class="form-row-2">
              <div class="field">
                <label for="cashBalanceInput" class="field-label">Tiền mặt / Ví khác (VNĐ)</label>
                <input type="text" inputmode="numeric" id="cashBalanceInput" class="input-glass font-metric" placeholder="VD: 1500000" />
              </div>
              <div class="field" style="justify-content: flex-end;">
                <button type="submit" id="saveBalancesBtn" class="btn-candy">Lưu mốc &amp; Tính realtime</button>
              </div>
            </div>
            <div id="mbLiveFormulaBox" class="sync-result-box hidden font-metric"></div>
          </form>

          <div class="debt-history-block">
            <div class="breakdown-head">
              <h3 class="breakdown-title">Chi tiết cấu phần Tài sản ròng</h3>
            </div>
            <div id="nwBreakdownList" class="rules-list"></div>
          </div>

          <div class="debt-history-block">
            <div class="breakdown-head">
              <h3 class="breakdown-title">Sao lưu DB &amp; Xuất báo cáo Excel (CSV)</h3>
            </div>
            <div class="inline-form-grid">
              <input type="month" id="exportMonthInput" class="input-glass font-metric" aria-label="Chọn tháng xuất CSV" />
              <button type="button" id="exportCsvBtn" class="btn-glass btn-sm">Xuất CSV (Excel)</button>
              <a href="api.php?route=/backup/sqlite" class="btn-candy btn-sm btn-link-reset">Tải Backup .sqlite</a>
            </div>
          </div>
        </section>

        <!-- Right: Net Worth Growth Chart & Monthly Snapshots -->
        <section class="ai-panel glass-panel" aria-labelledby="nwChartHeading">
          <div class="section-header">
            <div>
              <h2 id="nwChartHeading" class="section-title">Tăng trưởng Tài sản ròng theo tháng</h2>
              <p class="section-subtitle">Chốt snapshot cuối mỗi tháng để theo dõi tốc độ tích lũy</p>
            </div>
            <button type="button" id="saveSnapshotBtn" class="btn-candy btn-sm">Lưu Snapshot tháng này</button>
          </div>

          <div id="nwChartBox" class="trend-chart-box" aria-live="polite"></div>

          <div class="debt-history-block">
            <div class="breakdown-head">
              <h3 class="breakdown-title">Lịch sử các mốc đã lưu</h3>
              <span id="nwSnapCount" class="font-metric breakdown-count">0 tháng</span>
            </div>
            <div id="nwSnapshotsList" class="rules-list"></div>
          </div>
        </section>
      </main>
    </div>

    <div id="toastRegion" class="toast-region" aria-live="polite" aria-atomic="true"></div>
    <script defer src="assets/shell.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/shell.js'); ?>"></script>
    <script type="module" src="assets/networth.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/networth.js'); ?>"></script>
  </body>
</html>
