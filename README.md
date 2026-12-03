# KN Finance (Bản PHP chuẩn cPanel)

Phiên bản **PHP thuần (không cần Composer, không cần Node.js, không cần tạo MySQL)** thiết kế riêng để nén và upload thẳng lên **cPanel Shared Hosting**.

Tính năng nổi bật:
- **SQLite (`pdo_sqlite`)** tự tạo database ngay trong `storage/kn-finance.sqlite` (được khóa chặn truy cập HTTP bằng 2 lớp `.htaccess`).
- **Tự động đồng bộ SePay API v2 mỗi khi reload trang** (chạy ngầm sau khi render dữ liệu cache nên trang mở tức thì; có cooldown chống vượt giới hạn 3 req/s khi F5 liên tục).
- **Khóa duy nhất 1 tài khoản ngân hàng** (ví dụ riêng `MBBank ••••1108`) qua `SEPAY_DEFAULT_BANK_ACCOUNT_ID` trong `.env`.
- **Giao diện Dark Mode + Candy Red Glassmorphism** responsive mọi thiết bị, font `Inter` + `Azeret Mono`.

---

## 1. Yêu cầu trên cPanel

- **PHP 8.0 trở lên** (8.0 / 8.1 / 8.2 / 8.3).
- Các extension mặc định có sẵn trên cPanel: `pdo_sqlite`, `curl`, `json`, `mbstring`.

---

## 2. Hướng dẫn Deploy lên cPanel (3 phút)

1. Chọn các file/thư mục ứng dụng tại thư mục gốc (`index.php`, `api.php`, `cron_sync_remind.php`, `manifest.webmanifest`, `sw.js`, `OneSignalSDKWorker.js`, `favicon.ico`, `.htaccess`, `.env.example`, `assets/`, `lib/`, `storage/`) nén thành file `.zip` (không cần nén `.agents/` hay `tests/`).
2. Mở **cPanel → File Manager**, vào `public_html/` (hoặc một thư mục con bất kỳ như `public_html/chi-tieu/`).
3. **Upload** file `.zip` và bấm **Extract**.
4. Bật **Settings → Show Hidden Files (dotfiles)** trong File Manager để thấy file `.htaccess` và `.env.example`.
5. Sao chép `.env.example` thành `.env`, bấm **Edit** và điền thông tin của bạn:
   ```env
   SEPAY_ENV=production
   SEPAY_API_KEY=<dán_api_token_từ_my.sepay.vn>
   SEPAY_DEFAULT_BANK_ACCOUNT_ID=6b05bb91-eed4-11f1-8895-0afffe87053b

   AUTO_SYNC_ON_RELOAD=1
   AUTO_SYNC_COOLDOWN_SECONDS=15
   AUTO_SYNC_DAYS=30
   ```
   - Lấy `SEPAY_API_KEY` tại: **my.sepay.vn → Cấu hình Công ty → API Access → + Thêm API**.
   - Nếu muốn kéo cả nhiều tài khoản thì để trống `SEPAY_DEFAULT_BANK_ACCOUNT_ID=`.
6. Đảm bảo thư mục `storage/` có quyền ghi (`0755`).
7. Truy cập tên miền của bạn (ví dụ `https://tenmiencuaban.com/`): ứng dụng sẽ tự động đồng bộ biến động số dư MBBank mỗi khi bạn mở hoặc tải lại trang!

### Kiểm tra bảo mật sau khi upload
Thử mở các URL sau trên trình duyệt — **bắt buộc đều phải trả `403 Forbidden`**:
- `https://tenmiencuaban.com/.env`
- `https://tenmiencuaban.com/storage/kn-finance.sqlite`
- `https://tenmiencuaban.com/lib/config.php`

*(Nếu host của bạn không chạy Apache hoặc bỏ qua `.htaccess`, hãy di chuyển file SQLite ra ngoài `public_html` bằng cách đặt `DB_PATH=/home/<cpanel_user>/kn-finance.sqlite` trong `.env`.)*

---

## 3. Chạy thử local bằng XAMPP / PHP CLI

```powershell
# Copy .env mẫu (nếu chưa có .env) và điền SEPAY_API_KEY
Copy-Item .env.example .env

# Chạy server PHP local
php -S 127.0.0.1:8080
```

Mở trình duyệt tại: `http://127.0.0.1:8080`

---

## 4. Chạy bộ kiểm thử tự động

```powershell
php tests/run_tests.php
```

---

## 5. Bật thông báo nhắc phân loại trên iPhone (OneSignal + Cron cPanel)

App tự động:
- Đồng bộ giao dịch MBBank mới nhất và **bắn thông báo tức thì** ngay khi có giao dịch mới chưa phân loại.
- **Nhắc lại mỗi 1 tiếng** (`REMIND_INTERVAL_MINUTES=60`) nếu bạn vẫn quên chưa ghi lý do chi tiêu.
- Chạm vào thông báo trên iPhone sẽ mở thẳng danh sách **`Chưa có lý do`**.

### Các bước cài đặt (miễn phí):
1. Đảm bảo web trên cPanel đã bật **HTTPS (AutoSSL)**.
2. Tạo App miễn phí tại [onesignal.com](https://onesignal.com) → chọn nền tảng **Web**, nhập `Site URL` là `https://tenmiencuaban.com`.
3. Vào **OneSignal → Settings → Keys & IDs**, copy **App ID** và **REST API Key** dán vào file `.env` trên cPanel:
   ```env
   APP_PUBLIC_URL=https://tenmiencuaban.com
   ONESIGNAL_APP_ID=<app_id>
   ONESIGNAL_REST_API_KEY=<rest_api_key>
   REMIND_INTERVAL_MINUTES=60
   ```
4. Trong **cPanel → Cron Jobs**, tạo 1 Cron Job chạy mỗi 2 phút:
   ```bash
   */2 * * * * /usr/local/bin/php /home/<cpanel_user>/public_html/cron_sync_remind.php >/dev/null 2>&1
   ```
5. Trên iPhone: mở `https://tenmiencuaban.com` bằng **Safari → Chia sẻ → Thêm vào Màn hình chính** → mở từ icon **KNF** → bấm nút **Bật TB** ở góc trên → chấp nhận thông báo. (Bấm lại nút **Đã bật TB** để gửi thử 1 thông báo ngay.)

---

## 6. Tài liệu tham chiếu

- Bắt đầu nhanh: https://developer.sepay.vn/vi/sepay-api/v2/bat-dau-nhanh
- Xác thực & Rate Limiting (3 req/s): https://developer.sepay.vn/vi/sepay-api/v2/xac-thuc
- Danh sách giao dịch: https://developer.sepay.vn/vi/sepay-api/v2/giao-dich/danh-sach
