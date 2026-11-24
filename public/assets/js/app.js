// 全站共用 JS（CSP 禁止 inline script，各模組的 JS 請另開檔案並以 render_header 的 'js' 選項載入）
(function () {
  'use strict';

  // <form data-confirm="確定要取消訂單嗎？"> 送出前確認
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (form instanceof HTMLFormElement && form.dataset.confirm) {
      if (!window.confirm(form.dataset.confirm)) {
        ev.preventDefault();
      }
    }
  });

  // 給模組 JS 使用：帶 CSRF token 的 fetch
  window.appFetch = function (url, options) {
    options = options || {};
    options.headers = options.headers || {};
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) {
      options.headers['X-CSRF-Token'] = meta.getAttribute('content');
    }
    options.headers['Accept'] = 'application/json';
    options.credentials = 'same-origin';
    return fetch(url, options).then(function (res) {
      return res.json().then(function (data) {
        return { status: res.status, data: data };
      });
    });
  };
})();
