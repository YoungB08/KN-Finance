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
    <title>KN Finance — Trợ lý AI Tài chính</title>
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
      <header class="top-bar glass-panel" aria-label="Điều hướng trợ lý AI tài chính">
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
            <h1 class="brand-title">Trợ lý AI Tài chính</h1>
            <p class="brand-sub">Phân tích dòng tiền, tối ưu chi tiêu &amp; cân đối sổ nợ thực tế</p>
          </div>
        </div>

        <div class="header-controls">
          <div class="month-switcher" role="group" aria-label="Chọn tháng phân tích">
            <button type="button" id="aiPrevMonthBtn" class="btn-icon" aria-label="Tháng trước">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
            </button>
            <span id="aiCurrentMonthLabel" class="month-label font-metric">Tháng -- / ----</span>
            <button type="button" id="aiNextMonthBtn" class="btn-icon" aria-label="Tháng sau">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg>
            </button>
            <button type="button" id="aiTodayBtn" class="btn-ghost btn-sm">Tháng này</button>
          </div>

          <div class="header-actions">
            <span id="aiModelBadge" class="badge-status badge-neutral font-metric">ĐANG KIỂM TRA</span>
            <a href="index.php" class="btn-glass btn-link-reset">← Lịch chi tiêu</a>
            <a href="debts.php" class="btn-glass btn-link-reset">Sổ nợ</a>
          </div>
        </div>
      </header>

      <!-- Config Warning Banner -->
      <section id="aiConfigNotice" class="config-notice hidden" role="status">
        <strong>Chưa cấu hình AI_API_KEY trong file .env trên server</strong>
        <p>
          Hãy thêm <code>AI_API_URL</code>, <code>AI_API_KEY</code> và <code>AI_MODEL=claude-sonnet-5-5</code> vào file <code>.env</code> trên cPanel để bật phân tích và chat AI.
        </p>
      </section>

      <!-- Global Error Banner -->
      <section id="globalErrorBanner" class="error-banner glass-panel hidden" role="alert">
        <div class="error-banner-body">
          <strong id="globalErrorTitle">Không thể tải dữ liệu</strong>
          <p id="globalErrorText"></p>
        </div>
        <button type="button" id="retryLoadBtn" class="btn-glass btn-sm">Thử lại</button>
      </section>

      <!-- Snapshot KPI Strip -->
      <section class="kpi-grid" aria-label="Số liệu nền cho AI phân tích">
        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Tổng thu tháng</span>
            <span class="badge-status badge-in">VÀO</span>
          </div>
          <p id="aiKpiIn" class="kpi-value font-metric text-in">0 ₫</p>
          <p id="aiKpiInMeta" class="kpi-meta font-metric">0 giao dịch</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Tổng chi tháng</span>
            <span class="badge-status badge-out">RA</span>
          </div>
          <p id="aiKpiOut" class="kpi-value font-metric text-out">0 ₫</p>
          <p id="aiKpiOutMeta" class="kpi-meta font-metric">0 giao dịch</p>
        </article>

        <article class="kpi-card glass-panel-candy">
          <div class="kpi-head">
            <span class="kpi-label">Dòng tiền ròng</span>
            <span class="badge-status badge-candy">NET</span>
          </div>
          <p id="aiKpiNet" class="kpi-value font-metric">0 ₫</p>
          <p id="aiKpiUnannotatedMeta" class="kpi-meta font-metric">0 GD chưa gắn lý do</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Công nợ ròng</span>
            <span class="badge-status badge-warn">SỔ NỢ</span>
          </div>
          <p id="aiKpiDebtNet" class="kpi-value font-metric">0 ₫</p>
          <p id="aiKpiDebtMeta" class="kpi-meta font-metric">Thu 0 ₫ · Trả 0 ₫</p>
        </article>
      </section>

      <!-- Main 2-Column AI Workspace -->
      <main class="ai-workspace-grid">
        <!-- Left: One-Click Monthly Financial Analysis -->
        <section class="ai-panel glass-panel" aria-labelledby="aiAnalyzeHeading">
          <div class="section-header">
            <div>
              <h2 id="aiAnalyzeHeading" class="section-title">Phân tích tài chính tháng</h2>
              <p id="aiAnalyzeMeta" class="section-subtitle font-metric">Ẩn số tài khoản &amp; mã tham chiếu trước khi gửi AI</p>
            </div>
            <button type="button" id="runAnalyzeBtn" class="btn-candy">
              <span>Phân tích tháng này</span>
            </button>
          </div>

          <div id="aiAnalysisBody" class="ai-analysis-body" aria-live="polite">
            <div class="empty-state">
              <h3>Sẵn sàng phân tích dòng tiền của bạn</h3>
              <p>Bấm "Phân tích tháng này" để AI đánh giá tỷ lệ thu/chi, điểm nóng chi tiêu, cân đối sổ nợ và đề xuất 3 cách tiết kiệm thực tế.</p>
            </div>
          </div>
        </section>

        <!-- Right: Conversational Financial Advisor -->
        <section class="ai-panel ai-chat-panel glass-panel" aria-labelledby="aiChatHeading">
          <div class="section-header">
            <div>
              <h2 id="aiChatHeading" class="section-title">Chat tư vấn tiết kiệm</h2>
              <p class="section-subtitle">Hỏi trực tiếp dựa trên giao dịch &amp; sổ nợ của tháng đang chọn</p>
            </div>
            <button type="button" id="clearChatBtn" class="btn-ghost btn-sm">Làm mới chat</button>
          </div>

          <div class="filter-chips ai-quick-prompts" role="group" aria-label="Câu hỏi gợi ý">
            <button type="button" class="chip" data-prompt="Tháng này mình chi tiêu có hợp lý không? Điểm nào cần chú ý nhất?">Đánh giá tháng này</button>
            <button type="button" class="chip" data-prompt="Gợi ý giúp mình kế hoạch cắt giảm để tiết kiệm thêm 20% chi tiêu tháng này.">Tiết kiệm 20%</button>
            <button type="button" class="chip" data-prompt="Nhóm danh mục nào đang tốn tiền nhiều nhất và mình nên đặt hạn mức bao nhiêu?">Top đốt tiền</button>
            <button type="button" class="chip" data-prompt="Dựa vào sổ nợ và dòng tiền hiện tại, mình nên ưu tiên xử lý nợ thế nào?">Cân đối sổ nợ</button>
          </div>

          <div id="aiChatThread" class="ai-chat-thread" aria-live="polite">
            <!-- Rendered by assets/ai.js -->
          </div>

          <form id="aiChatForm" class="ai-chat-composer" novalidate>
            <label class="sr-only" for="aiChatInput">Nhập câu hỏi tài chính</label>
            <input
              type="text"
              id="aiChatInput"
              class="input-glass ai-chat-input"
              placeholder="Hỏi AI về chi tiêu, tiết kiệm hoặc sổ nợ của bạn..."
              maxlength="1000"
              autocomplete="off"
            />
            <button type="submit" id="aiSendBtn" class="btn-candy">Gửi</button>
          </form>
        </section>
      </main>
    </div>

    <!-- Toast Container -->
    <div id="toastRegion" class="toast-region" aria-live="polite" aria-atomic="true"></div>

    <script defer src="assets/shell.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/shell.js'); ?>"></script>
    <script type="module" src="assets/ai.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/ai.js'); ?>"></script>
  </body>
</html>
