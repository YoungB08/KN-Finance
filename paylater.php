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
    <title>KN Finance — Quản lý Trả sau (AI Đọc Ảnh)</title>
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
      <header class="top-bar glass-panel" aria-label="Điều hướng quản lý trả sau">
        <div class="brand-group">
          <div class="brand-mark">
            <img src="assets/icons/logo-knf.png" alt="KN Finance" class="brand-logo-img" width="44" height="44" />
          </div>
          <div>
            <h1 class="brand-title">Quản lý Trả sau</h1>
            <p class="brand-sub">Upload ảnh hóa đơn / lịch trả góp → AI ép JSON chuẩn → Xem trước &amp; Lưu DB</p>
          </div>
        </div>

        <div class="header-actions">
          <a href="index.php" class="btn-glass btn-link-reset">← Lịch chi tiêu</a>
          <a href="savings.php" class="btn-glass btn-link-reset">Tiết kiệm</a>
          <a href="budgets.php" class="btn-glass btn-link-reset">Ngân sách</a>
          <a href="debts.php" class="btn-glass btn-link-reset">Sổ nợ</a>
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
      <section class="kpi-grid" aria-label="Tổng quan trả sau">
        <article class="kpi-card glass-panel-candy">
          <div class="kpi-head">
            <span class="kpi-label">Tổng dư nợ trả sau</span>
            <span class="badge-status badge-out">CÒN PHẢI TRẢ</span>
          </div>
          <p id="kpiPlRemaining" class="kpi-value font-metric text-out">0 ₫</p>
          <p id="kpiPlOpenPlans" class="kpi-meta font-metric">0 khoản đang mở</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Phải trả tháng này</span>
            <span class="badge-status badge-warn">THÁNG NÀY</span>
          </div>
          <p id="kpiPlThisMonth" class="kpi-value font-metric text-warn">0 ₫</p>
          <p class="kpi-meta">Tổng các kỳ chưa đóng trong tháng</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Kỳ sắp đến hạn (3 ngày)</span>
            <span class="badge-status badge-warn">SẮP HẠN</span>
          </div>
          <p id="kpiPlDueSoon" class="kpi-value font-metric text-warn">0</p>
          <p class="kpi-meta">Tự nhắc qua OneSignal hàng ngày</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Kỳ quá hạn</span>
            <span class="badge-status badge-out">QUÁ HẠN</span>
          </div>
          <p id="kpiPlOverdue" class="kpi-value font-metric text-out">0</p>
          <p class="kpi-meta">Cần thanh toán sớm tránh phạt lãi</p>
        </article>
      </section>

      <main class="ai-workspace-grid">
        <!-- Left: Upload Screenshot -> AI Strict JSON -> Preview & Save -->
        <section class="ai-panel glass-panel" aria-labelledby="plUploadHeading">
          <div class="section-header">
            <div>
              <h2 id="plUploadHeading" class="section-title">Quét ảnh Trả sau bằng AI</h2>
              <p class="section-subtitle">Hỗ trợ SPayLater, MoMo Ví Trả Sau, Kredivo, Home PayLater, Thẻ tín dụng...</p>
            </div>
            <button type="button" id="manualNewPlanBtn" class="btn-ghost btn-sm">Nhập tay</button>
          </div>

          <div class="upload-dropzone" id="plDropzone">
            <input type="file" id="plImageInput" accept="image/jpeg,image/png,image/webp" class="sr-only" />
            <label for="plImageInput" class="upload-dropzone-label">
              <strong>Chọn hoặc chụp ảnh hóa đơn / lịch trả góp</strong>
              <span>Tự động nén ảnh trước khi gửi AI phân tích (JPEG/PNG/WebP)</span>
            </label>
            <img id="plImagePreview" class="upload-preview-img hidden" alt="Ảnh hóa đơn trả sau đã chọn" />
          </div>

          <div class="inline-form-grid">
            <input
              type="text"
              id="plHintInput"
              class="input-glass"
              placeholder="Gợi ý thêm cho AI (tùy chọn, VD: SPayLater 3 kỳ)..."
              maxlength="200"
            />
            <button type="button" id="plParseBtn" class="btn-candy" disabled>AI phân tích ảnh</button>
          </div>

          <p id="plParseError" class="form-error hidden" role="alert"></p>

          <!-- Preview & Edit Form (filled automatically by AI JSON or Manual button) -->
          <form id="plPlanForm" class="form-stack paylater-preview-form hidden" novalidate>
            <div class="breakdown-head">
              <h3 class="breakdown-title">Xem trước &amp; Xác nhận trước khi lưu DB</h3>
              <span id="plConfidenceBadge" class="badge-status badge-in font-metric">AI JSON</span>
            </div>

            <input type="hidden" id="plRawJsonInput" />

            <div class="form-row-2">
              <div class="field">
                <label for="plProviderInput" class="field-label">Nhà cung cấp *</label>
                <input type="text" id="plProviderInput" class="input-glass" placeholder="SPayLater, MoMo..." maxlength="80" required />
              </div>
              <div class="field">
                <label for="plPurchaseDateInput" class="field-label">Ngày mua / lập hóa đơn *</label>
                <input type="date" id="plPurchaseDateInput" class="input-glass font-metric" required />
              </div>
            </div>

            <div class="field">
              <label for="plTitleInput" class="field-label">Tên đơn hàng / Khoản trả sau *</label>
              <input type="text" id="plTitleInput" class="input-glass" placeholder="VD: Tai nghe Sony WH-1000XM5" maxlength="180" required />
            </div>

            <div class="form-row-2">
              <div class="field">
                <label for="plTotalAmountInput" class="field-label">Tổng số tiền (VNĐ) *</label>
                <input type="text" inputmode="numeric" id="plTotalAmountInput" class="input-glass font-metric" required />
              </div>
              <div class="field">
                <label for="plFeeAmountInput" class="field-label">Phí / Lãi (VNĐ)</label>
                <input type="text" inputmode="numeric" id="plFeeAmountInput" class="input-glass font-metric" value="0" />
              </div>
            </div>

            <div class="field">
              <div class="breakdown-head">
                <span class="field-label">Lịch các kỳ thanh toán *</span>
                <button type="button" id="addInstallmentRowBtn" class="btn-ghost btn-sm">+ Thêm kỳ</button>
              </div>
              <div id="plInstallmentsEditor" class="installments-editor"></div>
            </div>

            <div class="field">
              <label for="plNoteInput" class="field-label">Ghi chú</label>
              <input type="text" id="plNoteInput" class="input-glass" maxlength="400" />
            </div>

            <p id="plSaveError" class="form-error hidden" role="alert"></p>

            <div class="notify-actions-row">
              <button type="submit" id="plSaveBtn" class="btn-candy">Lưu khoản trả sau vào DB</button>
            </div>
          </form>
        </section>

        <!-- Right: Active & Settled PayLater Plans -->
        <section class="ai-panel glass-panel" aria-labelledby="plListHeading">
          <div class="section-header">
            <div>
              <h2 id="plListHeading" class="section-title">Danh sách khoản Trả sau</h2>
              <p class="section-subtitle">Bấm "Đã trả" từng kỳ để tự động tất toán khi xong hết các kỳ</p>
            </div>
            <div class="filter-chips" role="group" aria-label="Lọc trạng thái trả sau">
              <button type="button" class="chip active" data-pl-status="open">Đang mở</button>
              <button type="button" class="chip" data-pl-status="settled">Đã xong</button>
              <button type="button" class="chip" data-pl-status="">Tất cả</button>
            </div>
          </div>

          <div id="plPlansList" class="debt-list" aria-live="polite"></div>
        </section>
      </main>
    </div>

    <div id="toastRegion" class="toast-region" aria-live="polite" aria-atomic="true"></div>
    <script defer src="assets/shell.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/shell.js'); ?>"></script>
    <script type="module" src="assets/paylater.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/paylater.js'); ?>"></script>
  </body>
</html>
