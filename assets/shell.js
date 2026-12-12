(function () {
  const THEME_KEY = 'knf_theme';

  function getSavedTheme() {
    try {
      const saved = localStorage.getItem(THEME_KEY);
      if (saved === 'dark' || saved === 'light') return saved;
    } catch {
      // ignore storage errors
    }
    return document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
  }

  function applyTheme(theme) {
    const next = theme === 'dark' ? 'dark' : 'light';
    document.documentElement.setAttribute('data-theme', next);
    try {
      localStorage.setItem(THEME_KEY, next);
    } catch {
      // ignore
    }
    const metaTheme = document.querySelector('meta[name="theme-color"]');
    if (metaTheme) metaTheme.setAttribute('content', next === 'dark' ? '#09090b' : '#f2f4f8');
    const metaScheme = document.querySelector('meta[name="color-scheme"]');
    if (metaScheme) metaScheme.setAttribute('content', next);

    const toggleBtns = document.querySelectorAll('[data-knf-theme-toggle]');
    toggleBtns.forEach((btn) => {
      btn.setAttribute('aria-label', next === 'dark' ? 'Chuyển sang giao diện Sáng' : 'Chuyển sang giao diện Tối');
      btn.title = next === 'dark' ? 'Chuyển sang giao diện Sáng' : 'Chuyển sang giao diện Tối';
      btn.textContent = next === 'dark' ? '☀️ Sáng' : '🌙 Tối';
    });
  }

  function toggleTheme() {
    const current = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    applyTheme(current === 'dark' ? 'light' : 'dark');
  }

  function getCurrentPage() {
    const path = window.location.pathname.split('/').pop() || 'index.php';
    return path === '' ? 'index.php' : path.toLowerCase();
  }

  function mountThemeToggleButton() {
    const headerActions = document.querySelector('.top-bar .header-actions');
    if (!headerActions || headerActions.querySelector('[data-knf-theme-toggle]')) return;

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn-glass btn-sm';
    btn.setAttribute('data-knf-theme-toggle', '1');
    btn.addEventListener('click', toggleTheme);
    headerActions.appendChild(btn);
  }

  function mountMobileBottomBar() {
    if (document.getElementById('knfMobileTabBar')) return;
    const page = getCurrentPage();

    const nav = document.createElement('nav');
    nav.id = 'knfMobileTabBar';
    nav.className = 'mobile-tab-bar';
    nav.setAttribute('aria-label', 'Điều hướng nhanh trên điện thoại');

    const tabs = [
      {
        href: 'index.php',
        label: 'Lịch',
        active: page === 'index.php',
        svg: '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
      },
      {
        href: 'savings.php',
        label: 'Tiết kiệm',
        active: page === 'savings.php',
        svg: '<path d="M19 5c-1.5 0-2.8 1.4-3 2-3.5-1.5-11-.3-11 5 0 1.8 0 3 2 4.5V20h4v-2h3v2h4v-4c1-.5 1.7-1 2-2h2v-4h-2c0-1-.5-1.5-1-2V5z"/>',
      },
      {
        href: 'paylater.php',
        label: 'Trả sau',
        active: page === 'paylater.php',
        svg: '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>',
      },
      {
        href: 'budgets.php',
        label: 'Ngân sách',
        active: page === 'budgets.php',
        svg: '<path d="M3 3v18h18"/><path d="M18 17V9M13 17V5M8 17v-3"/>',
      },
    ];

    for (const t of tabs) {
      const a = document.createElement('a');
      a.href = t.href;
      a.className = `mobile-tab-item${t.active ? ' active' : ''}`;
      a.innerHTML = `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${t.svg}</svg><span>${t.label}</span>`;
      nav.appendChild(a);
    }

    const isMoreActive = ['networth.php', 'debts.php', 'ai.php', 'notify-test.php'].includes(page);
    const moreBtn = document.createElement('button');
    moreBtn.type = 'button';
    moreBtn.className = `mobile-tab-item${isMoreActive ? ' active' : ''}`;
    moreBtn.setAttribute('aria-expanded', 'false');
    moreBtn.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/><circle cx="5" cy="12" r="1"/></svg><span>Thêm</span>';
    nav.appendChild(moreBtn);

    const sheet = document.createElement('div');
    sheet.id = 'knfMoreSheet';
    sheet.className = 'mobile-more-sheet hidden';
    sheet.innerHTML = `
      <a href="networth.php" class="mobile-sheet-link">📊 Tài sản ròng (Net Worth) &amp; Sao lưu</a>
      <a href="debts.php" class="mobile-sheet-link">📒 Sổ ghi nợ</a>
      <a href="ai.php" class="mobile-sheet-link">✨ Trợ lý AI Tài chính</a>
      <a href="api.php?route=/backup/sqlite" class="mobile-sheet-link">💾 Tải Backup Database (.sqlite)</a>
      <button type="button" class="mobile-sheet-link" data-knf-theme-toggle="1">🌙 Đổi giao diện Sáng / Tối</button>
    `;
    sheet.querySelector('[data-knf-theme-toggle]')?.addEventListener('click', () => {
      toggleTheme();
      sheet.classList.add('hidden');
      moreBtn.setAttribute('aria-expanded', 'false');
    });

    moreBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      const open = sheet.classList.toggle('hidden') === false;
      moreBtn.setAttribute('aria-expanded', String(open));
    });

    document.addEventListener('click', (e) => {
      if (!sheet.classList.contains('hidden') && !sheet.contains(e.target) && !moreBtn.contains(e.target)) {
        sheet.classList.add('hidden');
        moreBtn.setAttribute('aria-expanded', 'false');
      }
    });

    document.body.appendChild(sheet);
    document.body.appendChild(nav);
  }

  // Apply saved theme immediately to avoid flash
  applyTheme(getSavedTheme());

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => {
      mountThemeToggleButton();
      mountMobileBottomBar();
      applyTheme(getSavedTheme());
    });
  } else {
    mountThemeToggleButton();
    mountMobileBottomBar();
    applyTheme(getSavedTheme());
  }
})();
