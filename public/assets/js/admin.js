// admin 模組（檢舉、申訴、管理員後台）的前端小功能；CSP 禁止 inline script，全部寫在這裡。
(function () {
  'use strict';

  // 取得表單內某個欄位目前的值（radio / checkbox / select / input）
  function fieldValues(form, name) {
    var els = form.querySelectorAll('[name="' + name + '"]');
    var values = [];
    Array.prototype.forEach.call(els, function (el) {
      if (el.type === 'radio' || el.type === 'checkbox') {
        if (el.checked) { values.push(el.value); }
      } else {
        values.push(el.value);
      }
    });
    return values;
  }

  // data-show-if="field:v1,v2|other:1"：任一條件成立就顯示（OR）
  function matches(form, expr) {
    return expr.split('|').some(function (cond) {
      var idx = cond.indexOf(':');
      if (idx < 0) { return false; }
      var name = cond.slice(0, idx).trim();
      var wanted = cond.slice(idx + 1).split(',').map(function (s) { return s.trim(); });
      return fieldValues(form, name).some(function (v) { return wanted.indexOf(v) >= 0; });
    });
  }

  function refresh(form) {
    Array.prototype.forEach.call(form.querySelectorAll('[data-show-if]'), function (el) {
      el.classList.toggle('is-hidden', !matches(form, el.getAttribute('data-show-if')));
    });
  }

  Array.prototype.forEach.call(document.querySelectorAll('form'), function (form) {
    if (!form.querySelector('[data-show-if]')) { return; }
    form.addEventListener('change', function () { refresh(form); });
    refresh(form);
  });

  // 點選清單項目帶入編號：<button data-fill-target="related_id" data-fill-value="5">
  document.addEventListener('click', function (ev) {
    var btn = ev.target instanceof Element ? ev.target.closest('[data-fill-target]') : null;
    if (!btn) { return; }
    var input = document.getElementById(btn.getAttribute('data-fill-target'));
    if (input) {
      input.value = btn.getAttribute('data-fill-value') || '';
      input.focus();
    }
  });

  // 字數計數：<textarea data-counter="id-of-span" maxlength="1000">
  Array.prototype.forEach.call(document.querySelectorAll('textarea[data-counter]'), function (ta) {
    var out = document.getElementById(ta.getAttribute('data-counter'));
    if (!out) { return; }
    var max = parseInt(ta.getAttribute('maxlength') || '0', 10);
    function update() {
      var len = Array.from(ta.value).length;
      out.textContent = '（' + len + (max ? ' / ' + max : '') + ' 字）';
      out.classList.toggle('over', max > 0 && len > max);
    }
    ta.addEventListener('input', update);
    update();
  });
})();
