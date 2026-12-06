(function () {
  'use strict';
  var C = window.RHR_IOT_ADMIN || {};

  function post(data) {
    var body = new URLSearchParams();
    data.nonce = C.nonce;
    Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
    return fetch(C.ajaxUrl, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    }).then(function (r) { return r.json(); });
  }

  function toast(msg, bad) {
    var t = document.createElement('div');
    t.className = 'rhr-toast' + (bad ? ' is-bad' : '');
    t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(function () { t.classList.add('show'); }, 10);
    setTimeout(function () { t.classList.remove('show'); setTimeout(function () { t.remove(); }, 300); }, 2600);
  }

  // ---- Courier check buttons (lists, order screens, metabox) ----
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('.rhr-courier-check') : null;
    if (!b) return;
    e.preventDefault();
    if (b.disabled) return;
    var mode = b.getAttribute('data-mode') || 'badge';
    var target = b.getAttribute('data-target') ? document.querySelector(b.getAttribute('data-target')) : b.closest('.rhr-cell-courier');
    var old = b.innerHTML;
    b.disabled = true;
    b.classList.add('is-loading');
    if (!b.classList.contains('rhr-recheck')) b.innerHTML = '<span class="rhr-spin"></span>' + (C.i18n ? C.i18n.checking : '…');
    post({
      action: 'rhr_iot_courier_check',
      phone: b.getAttribute('data-phone') || '',
      order: b.getAttribute('data-order') || 0,
      force: b.getAttribute('data-force') || '',
      mode: mode
    }).then(function (r) {
      if (r && r.success && target) { target.innerHTML = r.data.html; }
      else { b.innerHTML = old; b.disabled = false; b.classList.remove('is-loading'); toast((r && r.data && r.data.message) || 'Error', true); }
    }).catch(function () { b.innerHTML = old; b.disabled = false; b.classList.remove('is-loading'); toast('Network error', true); });
  });

  // ---- Orders list: load missing courier scores automatically (2 at a time) ----
  (function () {
    var cells = Array.prototype.slice.call(document.querySelectorAll('.rhr-courier-auto'));
    if (!cells.length) return;
    var running = 0;
    function next() {
      if (!cells.length) return;
      var cell = cells.shift();
      running++;
      post({ action: 'rhr_iot_courier_check', phone: cell.getAttribute('data-phone') || '', order: cell.getAttribute('data-order') || 0, mode: 'badge', auto: 1 })
        .then(function (r) {
          if (r && r.success) cell.innerHTML = r.data.html;
          else cell.innerHTML = (r && r.data && r.data.button ? r.data.button : '') + '<span class="rhr-cc rhr-cc-err" title="' + String((r && r.data && r.data.message) || 'Error').replace(/"/g, '&quot;') + '">!</span>';
        })
        .catch(function () { cell.innerHTML = '<span class="rhr-cc rhr-cc-err">Network</span>'; })
        .then(function () { cell.classList.remove('rhr-courier-auto'); running--; next(); });
    }
    next(); next();
  })();

  // ---- Courier tab checker form ----
  var form = document.getElementById('rhr-check-form');
  if (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var out = document.getElementById('rhr-check-result');
      var btn = form.querySelector('button[type="submit"]');
      var phone = document.getElementById('rhr-check-phone').value;
      out.innerHTML = '<div class="rhr-loading-card"><span class="rhr-spin"></span> Steadfast, Pathao, RedX চেক করা হচ্ছে…</div>';
      btn.disabled = true;
      post({ action: 'rhr_iot_courier_check', phone: phone, mode: 'full', force: document.getElementById('rhr-check-force').checked ? 1 : '' })
        .then(function (r) {
          btn.disabled = false;
          if (r && r.success) out.innerHTML = r.data.html;
          else out.innerHTML = '<div class="rhr-alert rhr-alert-err">' + ((r && r.data && r.data.message) || 'Error') + '</div>';
        }).catch(function () { btn.disabled = false; out.innerHTML = '<div class="rhr-alert rhr-alert-err">Network error</div>'; });
    });
  }

  // ---- Follow-up status (auto-save) ----
  document.addEventListener('change', function (e) {
    var sel = e.target;
    if (!sel.classList || !sel.classList.contains('rhr-follow')) return;
    var row = sel.closest('tr');
    post({ action: 'rhr_iot_lead_update', id: sel.getAttribute('data-id'), follow_status: sel.value }).then(function (r) {
      if (r && r.success) {
        toast(C.i18n ? C.i18n.saved : 'Saved');
        if (row) row.className = row.className.replace(/rhr-fsrow-\S+/, 'rhr-fsrow-' + sel.value);
      } else toast('Error', true);
    });
  });

  // ---- Notes ----
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('.rhr-save-note') : null;
    if (!b) return;
    var ta = b.parentNode.querySelector('textarea');
    b.disabled = true;
    post({ action: 'rhr_iot_lead_update', id: b.getAttribute('data-id'), note: ta.value }).then(function (r) {
      b.disabled = false;
      toast(r && r.success ? (C.i18n ? C.i18n.saved : 'Saved') : 'Error', !(r && r.success));
    });
  });

  // ---- Copy phone ----
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('.rhr-copy') : null;
    if (!b) return;
    e.preventDefault();
    var v = b.getAttribute('data-copy');
    var done = function () { toast(C.i18n ? C.i18n.copied : 'Copied'); };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(v).then(done);
    else { var i = document.createElement('input'); i.value = v; document.body.appendChild(i); i.select(); try { document.execCommand('copy'); done(); } catch (x) {} i.remove(); }
  });

  // ---- Select all + bulk confirm + delete confirm ----
  document.addEventListener('change', function (e) {
    if (!e.target.classList || !e.target.classList.contains('rhr-select-all')) return;
    var f = e.target.closest('form');
    Array.prototype.forEach.call(f.querySelectorAll('.rhr-cb'), function (c) { c.checked = e.target.checked; });
  });
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f.classList || !f.classList.contains('rhr-bulk-form')) return;
    var sel = f.querySelector('select[name="bulk"]');
    if (sel && sel.value === 'delete' && !window.confirm(C.i18n ? C.i18n.confirmDelete : 'Delete?')) e.preventDefault();
  });
  document.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('a[data-confirm]') : null;
    if (a && !window.confirm(C.i18n ? C.i18n.confirmDelete : 'Delete?')) e.preventDefault();
  });
}());
