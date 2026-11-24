// orders 模組：下單表單互動、字數計算、防止重複送出、留言捲到最新、評價星等提示（CSP：不使用 inline script）
(function () {
  'use strict';

  // 字數計算：<textarea maxlength="…" data-counter>
  document.querySelectorAll('textarea[data-counter][maxlength]').forEach(function (el) {
    var max = parseInt(el.getAttribute('maxlength'), 10);
    var counter = document.createElement('span');
    counter.className = 'char-counter';
    counter.setAttribute('aria-live', 'polite');
    el.insertAdjacentElement('afterend', counter);
    var update = function () {
      var len = Array.from(el.value).length;
      counter.textContent = len + ' / ' + max;
      counter.classList.toggle('over', len > max);
    };
    el.addEventListener('input', update);
    update();
  });

  // 下單表單：依交易方式限制付款方式（面交付現只限面交、貨到付款只限物流），並切換交易備註提示
  var orderForm = document.querySelector('.order-form');
  if (orderForm) {
    var payment = orderForm.querySelector('select[name="payment_method"]');
    var tradeNote = orderForm.querySelector('textarea[name="trade_note"]');
    var syncTrade = function () {
      var checked = orderForm.querySelector('input[name="trade_method"]:checked');
      var method = checked ? checked.value : '';
      if (payment) {
        Array.prototype.forEach.call(payment.options, function (opt) {
          var requires = opt.getAttribute('data-requires') || '';
          opt.disabled = method !== '' && requires !== '' && requires !== method;
        });
        if (payment.selectedOptions.length && payment.selectedOptions[0].disabled) {
          payment.value = '';
        }
      }
      if (tradeNote && method) {
        var ph = tradeNote.getAttribute('data-placeholder-' + method);
        if (ph) {
          tradeNote.setAttribute('placeholder', ph);
        }
      }
    };
    orderForm.querySelectorAll('input[name="trade_method"]').forEach(function (r) {
      r.addEventListener('change', syncTrade);
    });
    syncTrade();
  }

  // <form data-once>：送出後停用按鈕，避免連點造成重複下單／重複留言
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-once') || ev.defaultPrevented) {
      return;
    }
    if (form.dataset.submitted === '1') {
      ev.preventDefault();
      return;
    }
    form.dataset.submitted = '1';
    window.setTimeout(function () {
      form.querySelectorAll('button[type="submit"]').forEach(function (b) {
        b.disabled = true;
      });
    }, 0);
  });

  // 用「上一頁」回到這頁時（瀏覽器快取），把按鈕恢復可用
  window.addEventListener('pageshow', function (ev) {
    if (!ev.persisted) {
      return;
    }
    document.querySelectorAll('form[data-once]').forEach(function (form) {
      delete form.dataset.submitted;
      form.querySelectorAll('button[type="submit"]').forEach(function (b) {
        b.disabled = false;
      });
    });
  });

  // 留言串捲到最新一則
  document.querySelectorAll('[data-scroll-bottom]').forEach(function (el) {
    el.scrollTop = el.scrollHeight;
  });

  // 評價星等文字提示
  var ratingText = document.querySelector('.rating-text');
  var ratingWords = { 1: '很差', 2: '不太好', 3: '普通', 4: '不錯', 5: '非常好' };
  var showRating = function () {
    var checked = document.querySelector('.rating-input input:checked');
    if (ratingText) {
      ratingText.textContent = checked ? '已選 ' + checked.value + ' 顆星（' + ratingWords[checked.value] + '）' : '請點選星星（1–5 顆）';
    }
  };
  document.querySelectorAll('.rating-input input').forEach(function (r) {
    r.addEventListener('change', showRating);
  });
  showRating();

  // 展開取消／婉拒表單時，游標移到原因欄位
  document.querySelectorAll('details.cancel-box').forEach(function (d) {
    d.addEventListener('toggle', function () {
      if (d.open) {
        var input = d.querySelector('input[name="reason"]');
        if (input) {
          input.focus();
        }
      }
    });
  });
})();
