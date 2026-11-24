// listings 模組：上架表單的 ISBN 自動帶入、價格建議；搜尋頁排序自動送出。
// CSP 禁止 inline script，所有行為都在這裡以事件綁定。資料一律用 textContent 寫入（防 XSS）。
(function () {
  'use strict';

  function $(id) { return document.getElementById(id); }

  function formatPrice(n) {
    return 'NT$ ' + Number(n).toLocaleString('en-US');
  }

  function setStatus(el, type, text) {
    if (!el) { return; }
    el.className = 'lst-status' + (type ? ' alert alert-' + type : '');
    el.textContent = text || '';
  }

  // ---------- 搜尋頁：排序變更即送出 ----------
  document.querySelectorAll('select[data-autosubmit]').forEach(function (sel) {
    sel.addEventListener('change', function () {
      if (sel.form) {
        if (typeof sel.form.requestSubmit === 'function') { sel.form.requestSubmit(); } else { sel.form.submit(); }
      }
    });
  });

  // ---------- 上架／編輯表單 ----------
  var form = $('listing-form');
  if (!form || typeof window.appFetch !== 'function') { return; }

  var mode = form.dataset.mode || 'create';
  var isbnInput = $('isbn');
  var lookupBtn = $('isbn-lookup');
  var statusEl = $('isbn-status');
  var titleInput = $('title');
  var authorsInput = $('authors');
  var publisherInput = $('publisher');
  var coverBox = $('cover-preview');
  var sourceEl = $('bib-source');
  var conditionSel = $('condition_grade');
  var origInput = $('original_price');
  var suggestEl = $('price-suggestion');
  var lastBook = null; // 最近一次自動帶入的書目（判斷賣家是否修改）

  function currentIsbn() {
    return mode === 'edit' ? (form.dataset.isbn || '') : (isbnInput ? isbnInput.value.trim() : '');
  }

  function renderCover(url, title) {
    if (!coverBox) { return; }
    var old = coverBox.querySelector('.cover-lg');
    var node;
    if (url && /^https:\/\//i.test(url)) {
      node = document.createElement('img');
      node.className = 'cover-lg';
      node.src = url;
      node.alt = (title || '') + ' 封面';
      node.loading = 'lazy';
      node.referrerPolicy = 'no-referrer';
    } else {
      node = document.createElement('div');
      node.className = 'cover-lg cover-placeholder';
      node.setAttribute('aria-hidden', 'true');
      node.textContent = (title || '尚無封面').slice(0, 8);
    }
    if (old) { coverBox.replaceChild(node, old); } else { coverBox.insertBefore(node, coverBox.firstChild); }
  }

  function updateSourceLabel() {
    if (!sourceEl || !lastBook) { return; }
    var norm = function (s) { return String(s || '').replace(/\s+/g, ' ').trim(); };
    var same = norm(titleInput.value) === norm(lastBook.title) && norm(authorsInput.value) === norm(lastBook.authors);
    sourceEl.textContent = '書目來源：' + (same ? lastBook.source_label + '（自動帶入）' : '賣家手動填寫（已修改自動帶入的資料）');
  }

  function lookup() {
    var isbn = currentIsbn();
    if (!isbn) {
      setStatus(statusEl, 'warning', '請先輸入 ISBN');
      if (isbnInput) { isbnInput.focus(); }
      return;
    }
    var api = form.dataset.isbnApi;
    if (!api) { return; }
    lookupBtn.disabled = true;
    setStatus(statusEl, 'info', '查詢書目中…');
    window.appFetch(api + '?isbn=' + encodeURIComponent(isbn), { method: 'GET' })
      .then(function (res) {
        var data = res.data || {};
        if (res.status === 401) {
          setStatus(statusEl, 'error', '登入已逾時，請重新登入後再查詢');
          return;
        }
        if (data.ok && data.book) {
          var b = data.book;
          lastBook = b;
          if (isbnInput && b.isbn13) { isbnInput.value = b.isbn13; }
          titleInput.value = b.title || '';
          authorsInput.value = b.authors || '';
          publisherInput.value = b.publisher || '';
          renderCover(b.cover_url, b.title);
          updateSourceLabel();
          var from = '已從 ' + (b.source_label || '書目資料庫') + ' 帶入書目資料';
          if (b.needs_review) {
            setStatus(statusEl, 'warning', from + '，但書名是羅馬拼音，請改成實體書上的中文書名，並確認封面與版次。');
          } else {
            setStatus(statusEl, 'success', from + '，請對照實體書確認書名、封面與版次。');
          }
          var edition = $('edition');
          if (edition && !edition.value) { edition.focus(); }
          requestSuggestion();
        } else {
          lastBook = null;
          if (sourceEl) { sourceEl.textContent = ''; }
          setStatus(statusEl, res.status === 400 ? 'error' : 'warning', data.error || '查無書目資料，請手動填寫');
        }
      })
      .catch(function () {
        setStatus(statusEl, 'warning', '書目查詢服務暫時無法連線，請手動填寫書名、作者等資料（仍可正常上架）。');
      })
      .then(function () { lookupBtn.disabled = false; });
  }

  if (mode === 'create' && lookupBtn && isbnInput) {
    lookupBtn.addEventListener('click', function (ev) {
      ev.preventDefault(); // 有 JS 時改用 fetch；沒有 JS 時按鈕會送出表單由伺服器端帶入
      lookup();
    });
    isbnInput.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') {
        ev.preventDefault();
        lookup();
      }
    });
    [titleInput, authorsInput].forEach(function (el) {
      if (el) { el.addEventListener('input', updateSourceLabel); }
    });
  }

  // ---------- 價格建議（api/price.php 由 notes-price 模組提供；不存在或失敗時安靜略過） ----------
  var timer = null;
  var seq = 0;

  function renderSuggestion(s) {
    suggestEl.textContent = '';
    if (s && s.low != null && s.high != null) {
      suggestEl.appendChild(document.createTextNode('建議售價 '));
      var strong = document.createElement('strong');
      strong.textContent = formatPrice(s.low) + ' – ' + formatPrice(s.high);
      suggestEl.appendChild(strong);
      if (s.label) {
        var span = document.createElement('span');
        span.className = 'muted small';
        span.textContent = ' （' + s.label + '）';
        suggestEl.appendChild(span);
      }
    } else {
      var muted = document.createElement('span');
      muted.className = 'muted';
      muted.textContent = (s && s.label) ? s.label : '目前沒有足夠資料提供建議售價';
      suggestEl.appendChild(muted);
    }
  }

  function requestSuggestion() {
    var api = form.dataset.priceApi;
    var isbn = currentIsbn();
    var condition = conditionSel ? conditionSel.value : '';
    if (!api || !suggestEl || !isbn || !condition) { return; }
    var q = 'isbn=' + encodeURIComponent(isbn) + '&condition=' + encodeURIComponent(condition) +
      '&original_price=' + encodeURIComponent(origInput ? origInput.value.trim() : '');
    var mySeq = ++seq;
    suggestEl.classList.add('is-loading');
    window.appFetch(api + '?' + q, { method: 'GET' })
      .then(function (res) {
        if (mySeq !== seq) { return; }
        if (res.status === 200 && res.data && res.data.ok && res.data.suggestion) {
          renderSuggestion(res.data.suggestion);
        }
      })
      .catch(function () { /* 價格建議服務不存在或暫時失敗：保留伺服器端顯示的內容 */ })
      .then(function () { suggestEl.classList.remove('is-loading'); });
  }

  function scheduleSuggestion() {
    clearTimeout(timer);
    timer = setTimeout(requestSuggestion, 400);
  }

  if (isbnInput) { isbnInput.addEventListener('change', scheduleSuggestion); }
  if (conditionSel) { conditionSel.addEventListener('change', scheduleSuggestion); }
  if (origInput) {
    origInput.addEventListener('change', scheduleSuggestion);
    origInput.addEventListener('input', scheduleSuggestion);
  }
})();
