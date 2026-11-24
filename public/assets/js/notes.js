// 共筆分享（notes-price 模組）— CSP 禁止 inline script，所有互動寫在這裡
(function () {
  'use strict';

  // 說明欄字數計數：<textarea data-counter="計數元素 id" maxlength="2000">
  document.querySelectorAll('textarea[data-counter]').forEach(function (ta) {
    var counter = document.getElementById(ta.dataset.counter);
    if (!counter) {
      return;
    }
    var update = function () {
      counter.textContent = String(Array.from(ta.value).length);
    };
    ta.addEventListener('input', update);
    update();
  });

  // 外部連結即時提示：只接受 http:// 或 https://（伺服器端仍會再檢查一次）
  document.querySelectorAll('input[data-note-url]').forEach(function (input) {
    var group = input.closest('.form-group');
    var msg = group ? group.querySelector('.note-url-client-error') : null;
    var check = function () {
      var v = input.value.trim();
      var ok = v === '' || /^https?:\/\/[^\s/?#]+/i.test(v);
      if (msg) {
        msg.hidden = ok;
      }
      input.setAttribute('aria-invalid', ok ? 'false' : 'true');
    };
    input.addEventListener('input', check);
    input.addEventListener('blur', check);
  });
})();
