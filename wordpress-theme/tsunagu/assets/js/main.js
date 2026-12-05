/**
 * つなぐ依頼ページ - フロントスクリプト
 *  1) スクロール出現アニメ
 *  2) PDFドロップダウン（左ボタン）… 1件＝直接表示／2件以上＝リスト表示
 *  3) ポップアップ（右ボタン）… モーダルで説明文を表示（ページ遷移なし）
 * WordPress テーマ化後もそのまま流用できます。
 */
(function () {
  'use strict';

  // このファイルのURL（テーマ内のデータファイルの場所を求めるのに使う。読み込み中にしか取れないので最初に控える）
  var SCRIPT_SRC = (document.currentScript && document.currentScript.src) || '';

  /* ---------- 1) 出現アニメ ---------- */
  (function () {
    var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var targets = document.querySelectorAll('[data-reveal]');
    if (reduceMotion || !('IntersectionObserver' in window) || !targets.length) {
      targets.forEach(function (el) { el.classList.add('is-visible'); });
      return;
    }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-visible');
          io.unobserve(entry.target);
        }
      });
    }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });
    targets.forEach(function (el) { io.observe(el); });
  })();

  /* ---------- 2) PDFドロップダウン ---------- */
  var dropdowns = Array.prototype.slice.call(document.querySelectorAll('.pdf-dropdown'));

  function closePdfMenus(except) {
    dropdowns.forEach(function (dd) {
      if (dd === except) return;
      var m = dd.querySelector('.pdf-menu');
      var t = dd.querySelector('.pdf-trigger');
      if (m) m.hidden = true;
      if (t && t.hasAttribute('aria-expanded')) t.setAttribute('aria-expanded', 'false');
    });
  }

  function openPdf(link) {
    var href = link.getAttribute('href');
    if ((link.getAttribute('target') || '') === '_blank') window.open(href, '_blank', 'noopener');
    else window.location.href = href;
  }

  dropdowns.forEach(function (dd) {
    var trigger = dd.querySelector('.pdf-trigger');
    var menu = dd.querySelector('.pdf-menu');
    if (!trigger) return;
    var links = menu ? menu.querySelectorAll('a') : [];

    // 0〜1件：リスト不要 → クリックで直接表示
    if (links.length <= 1) {
      dd.classList.add('is-single');
      trigger.setAttribute('aria-haspopup', 'false');
      trigger.removeAttribute('aria-expanded');
      trigger.addEventListener('click', function () {
        if (links.length) openPdf(links[0]);
      });
      return;
    }

    // 2件以上：リストの開閉
    trigger.addEventListener('click', function (e) {
      e.stopPropagation();
      var willOpen = menu.hidden;
      closePdfMenus(dd);
      menu.hidden = !willOpen;
      trigger.setAttribute('aria-expanded', String(willOpen));
    });
    menu.addEventListener('click', function () {
      menu.hidden = true;
      trigger.setAttribute('aria-expanded', 'false');
    });
  });

  document.addEventListener('click', function () { closePdfMenus(); });

  /* ---------- 3) ポップアップ（モーダル） ---------- */
  var modal = document.getElementById('modal');
  if (modal) {
    var titleEl = modal.querySelector('.modal__title');
    var bodyEl = modal.querySelector('.modal__body');
    var closeBtn = modal.querySelector('.modal__close');
    var lastFocus = null;

    var openModal = function (title, html) {
      titleEl.textContent = title || '';
      bodyEl.innerHTML = html || '';
      modal.hidden = false;
      document.body.classList.add('is-locked');
      lastFocus = document.activeElement;
      if (closeBtn) closeBtn.focus();
    };
    var closeModal = function () {
      modal.hidden = true;
      document.body.classList.remove('is-locked');
      if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus();
    };

    document.querySelectorAll('.popup-trigger').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var src = document.getElementById(btn.getAttribute('data-popup') || '');
        openModal(btn.getAttribute('data-popup-title') || btn.textContent.trim(), src ? src.innerHTML : '');
      });
    });

    modal.addEventListener('click', function (e) {
      if (e.target.hasAttribute('data-close')) closeModal();
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' || e.key === 'Esc') {
        if (!modal.hidden) closeModal();
        closePdfMenus();
      }
    });
  }

  /* ---------- 4) TOPIC マーキー（ヘッダー内／カードの上の両方に対応） ---------- */
  (function () {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    document.querySelectorAll('.topics__track').forEach(function (track) {
      var items = Array.prototype.slice.call(track.children);
      if (!items.length) return;
      // シームレスなループのため、項目を1セット複製する
      items.forEach(function (li) {
        var clone = li.cloneNode(true);
        clone.setAttribute('aria-hidden', 'true');
        track.appendChild(clone);
      });
      track.classList.add('is-marquee');
    });
  })();

  /* ---------- 5) パスワード表示切替（ログイン画面） ---------- */
  document.querySelectorAll('.pass-toggle').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var input = btn.parentNode.querySelector('input');
      if (!input) return;
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.classList.toggle('is-on', show);
      btn.setAttribute('aria-pressed', String(show));
      btn.setAttribute('aria-label', show ? 'パスワードを隠す' : 'パスワードを表示');
    });
  });

  /* ---------- 6c) CF7 市区町村を選ぶ欄（最大5つ） ----------
     [text* buy-area class:cf7-area]   ← 今ある欄に class:cf7-area を足すだけ（[textarea] でも可）
     ・元の欄は隠し、「都道府県を選ぶ → 市区町村にチェック」の画面を出す。
       選んだ地域は元の欄に「福岡県福岡市東区、福岡県久留米市」の形で入るので、確認画面・メール・PDFはそのまま使える。
     ・選べる数は5つ。class:cf7-max-3 のように付けると変えられる。サーバー側（functions.php）でも数を確認する。
     ・政令市は「◯◯市（全域）」と区ごとの両方を選べる。
     ・市区町村データ：assets/data/municipalities.json（Geolonia 住所データ／CC BY 4.0 を加工） */
  (function () {
    var fields = document.querySelectorAll('form.wpcf7-form input.cf7-area, form.wpcf7-form textarea.cf7-area');
    if (!fields.length) return;
    var url = SCRIPT_SRC.replace(/js\/main\.js(\?[^#]*)?$/, 'data/municipalities.json$1');
    var dataPromise = null;
    function loadData() {
      if (!dataPromise) {
        dataPromise = fetch(url, { credentials: 'same-origin' }).then(function (r) {
          if (!r.ok) throw new Error('HTTP ' + r.status);
          return r.json();
        });
      }
      return dataPromise;
    }
    function el(tag, cls, text) {
      var e = document.createElement(tag);
      if (cls) e.className = cls;
      if (text != null) e.textContent = text;
      return e;
    }

    fields.forEach(function (input) {
      var form = input.form;
      var max = 5;
      Array.prototype.forEach.call(input.classList, function (c) { var m = c.match(/^cf7-max-(\d+)$/); if (m) max = parseInt(m[1], 10); });
      var required = input.getAttribute('aria-required') === 'true';
      var selected = input.value ? input.value.split(/[、,]\s*/).filter(Boolean) : [];
      var prefNames = [], prefMap = {};

      // 元の欄は隠す（readonly にしてブラウザの必須チェックの対象から外し、必須はこの画面の都道府県欄で知らせる）
      input.readOnly = true;
      input.tabIndex = -1;
      input.classList.add('cf7-area-source');

      var box = el('div', 'cf7-area-picker');
      var count = el('div', 'cf7-area-count');
      var chips = el('ul', 'cf7-area-chips');
      chips.setAttribute('aria-live', 'polite');
      var pref = el('select', 'cf7-area-pref');
      pref.setAttribute('aria-label', '都道府県');
      pref.appendChild(new Option('読み込み中…', ''));
      var list = el('div', 'cf7-area-list');
      list.hidden = true;
      var credit = el('span', 'cf7-area-credit', '市区町村データ：Geolonia 住所データ（CC BY 4.0）を加工して使用');
      box.appendChild(count); box.appendChild(chips); box.appendChild(pref); box.appendChild(list); box.appendChild(credit);
      var wrap = input.closest('.wpcf7-form-control-wrap') || input;
      wrap.parentNode.insertBefore(box, wrap.nextSibling);

      function option(value, label, cls) {
        var lab = el('label', 'cf7-area-opt' + (cls ? ' ' + cls : ''));
        var cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.value = value;
        lab.appendChild(cb);
        lab.appendChild(document.createTextNode(label));
        return lab;
      }
      function renderList() {
        list.innerHTML = '';
        var p = pref.value;
        list.hidden = !p;
        if (!p) return;
        (prefMap[p] || []).forEach(function (it) {
          if (typeof it === 'string') {
            list.appendChild(option(p + it, it));
          } else { // 政令市：[市名, [区…]]
            var g = el('div', 'cf7-area-city');
            g.appendChild(option(p + it[0] + '（全域）', it[0] + '（全域）', 'is-whole'));
            it[1].forEach(function (w) { g.appendChild(option(p + it[0] + w, w)); });
            list.appendChild(g);
          }
        });
        sync();
      }
      function commit() {
        input.value = selected.join('、');
        input.dispatchEvent(new Event('change', { bubbles: true }));
        sync();
      }
      function sync() {
        var off = input.disabled; // 切り替え欄で隠れているとき
        var full = selected.length >= max;
        pref.disabled = off;
        list.querySelectorAll('input[type=checkbox]').forEach(function (cb) {
          cb.checked = selected.indexOf(cb.value) !== -1;
          cb.disabled = off || (!cb.checked && full);
          cb.parentNode.classList.toggle('is-checked', cb.checked);
        });
        chips.innerHTML = '';
        selected.forEach(function (v) {
          var li = el('li', null);
          li.appendChild(el('span', null, v));
          var x = el('button', 'cf7-area-remove', '×');
          x.type = 'button';
          x.setAttribute('aria-label', v + ' を外す');
          x.addEventListener('click', function () {
            selected = selected.filter(function (s) { return s !== v; });
            commit();
          });
          li.appendChild(x);
          chips.appendChild(li);
        });
        count.textContent = selected.length
          ? '選択中 ' + selected.length + ' / ' + max + (full ? '（上限です。変えるときは × で外してください）' : '')
          : '最大' + max + 'つまで選べます。都道府県を選ぶと市区町村が出ます。';
        count.classList.toggle('is-full', full);
        pref.setCustomValidity(required && !off && !selected.length ? '市区町村を1つ以上選んでください。' : '');
      }

      list.addEventListener('change', function (e) {
        var cb = e.target;
        if (cb.type !== 'checkbox') return;
        if (cb.checked) {
          if (selected.length >= max) { cb.checked = false; return; }
          if (selected.indexOf(cb.value) === -1) selected.push(cb.value);
        } else {
          selected = selected.filter(function (s) { return s !== cb.value; });
        }
        commit();
      });
      pref.addEventListener('change', renderList);
      // 切り替え欄で表示・非表示が変わったとき（6a が入力の可否を変えた後）に状態を合わせる
      if (form) form.addEventListener('change', function () { setTimeout(sync, 0); });
      sync();

      loadData().then(function (data) {
        pref.innerHTML = '';
        pref.appendChild(new Option('都道府県を選んでください', ''));
        data.prefs.forEach(function (row) {
          prefNames.push(row[0]);
          prefMap[row[0]] = row[1];
          pref.appendChild(new Option(row[0], row[0]));
        });
        // 選択済みがあれば、最後に選んだ地域の都道府県を開いておく
        var last = selected[selected.length - 1] || '';
        prefNames.forEach(function (n) { if (last.indexOf(n) === 0) pref.value = n; });
        renderList();
      }).catch(function () {
        // データが読めないときは、元の入力欄をそのまま使えるように戻す
        box.remove();
        input.readOnly = false;
        input.tabIndex = 0;
        input.classList.remove('cf7-area-source');
      });
    });
  })();

  /* ---------- 6a) CF7 選んだ内容で表示する欄を切り替え ----------
     [checkbox* inquiry-type use_label_element exclusive class:cf7-switch "お問い合わせ" "お申し込み"]
     <div class="cf7-if cf7-if-お申し込み"> … </div>   ← 「お申し込み」を選んだときだけ表示
     ・クラス名「cf7-if-」の後ろは選択肢の文字と完全に同じにする（選択肢にスペースは入れない）
     ・隠れている欄は入力不可（disabled）にして送らない。名前を _cf7_hidden_fields で送り、
       サーバー側（functions.php）でその欄の必須チェックを外す */
  (function () {
    document.querySelectorAll('form.wpcf7-form').forEach(function (form) {
      var secs = form.querySelectorAll('.cf7-if');
      if (!secs.length) return;
      var store = document.createElement('input');
      store.type = 'hidden';
      store.name = '_cf7_hidden_fields';
      form.appendChild(store);
      function keysOf(sec) {
        var k = [];
        Array.prototype.forEach.call(sec.classList, function (c) { if (c.indexOf('cf7-if-') === 0) k.push(c.slice(7)); });
        return k;
      }
      function update() {
        var sel = [], hidden = {}, shown = {};
        form.querySelectorAll('.cf7-switch input:checked').forEach(function (el) { sel.push(el.value); });
        secs.forEach(function (sec) {
          var on = keysOf(sec).some(function (k) { return sel.indexOf(k) !== -1; });
          sec.hidden = !on;
          sec.querySelectorAll('input, select, textarea').forEach(function (el) {
            el.disabled = !on;
            if (el.name) (on ? shown : hidden)[el.name.replace(/\[\]$/, '')] = true;
          });
        });
        store.value = Object.keys(hidden).filter(function (n) { return !shown[n]; }).join(',');
      }
      form.addEventListener('change', function (e) {
        if (e.target.closest && e.target.closest('.cf7-switch')) update();
      });
      form.addEventListener('reset', function () { setTimeout(update, 0); });
      update();
    });
  })();

  /* ---------- 6) CF7 入力→確認→送信（確認画面の切替＋内容表示） ----------
     対応マークアップ（CF7フォーム内）:
       .cf7-input-screen   … 入力画面に表示する要素（複数可）
       .cf7-confirm-screen … 確認画面に表示する要素（複数可）
       .cf7-confirm-btn    … 「確認する」ボタン（type=button）
       .cf7-back-btn       … 「修正する」ボタン（type=button）
       .cf7c-list          … 入力内容の一覧を差し込む空要素
  ------------------------------------------------------------------- */
  (function () {
    function esc(s) {
      return String(s).replace(/[&<>"]/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
      });
    }
    function scrollToForm(form) {
      var top = form.getBoundingClientRect().top + window.pageYOffset - 24;
      window.scrollTo({ top: top < 0 ? 0 : top, behavior: 'smooth' });
    }
    function labelOf(p) {
      var t = '';
      for (var i = 0; i < p.childNodes.length; i++) {
        var node = p.childNodes[i];
        if (node.nodeType === 3) { t += node.textContent; }
        else if (node.nodeName === 'BR') { break; }
        else if (node.nodeType === 1) {
          if (node.querySelector && node.querySelector('input,textarea,select')) break;
          if (node.classList && node.classList.contains('cf7-req')) continue; // 「必須」マークは項目名に含めない
          t += node.textContent;
        }
      }
      return t.replace(/[\s　]+/g, ' ').replace(/[（(]必須[）)]/g, '').trim();
    }
    function optLabel(el) {
      var lab = el.closest ? el.closest('label') : null;
      return lab ? lab.textContent.trim() : el.value;
    }
    var TEXTISH = 'input[type=text],input[type=email],input[type=tel],input[type=url],input[type=number],input[type=date],textarea,select';
    // 市区町村ピッカーの操作用の欄（都道府県・チェック）は確認画面に出さない（選んだ結果は元の欄に入っている）
    function inPicker(el) { return !!(el.closest && el.closest('.cf7-area-picker')); }
    function valueOf(p) {
      var vals = [];
      p.querySelectorAll(TEXTISH).forEach(function (el) {
        if (inPicker(el)) return;
        if (!el.value || el.value.trim() === '') return;
        var v = el.value.trim();
        // 日付（2027-01-15）は「2027年1月15日」と表示
        var d = el.type === 'date' && v.match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (d) v = d[1] + '年' + parseInt(d[2], 10) + '月' + parseInt(d[3], 10) + '日';
        vals.push(v);
      });
      p.querySelectorAll('input[type=radio]:checked,input[type=checkbox]:checked').forEach(function (el) {
        if (inPicker(el)) return;
        vals.push(optLabel(el));
      });
      return vals.join(' / ');
    }
    // 入力欄の直後に置かれた単位表記（万円・円・㎡ など）を拾って確認画面にも表示する
    // CF7 は入力欄を <span class="wpcf7-form-control-wrap"> で包むので、単位の文字はその囲みの後ろにある
    function afterField(el) {
      var wrap = el.closest ? el.closest('.wpcf7-form-control-wrap') : null;
      return (wrap || el).nextSibling;
    }
    function unitOf(p) {
      var els = Array.prototype.filter.call(p.querySelectorAll(TEXTISH), function (el) { return !inPicker(el); });
      if (!els.length) return '';
      var node = afterField(els[els.length - 1]), t = '';
      while (node && node.nodeType === 3) { t += node.textContent; node = node.nextSibling; }
      var m = t.trim().match(/^(万円|円|万|㎡|m²|m|ｍ|平米|坪|%|％|年|カ月|ヶ月|日|件|人)/);
      return m ? m[1] : '';
    }
    // 添付欄（Drag & Drop の [mfile]）：アップロード済みのファイル名を返す
    // プラグインはアップロードが終わったファイルごとに hidden input（name="欄の名前[]"、value="フォルダ/ファイル名"）を足す
    function filesOf(node) {
      var input = node.querySelector('input[type=file]');
      var key = input ? (input.getAttribute('data-name') || input.name || '').replace(/\[\]$/, '') : '';
      var names = [];
      node.querySelectorAll('input[type=hidden]').forEach(function (h) {
        if (!h.value) return;
        if (key && h.name.replace(/\[\]$/, '') !== key) return;
        names.push(h.value.split('/').pop());
      });
      return names;
    }
    // 価格欄の単位を「万円」に統一（CF7本文が「円」のままでも表示を合わせる。既に万円なら何もしない）
    function normalizePriceUnits(form) {
      form.querySelectorAll('input[name*="price"]').forEach(function (el) {
        var node = afterField(el);
        while (node && node.nodeType === 3) {
          if (node.textContent.indexOf('円') !== -1 && node.textContent.indexOf('万円') === -1) {
            node.textContent = node.textContent.replace('円', '万円');
          }
          node = node.nextSibling;
        }
      });
    }
    function buildSummary(form) {
      // 見出し（h2〜h4）＋各項目を、フォームの並び順どおりに全て表示（未回答は「未回答」）
      var out = [], empty = 0;
      function walk(cont) {
        Array.prototype.forEach.call(cont.children, function (node) {
          if (node.hidden) return; // 選択で隠れている欄（.cf7-if）は確認画面に出さない
          var tag = node.nodeName;
          if (tag === 'H2' || tag === 'H3' || tag === 'H4') {
            out.push('<h4 class="cf7c-section">' + esc(node.textContent.trim()) + '</h4>');
          } else if (tag === 'DIV') {
            walk(node); // 切り替え欄（.cf7-if）や合計の枠（.cf7-total）の中の項目も並び順どおりに出す
          } else if (node.querySelector && node.querySelector('input[type=file]')) {
            // 添付欄：「添付ファイル｜2件（a.pdf、b.jpg）」、無ければ「未添付」
            var files = filesOf(node);
            if (!files.length) empty++;
            out.push('<div class="cf7c-row"><span class="cf7c-label">' + esc(labelOf(node) || '添付ファイル') + '</span><span class="cf7c-value' + (files.length ? '' : ' is-empty') + '">' + (files.length ? esc(files.length + '件（' + files.join('、') + '）') : '未添付') + '</span></div>');
          } else if (tag === 'P') {
            if (!node.querySelector('input:not([type=submit]):not([type=button]):not([type=hidden]), textarea, select')) return;
            var label = labelOf(node);
            var val = valueOf(node);
            if (!val) empty++;
            var unit = val ? unitOf(node) : '';
            out.push('<div class="cf7c-row"><span class="cf7c-label">' + esc(label) + '</span><span class="cf7c-value' + (val ? '' : ' is-empty') + '">' + (val ? esc(val) + (unit ? ' ' + esc(unit) : '') : '未回答') + '</span></div>');
          }
        });
      }
      form.querySelectorAll('.cf7-input-screen').forEach(walk);
      return { html: out.length ? out.join('') : '<p>入力内容がありません。</p>', empty: empty };
    }
    // 確認画面の先頭に「未回答が◯件あります」の注意喚起を表示
    function renderNotice(form, list, empty) {
      var box = form.querySelector('.cf7c-notice');
      if (!box) {
        box = document.createElement('div');
        box.className = 'cf7c-notice';
        list.parentNode.insertBefore(box, list);
      }
      if (empty > 0) {
        box.className = 'cf7c-notice is-warn';
        box.setAttribute('role', 'alert');
        box.innerHTML = '<span class="cf7c-notice__icon" aria-hidden="true">!</span>' +
          '<span class="cf7c-notice__text"><strong>未回答が ' + empty + ' 件あります。</strong>' +
          'このまま送信もできますが、内容をご確認のうえ、必要に応じて「修正する」から追記してください。</span>';
      } else {
        box.className = 'cf7c-notice is-ok';
        box.removeAttribute('role');
        box.innerHTML = '<span class="cf7c-notice__icon" aria-hidden="true">✓</span>' +
          '<span class="cf7c-notice__text">すべての項目にご回答いただいています。内容をご確認のうえ送信してください。</span>';
      }
    }

    // ステップ表示を n（1=入力 / 2=確認 / 3=送信）に更新
    // テーマの .formsteps と、本文に置いた場合の .cf7-steps（data-step）の両対応
    function setStep(form, n) {
      var page = form.closest('.formpage') || document;
      page.querySelectorAll('.formsteps__item').forEach(function (li, i) {
        li.classList.toggle('is-current', i === n - 1);
        li.classList.toggle('is-done', i < n - 1);
      });
      var scope = form.closest('.cf7-has-confirm') || page;
      scope.querySelectorAll('.cf7-step').forEach(function (el) {
        var s = parseInt(el.getAttribute('data-step'), 10);
        el.classList.toggle('is-active', s === n);
        el.classList.toggle('is-done', s < n);
      });
    }

    document.querySelectorAll('form.wpcf7-form').forEach(function (form) {
      var confirmBtn = form.querySelector('.cf7-confirm-btn');
      var backBtn = form.querySelector('.cf7-back-btn');
      var list = form.querySelector('.cf7c-list');
      if (!confirmBtn) return;

      normalizePriceUnits(form);

      // 必須項目：日本語メッセージ「この項目は必須です。」＋赤ハイライト
      var requireds = [];
      form.querySelectorAll('[aria-required="true"]').forEach(function (el) {
        if (el.type === 'radio' || el.type === 'checkbox') return;
        requireds.push(el);
        el.addEventListener('invalid', function () {
          if (el.validity.valueMissing) el.setCustomValidity('この項目は必須です。');
          else if (el.validity.typeMismatch) el.setCustomValidity('入力形式が正しくありません。');
          else el.setCustomValidity('');
          el.classList.add('is-invalid');
        });
        el.addEventListener('input', function () { el.setCustomValidity(''); el.classList.remove('is-invalid'); });
      });

      // 必須のチェックボックス（[checkbox*]）と同意欄（[acceptance]）：1つも選ばれていなければ先頭の欄でお知らせ
      // class:cf7-must を付けた同意欄も必須扱い（選択で隠れる同意欄は optional にしておき、表示中だけ必須にするため）
      var groups = [], conts = [];
      form.querySelectorAll('.wpcf7-checkbox.wpcf7-validates-as-required, .wpcf7-radio.wpcf7-validates-as-required, .wpcf7-acceptance:not(.optional), .cf7-must').forEach(function (el) {
        var g = el.closest('.wpcf7-acceptance, .wpcf7-checkbox, .wpcf7-radio') || el;
        if (conts.indexOf(g) === -1) conts.push(g);
      });
      conts.forEach(function (g) {
        var boxes = g.querySelectorAll('input[type=checkbox], input[type=radio]');
        if (!boxes.length) return;
        var msg = g.classList.contains('wpcf7-acceptance') ? '同意いただける場合はチェックを入れてください。' : 'いずれかを選択してください。';
        groups.push({ boxes: boxes, msg: msg });
        boxes.forEach(function (b) {
          b.addEventListener('change', function () { boxes[0].setCustomValidity(''); });
        });
      });

      confirmBtn.addEventListener('click', function () {
        groups.forEach(function (g) {
          // 隠れている（disabled の）欄はチェックしない
          var ok = g.boxes[0].disabled || Array.prototype.some.call(g.boxes, function (b) { return b.checked; });
          g.boxes[0].setCustomValidity(ok ? '' : g.msg);
        });
        // CF7必須（aria-required）を一時的にHTML5必須にしてブラウザ検証
        requireds.forEach(function (el) { el.required = true; });
        if (typeof form.reportValidity === 'function' && !form.reportValidity()) return;
        if (list) {
          var summary = buildSummary(form);
          list.innerHTML = summary.html;
          renderNotice(form, list, summary.empty);
        }
        form.classList.add('is-confirming');
        setStep(form, 2);
        // 確認画面では「修正する／送信する」ボタンが画面内（下部）に来るようスクロール
        var btns = form.querySelector('.cf7c-buttons.cf7-confirm-screen');
        if (btns) {
          var rect = btns.getBoundingClientRect();
          var target = rect.top + window.pageYOffset - (window.innerHeight - rect.height - 30);
          window.scrollTo({ top: target < 0 ? 0 : target, behavior: 'smooth' });
        } else {
          scrollToForm(form);
        }
      });

      if (backBtn) {
        backBtn.addEventListener('click', function () {
          form.classList.remove('is-confirming');
          setStep(form, 1);
          scrollToForm(form);
        });
      }
    });

    // 送信完了＝ステップ3。リダイレクト設定があれば遷移、無ければサンクス画面を表示
    document.addEventListener('wpcf7mailsent', function () {
      document.querySelectorAll('form.wpcf7-form').forEach(function (f) {
        f.classList.remove('is-confirming');
        setStep(f, 3);
        var page = f.closest('.formpage');
        if (!page) return;
        var redirect = page.getAttribute('data-redirect');
        if (redirect) { window.location.href = redirect; return; }
        var thanks = page.querySelector('.formpage__thanks');
        if (thanks) {
          var box = page.querySelector('.formpage__form');
          if (box) box.hidden = true;
          thanks.hidden = false;
          var top = page.getBoundingClientRect().top + window.pageYOffset - 24;
          window.scrollTo({ top: top < 0 ? 0 : top, behavior: 'smooth' });
        }
      });
    });
    ['wpcf7invalid', 'wpcf7spam', 'wpcf7mailfailed'].forEach(function (ev) {
      document.addEventListener(ev, function () {
        document.querySelectorAll('form.wpcf7-form.is-confirming').forEach(function (f) {
          f.classList.remove('is-confirming');
          setStep(f, 1);
        });
      });
    });
  })();

  /* ---------- 6b) CF7 合計金額の自動計算 ----------
     <div class="cf7-total">
       <p>年額合計（税別）<br>[text total-amount readonly class:cf7-total-input]</p>
       <p>導入費用（初回のみ・税別）<br>[text initial-fee readonly class:cf7-total-input class:cf7-initial-fee "50,000円"]</p>
     </div>
     ・チェックした選択肢の文字に含まれる「年額◯◯円」を足して表示する。
       「年額360,000円〜」のように「〜」付きが選ばれていれば、合計にも「〜」を付ける。
     ・キャンペーン欄（[checkbox … class:cf7-campaign]）にチェックがあるときは、
       選択肢の文字に「キャンペーン適用で0円」とあるものを0円で計算し、導入費用も「0円」にする。
     ・入力欄なので、金額は確認画面・メールにもそのまま載る（[total-amount] [initial-fee]）。 */
  (function () {
    function yen(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '円'; }
    document.querySelectorAll('form.wpcf7-form').forEach(function (form) {
      var out = form.querySelector('.cf7-total input:not(.cf7-initial-fee)');
      var fee = form.querySelector('input.cf7-initial-fee');
      if (!out) return;
      function calc() {
        var sum = 0, hit = false, from = false;
        var camp = !!form.querySelector('.cf7-campaign input:checked:not(:disabled)');
        form.querySelectorAll('input[type=checkbox]:checked:not(:disabled), input[type=radio]:checked:not(:disabled)').forEach(function (el) {
          var m = String(el.value).match(/年額\s*([\d,，]+)\s*円\s*([〜～~])?/);
          if (!m) return;
          hit = true;
          if (!(camp && /キャンペーン適用で0円/.test(el.value))) sum += parseInt(m[1].replace(/[,，]/g, ''), 10) || 0;
          if (m[2]) from = true;
        });
        out.value = hit ? yen(sum) + (from ? '〜' : '') : '';
        if (fee) fee.value = camp ? '0円（キャンペーン適用）' : fee.defaultValue;
      }
      form.addEventListener('change', calc);
      calc();
    });
  })();

  /* ---------- 8) ファイル添付エリア：枠内どこでもクリックで参照 ---------- */
  (function () {
    document.addEventListener('click', function (e) {
      var zone = e.target.closest ? e.target.closest('.codedropz-upload-handler') : null;
      if (!zone) return;
      // 参照ボタン・削除ボタン・リンク自体のクリックはそのまま通す
      if (e.target.closest('.cd-upload-btn, a, button, .dnd-upload-status, .remove-file, .dnd-icon-remove')) return;
      var btn = zone.querySelector('.cd-upload-btn, .wpcf7-drag-n-drop-file');
      if (btn) { e.preventDefault(); btn.click(); }
    });
  })();

  /* ---------- 7) ヘッダー ハンバーガー（スマホ） ---------- */
  (function () {
    var toggle = document.querySelector('.header-toggle');
    var nav = document.getElementById('header-nav');
    if (!toggle || !nav) return;
    function close() {
      nav.classList.remove('is-open');
      toggle.classList.remove('is-open');
      toggle.setAttribute('aria-expanded', 'false');
      toggle.setAttribute('aria-label', 'メニューを開く');
    }
    toggle.addEventListener('click', function (e) {
      e.stopPropagation();
      var open = !nav.classList.contains('is-open');
      nav.classList.toggle('is-open', open);
      toggle.classList.toggle('is-open', open);
      toggle.setAttribute('aria-expanded', String(open));
      toggle.setAttribute('aria-label', open ? 'メニューを閉じる' : 'メニューを開く');
    });
    document.addEventListener('click', function (e) {
      if (nav.classList.contains('is-open') && !nav.contains(e.target) && !toggle.contains(e.target)) close();
    });
    document.addEventListener('keydown', function (e) {
      if ((e.key === 'Escape' || e.key === 'Esc') && nav.classList.contains('is-open')) close();
    });
  })();

  /* ---------- 9) フッターの広告スライダー ----------
     表示枚数は CSS の --per（PC 3／スマホ 1）。登録数がそれ以下なら固定表示、
     超える場合のみ1枚ずつ自動送り。末尾に先頭の複製を足して切れ目なくループする。
     マウスを乗せている間・フォーカス中・タブが非表示の間は停止。 */
  (function () {
    var roots = document.querySelectorAll('.tsg-pickup');
    if (!roots.length) return;
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    roots.forEach(function (root) {
      var viewport = root.querySelector('.tsg-pickup__viewport');
      var track = root.querySelector('.tsg-pickup__track');
      if (!viewport || !track) return;
      var originals = Array.prototype.slice.call(track.children);
      var interval = parseInt(viewport.getAttribute('data-interval'), 10) || 4000;
      var timer = null, index = 0, per = 0, step = 0, hover = false;

      function perView() {
        return parseInt(getComputedStyle(root).getPropertyValue('--per'), 10) || 1;
      }
      function measure() {
        var gap = parseFloat(getComputedStyle(track).columnGap) || 0;
        step = originals[0].getBoundingClientRect().width + gap;
      }
      function setPos(animate) {
        track.style.transition = animate && !reduceMotion ? 'transform .6s ease' : 'none';
        track.style.transform = 'translateX(' + (-index * step) + 'px)';
      }
      function stop() { clearInterval(timer); timer = null; }
      function start() {
        if (timer || hover || document.hidden || !root.classList.contains('is-sliding')) return;
        timer = setInterval(next, interval);
      }
      function next() {
        index += 1;
        setPos(true);
        // 動きを抑える設定の場合は transitionend が来ないので、その場で先頭へ戻す
        if (reduceMotion && index >= originals.length) { index = 0; setPos(false); }
      }
      // 複製（先頭と同じ並び）まで送り切ったら、見た目を変えずに先頭位置へ戻す
      track.addEventListener('transitionend', function (e) {
        if (e.target !== track || index < originals.length) return;
        index = 0;
        setPos(false);
        void track.offsetWidth; // 次の送りでアニメーションが効くよう再計算させる
      });

      function build() {
        stop();
        track.querySelectorAll('.is-clone').forEach(function (c) { c.remove(); });
        index = 0;
        per = perView();
        var sliding = originals.length > per;
        root.classList.toggle('is-static', !sliding);
        root.classList.toggle('is-sliding', sliding);
        if (!sliding) { track.style.transition = 'none'; track.style.transform = ''; return; }
        for (var i = 0; i < per; i++) {
          var clone = originals[i].cloneNode(true);
          clone.classList.add('is-clone');
          clone.setAttribute('aria-hidden', 'true');
          clone.querySelectorAll('a').forEach(function (a) { a.setAttribute('tabindex', '-1'); });
          track.appendChild(clone);
        }
        measure();
        setPos(false);
        start();
      }

      root.addEventListener('mouseenter', function () { hover = true; stop(); });
      root.addEventListener('mouseleave', function () { hover = false; start(); });
      root.addEventListener('focusin', function () { hover = true; stop(); });
      root.addEventListener('focusout', function () { hover = false; start(); });
      document.addEventListener('visibilitychange', function () { if (document.hidden) stop(); else start(); });

      var resizeTimer = null;
      window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function () {
          if (perView() !== per) { build(); return; }
          if (root.classList.contains('is-sliding')) { measure(); setPos(false); }
        }, 150);
      });

      build();
    });
  })();
})();
