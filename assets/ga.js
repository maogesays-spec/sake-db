// Google Analytics 4：只在正式網站載入（build-site.mjs 依 data/site.json 的 gaId 插入，GitHub 備份網站不插入）。
// 放在獨立檔案而不是 inline script，網站的 CSP 才能維持 script-src 只允許本站與 Google Tag Manager。
(function () {
  var s = document.currentScript, id = s && s.getAttribute('data-ga'), host = s && s.getAttribute('data-host');
  if (!id || !/^G-[A-Z0-9]{4,15}$/.test(id)) return;
  // 只在正式網域送資料（www 與否都算），本機測試、其他網域不送
  if (host && location.hostname.replace(/^www\./, '') !== host) return;
  // 店家登錄頁與聯絡頁含個人資料欄位，不送統計（app.js 換頁時也會切換這個開關）
  if (/\/(join|contact)\/?$/.test(location.pathname)) window['ga-disable-' + id] = true;
  window.dataLayer = window.dataLayer || [];
  window.gtag = function () { window.dataLayer.push(arguments); };
  window.gtag('js', new Date());
  window.gtag('config', id);
  var g = document.createElement('script');
  g.async = true;
  g.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(id);
  document.head.appendChild(g);
})();
