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
    <title>KN Finance — Trung tâm Test Thông báo</title>
    <link rel="icon" href="favicon.ico" sizes="any" />
    <link rel="icon" type="image/png" sizes="32x32" href="assets/icons/favicon-32x32.png" />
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
      <!-- Top Bar -->
      <header class="top-bar glass-panel" aria-label="Điều hướng trang test thông báo">
        <div class="brand-group">
          <div class="brand-mark">
            <img src="assets/icons/logo-knf.png" alt="KN Finance" class="brand-logo-img" width="44" height="44" />
          </div>
          <div>
            <h1 class="brand-title">Test Thông Báo (All TB)</h1>
            <p class="brand-sub">Kiểm tra mẫu push iPhone/PWA, gửi tự nhập &amp; xem nhật ký gửi</p>
          </div>
        </div>

        <div class="header-actions">
          <a href="index.php" class="btn-glass btn-link-reset">← Về Lịch chi tiêu</a>
          <button type="button" id="subscribeDeviceBtn" class="btn-candy">Bật thông báo thiết bị này</button>
        </div>
      </header>

      <!-- Live Diagnostic Strip -->
      <section class="kpi-grid" aria-label="Trạng thái cấu hình thông báo">
        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">OneSignal Server (.env)</span>
            <span id="diagServerBadge" class="badge-status badge-neutral">ĐANG KIỂM TRA</span>
          </div>
          <p id="diagServerValue" class="kpi-value font-metric">--</p>
          <p id="diagServerMeta" class="kpi-meta font-metric">Kiểm tra ONESIGNAL_APP_ID &amp; REST KEY</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Thiết bị đang mở</span>
            <span id="diagDeviceBadge" class="badge-status badge-neutral">CHỜ SDK</span>
          </div>
          <p id="diagDeviceValue" class="kpi-value font-metric">--</p>
          <p id="diagDeviceMeta" class="kpi-meta">Kiểm tra HTTPS, PWA &amp; quyền thông báo</p>
        </article>

        <article class="kpi-card glass-panel-candy">
          <div class="kpi-head">
            <span class="kpi-label">Chưa phân loại</span>
            <span class="badge-status badge-warn">THỰC TẾ</span>
          </div>
          <p id="diagUnannotatedValue" class="kpi-value font-metric text-warn">0</p>
          <p id="diagUnannotatedMeta" class="kpi-meta">Số giao dịch hiện thiếu lý do trong DB</p>
        </article>

        <article class="kpi-card glass-panel">
          <div class="kpi-head">
            <span class="kpi-label">Nhắc định kỳ</span>
            <span class="badge-status badge-candy">CRON</span>
          </div>
          <p id="diagRemindInterval" class="kpi-value font-metric">60 phút</p>
          <p id="diagLastRemind" class="kpi-meta font-metric">Lần nhắc gần nhất: --</p>
        </article>
      </section>

      <!-- Main 2-Column Test Workspace -->
      <main class="notify-grid">
        <!-- Left: All Preset Notifications + Custom Notification Form -->
        <div class="notify-col">
          <!-- Custom Push Composer -->
          <section class="glass-panel notify-card" aria-labelledby="customPushHeading">
            <div class="section-header">
              <div>
                <h2 id="customPushHeading" class="section-title">Gửi thông báo tự nhập</h2>
                <p class="section-subtitle">Tùy chỉnh tiêu đề, nội dung và đường dẫn mở khi bấm thông báo</p>
              </div>
              <span class="badge-status badge-candy">CUSTOM</span>
            </div>

            <form id="customPushForm" class="form-stack" novalidate>
              <div class="field">
                <label for="customTitleInput" class="field-label">Tiêu đề thông báo *</label>
                <input
                  type="text"
                  id="customTitleInput"
                  class="input-glass"
                  maxlength="120"
                  value="KN Finance"
                  placeholder="VD: KN Finance — Nhắc chi tiêu"
                  required
                />
              </div>

              <div class="field">
                <label for="customMessageInput" class="field-label">Nội dung thông báo *</label>
                <textarea
                  id="customMessageInput"
                  class="input-glass textarea-glass"
                  rows="3"
                  maxlength="500"
                  placeholder="Nhập nội dung muốn bắn về iPhone..."
                  required
                ></textarea>
                <div class="filter-chips" aria-label="Điền nhanh nội dung mẫu">
                  <button type="button" class="chip" data-fill-title="KN Finance" data-fill-msg="Có giao dịch mới chưa được phân loại. Chạm để ghi lý do chi tiêu!">Mẫu chưa phân loại</button>
                  <button type="button" class="chip" data-fill-title="KN Finance — Nhắc tối" data-fill-msg="Cuối ngày rồi! Mở KNF kiểm tra và chú thích các khoản chi hôm nay nhé.">Mẫu nhắc cuối ngày</button>
                  <button type="button" class="chip" data-fill-title="KN Finance · Test" data-fill-msg="Ping test thông báo tự nhập từ trang Test TB!">Mẫu ping nhanh</button>
                </div>
              </div>

              <div class="field">
                <label for="customUrlInput" class="field-label">Link mở khi chạm thông báo (tùy chọn)</label>
                <input
                  type="url"
                  id="customUrlInput"
                  class="input-glass font-metric"
                  placeholder="https://knf.kntech.co/?filter=unannotated"
                />
              </div>

              <p id="customFormError" class="form-error hidden" role="alert"></p>
              <div id="customFormSuccess" class="sync-result-box hidden" aria-live="polite"></div>

              <div class="notify-actions-row">
                <button type="submit" id="sendCustomBtn" class="btn-candy">Gửi thông báo ngay</button>
              </div>
            </form>
          </section>

          <!-- All Preset Notifications -->
          <section class="glass-panel notify-card" aria-labelledby="presetsHeading">
            <div class="section-header">
              <div>
                <h2 id="presetsHeading" class="section-title">Tất cả mẫu thông báo (All TB)</h2>
                <p class="section-subtitle">Bấm từng mẫu để kiểm tra hiển thị trên màn hình khóa iPhone</p>
              </div>
              <button type="button" id="sendAllPresetsBtn" class="btn-glass btn-sm">Gửi lần lượt cả 5 mẫu</button>
            </div>

            <div class="preset-list">
              <article class="preset-item">
                <div class="preset-info">
                  <div class="preset-title-row">
                    <strong>1. Giao dịch mới chưa phân loại</strong>
                    <span class="badge-status badge-candy">TỨC THÌ</span>
                  </div>
                  <p>Mẫu Cron bắn ngay khi MBBank vừa phát sinh biến động số dư mới.</p>
                </div>
                <button type="button" class="btn-glass btn-sm preset-send-btn" data-preset="new_tx">Gửi thử</button>
              </article>

              <article class="preset-item">
                <div class="preset-info">
                  <div class="preset-title-row">
                    <strong>2. Nhắc lại sau 1 tiếng (quên ghi lý do)</strong>
                    <span class="badge-status badge-warn">NHẮC 1H</span>
                  </div>
                  <p>Mẫu Cron nhắc định kỳ mỗi 60 phút nếu vẫn còn giao dịch chưa gắn lý do.</p>
                </div>
                <button type="button" class="btn-glass btn-sm preset-send-btn" data-preset="hourly_reminder">Gửi thử</button>
              </article>

              <article class="preset-item">
                <div class="preset-info">
                  <div class="preset-title-row">
                    <strong>3. Biến động tiền vào (+500.000 ₫)</strong>
                    <span class="badge-status badge-in">TIỀN VÀO</span>
                  </div>
                  <p>Kiểm tra hiển thị thông báo thu nhập / chuyển khoản đến.</p>
                </div>
                <button type="button" class="btn-glass btn-sm preset-send-btn" data-preset="income">Gửi thử</button>
              </article>

              <article class="preset-item">
                <div class="preset-info">
                  <div class="preset-title-row">
                    <strong>4. Biến động tiền ra (-85.000 ₫)</strong>
                    <span class="badge-status badge-out">TIỀN RA</span>
                  </div>
                  <p>Kiểm tra hiển thị thông báo chi tiêu kèm deep link mở danh sách chưa phân loại.</p>
                </div>
                <button type="button" class="btn-glass btn-sm preset-send-btn" data-preset="expense">Gửi thử</button>
              </article>

              <article class="preset-item">
                <div class="preset-info">
                  <div class="preset-title-row">
                    <strong>5. Kiểm tra kết nối OneSignal</strong>
                    <span class="badge-status badge-neutral">PING</span>
                  </div>
                  <p>Gửi một thông báo test ngắn gọn xác nhận thiết bị đang nhận push bình thường.</p>
                </div>
                <button type="button" class="btn-glass btn-sm preset-send-btn" data-preset="connection_test">Gửi thử</button>
              </article>
            </div>
          </section>
        </div>

        <!-- Right: Sent Notification History -->
        <aside class="glass-panel notify-card" aria-labelledby="logsHeading">
          <div class="section-header">
            <div>
              <h2 id="logsHeading" class="section-title">Lịch sử thông báo đã gửi</h2>
              <p class="section-subtitle">Ghi nhận cả thông báo test thủ công và thông báo từ Cron Job</p>
            </div>
            <button type="button" id="refreshLogsBtn" class="btn-ghost btn-sm">Tải lại</button>
          </div>

          <div id="notifyLogsList" class="tx-list" aria-live="polite">
            <div class="tx-card skeleton" style="min-height: 4.5rem;"></div>
            <div class="tx-card skeleton" style="min-height: 4.5rem;"></div>
          </div>
        </aside>
      </main>
    </div>

    <div id="toastRegion" class="toast-region" aria-live="polite" aria-atomic="true"></div>
    <script defer src="assets/shell.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/shell.js'); ?>"></script>
    <script type="module" src="assets/notify-test.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/notify-test.js'); ?>"></script>
  </body>
</html>
