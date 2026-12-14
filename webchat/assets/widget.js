/* Веб-чат apidcms — виджет посетителя.
 *
 * Без зависимостей и без CDN: скрипт отдаёт сам сайт (/chat/widget).
 * Всё живёт в Shadow DOM, поэтому CSS темы не ломает виджет и наоборот.
 * Ничего не опрашивается, пока посетитель не открыл чат.
 */
(function () {
  'use strict';

  var script = document.currentScript;
  var base = '/chat/';
  if (script && script.src) {
    base = script.src.replace(/widget(\?.*)?$/, '');
    if (base.charAt(base.length - 1) !== '/') { base += '/'; }
  }

  // CSS подставляет сервер в ответ /chat/widget (см. FrontChatController).
  var CSS = __WC_CSS__;

  var KEY_TOKEN = 'apidcms_chat_token';
  var KEY_CONFIG = 'apidcms_chat_config';
  var KEY_SEEN = 'apidcms_chat_seen';
  var KEY_CONSENT = 'apidcms_chat_consent';
  var DEFAULT_CONSENT_URL = '/consent';
  var DEFAULT_CONSENT_VERSION = '2026-12-14';
  var POLL_MS = 3000;
  var MAX_LEN = 2000;

  var state = {
    token: null,
    lastId: 0,
    seen: {},
    open: false,
    config: null,
    polling: false,
    sending: false,
    loading: false,
    consentGranted: false
  };

  function store(key, value) {
    try { window.localStorage.setItem(key, value); } catch (e) { /* приватный режим */ }
  }
  function load(key) {
    try { return window.localStorage.getItem(key); } catch (e) { return null; }
  }
  function drop(key) {
    try { window.localStorage.removeItem(key); } catch (e) { /* ignore */ }
  }
  function loadJson(key) {
    var raw = load(key);
    if (!raw) { return null; }
    try { return JSON.parse(raw); } catch (e) { return null; }
  }

  function api(path) {
    return fetch(base + 'api/' + path, { credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false }; }); });
  }
  function apiPost(path, data) {
    return fetch(base + 'api/' + path, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(data || {})
    }).then(function (r) { return r.json().catch(function () { return { ok: false }; }); });
  }

  // ------------------------------------------------------------------ разметка

  var host = document.createElement('div');
  host.setAttribute('data-apidcms-chat', '');
  var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;

  var style = document.createElement('style');
  style.textContent = CSS;
  root.appendChild(style);

  var bubble = document.createElement('button');
  bubble.type = 'button';
  bubble.className = 'wc-bubble';
  bubble.setAttribute('aria-label', 'Чат с поддержкой');
  bubble.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/></svg>';

  var badge = document.createElement('span');
  badge.className = 'wc-badge';
  badge.hidden = true;
  bubble.appendChild(badge);

  var panel = document.createElement('div');
  panel.className = 'wc-panel';
  panel.hidden = true;
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-label', 'Чат с поддержкой');
  panel.innerHTML =
    '<div class="wc-head">' +
      '<div class="wc-head-text"><div class="wc-title"></div><div class="wc-status"></div></div>' +
      '<button type="button" class="wc-close" aria-label="Закрыть">&times;</button>' +
    '</div>' +
    '<div class="wc-body" hidden></div>' +
    '<div class="wc-consent" hidden>' +
      '<label class="wc-consent-label">' +
        '<input type="checkbox" class="wc-consent-box">' +
        '<span class="wc-consent-text">Я даю согласие на обработку моих персональных данных на условиях ' +
          '<a class="wc-consent-link" href="/consent" target="_blank" rel="noopener">Согласия на обработку персональных данных</a> ' +
          '<span class="wc-consent-ver">(редакция ' + DEFAULT_CONSENT_VERSION + ')</span></span>' +
      '</label>' +
      '<button type="button" class="wc-consent-btn" disabled>Начать чат</button>' +
    '</div>' +
    '<form class="wc-form" hidden>' +
      '<textarea class="wc-input" rows="1" maxlength="' + MAX_LEN + '" placeholder="Напишите сообщение…"></textarea>' +
      '<button type="submit" class="wc-send" aria-label="Отправить">' +
        '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 21l21-9L2 3v7l15 2-15 2z"/></svg>' +
      '</button>' +
    '</form>';

  root.appendChild(panel);
  root.appendChild(bubble);

  var els = {
    title: panel.querySelector('.wc-title'),
    status: panel.querySelector('.wc-status'),
    body: panel.querySelector('.wc-body'),
    form: panel.querySelector('.wc-form'),
    input: panel.querySelector('.wc-input'),
    close: panel.querySelector('.wc-close'),
    consent: panel.querySelector('.wc-consent'),
    consentBox: panel.querySelector('.wc-consent-box'),
    consentBtn: panel.querySelector('.wc-consent-btn'),
    consentLink: panel.querySelector('.wc-consent-link'),
    consentVer: panel.querySelector('.wc-consent-ver')
  };

  function mount() {
    if (!document.body) { return setTimeout(mount, 50); }
    document.body.appendChild(host);
  }

  // ------------------------------------------------------------------ отрисовка

  function clearMessages() {
    els.body.innerHTML = '';
    state.seen = {};
    state.lastId = 0;
  }

  function addMessage(m, scroll) {
    // Ответ на send и опрос приходят почти одновременно: без этого набора
    // одно и то же сообщение рисуется дважды (гонка in-flight запроса).
    if (m.id && state.seen[m.id]) {
      if (typeof m.id === 'number' && m.id > state.lastId) { state.lastId = m.id; }
      return;
    }
    if (m.id) { state.seen[m.id] = true; }

    var row = document.createElement('div');
    row.className = 'wc-msg ' + (m.direction === 'out' ? 'wc-out' : 'wc-in');
    var text = document.createElement('div');
    text.className = 'wc-text';
    text.textContent = m.body;
    row.appendChild(text);
    els.body.appendChild(row);
    if (scroll !== false) { els.body.scrollTop = els.body.scrollHeight; }
    if (typeof m.id === 'number' && m.id > state.lastId) {
      state.lastId = m.id;
      store(KEY_SEEN, String(m.id));
    }
  }

  function addNotice(text) {
    if (!text) { return; }
    // Не дублируем одинаковую плашку: при обрыве связи ошибка приходит
    // на каждую попытку отправки и заваливает окно.
    var prev = els.body.lastElementChild;
    if (prev && prev.className === 'wc-notice' && prev.textContent === text) { return; }

    var note = document.createElement('div');
    note.className = 'wc-notice';
    note.textContent = text;
    els.body.appendChild(note);
  }

  /**
   * Применить настройки. Вызывается сразу при загрузке (из кеша) и после
   * ответа сервера — поэтому цвет и заголовок видны с первого кадра, а не
   * после первого сообщения.
   */
  // Цвет текста на акцентном фоне. Не порог «на глаз», а контраст по WCAG:
  // считаем оба варианта (белый и тёмный) и берём тот, что читается лучше.
  // Нужно потому, что акценты сайтов бывают светлыми (лайм #B8FA4F,
  // золото #d4a556) — там белый текст даёт контраст 2:1.
  function readableInk(hex) {
    var m = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(String(hex || '').trim());
    if (!m) { return '#ffffff'; }
    var h = m[1];
    if (h.length === 3) { h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2]; }
    var lin = function (c) { return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); };
    var L = 0.2126 * lin(parseInt(h.substr(0, 2), 16) / 255)
          + 0.7152 * lin(parseInt(h.substr(2, 2), 16) / 255)
          + 0.0722 * lin(parseInt(h.substr(4, 2), 16) / 255);
    var vsWhite = 1.05 / (L + 0.05);          // белый #fff
    var vsDark = (L + 0.05) / 0.064;          // тёмный #111827
    return vsDark > vsWhite ? '#111827' : '#ffffff';
  }

  function applyConfig(config) {
    if (!config || typeof config !== 'object') { return; }
    state.config = config;

    if (config.title) { els.title.textContent = config.title; }
    els.status.textContent = config.online ? 'на связи' : 'не в сети';
    els.status.className = 'wc-status ' + (config.online ? 'wc-online' : 'wc-offline');

    if (config.color) {
      host.style.setProperty('--wc-color', config.color);
      host.style.setProperty('--wc-ink', readableInk(config.color));
    }
    if (config.position === 'left') {
      host.classList.add('wc-left');
    } else {
      host.classList.remove('wc-left');
    }
    if (els.consentLink) {
      els.consentLink.setAttribute('href', config.consent_url || DEFAULT_CONSENT_URL);
    }
    if (els.consentVer) {
      els.consentVer.textContent = '(редакция ' + (config.consent_version || DEFAULT_CONSENT_VERSION) + ')';
    }
  }

  function consentVersion() {
    return (state.config && state.config.consent_version) || DEFAULT_CONSENT_VERSION;
  }

  function consentUrl() {
    return (state.config && state.config.consent_url) || DEFAULT_CONSENT_URL;
  }

  function consentRequired() {
    return !!(state.config && state.config.require_consent);
  }

  function isConsentValid() {
    var saved = loadJson(KEY_CONSENT);
    return !!(saved && saved.version === consentVersion());
  }

  function showConsentGate() {
    state.consentGranted = false;
    els.consent.hidden = false;
    els.body.hidden = true;
    els.form.hidden = true;
    els.consentBox.checked = false;
    els.consentBtn.disabled = true;
    els.consentLink.setAttribute('href', consentUrl());
    els.consentVer.textContent = '(редакция ' + consentVersion() + ')';
  }

  function refreshConfig() {
    return api('config').then(function (res) {
      if (!res || res.ok === false) { return; }
      applyConfig(res);
      store(KEY_CONFIG, JSON.stringify(res));
    }).catch(function () { /* работаем на кеше */ });
  }

  // ------------------------------------------------------------------ действия

  function ensureThread() {
    if (state.token) {
      return Promise.resolve(state.token);
    }
    var payload = { page: location.href, ref: document.referrer || '' };
    if (state.consentGranted) {
      payload.consent = true;
      payload.consent_version = consentVersion();
    }
    return apiPost('start', payload).then(function (res) {
      if (!res.ok || !res.token) {
        throw new Error(res.error || 'не удалось начать чат');
      }
      state.token = res.token;
      store(KEY_TOKEN, res.token);
      applyConfig(res);
      return res.token;
    });
  }

  function send(text) {
    if (state.sending || !text) { return; }
    if (consentRequired() && !state.consentGranted) { showConsentGate(); return; }
    state.sending = true;
    var btn = els.form.querySelector('.wc-send');
    if (btn) { btn.disabled = true; }

    ensureThread()
      .then(function () {
        return apiPost('send', { token: state.token, text: text });
      })
      .then(function (res) {
        if (res.expired) {
          drop(KEY_TOKEN);
          state.token = null;
          return send(text);
        }
        if (!res.ok) {
          throw new Error(res.error || 'сообщение не отправлено');
        }
        if (res.message) { addMessage(res.message); }
      })
      .catch(function (err) {
        addNotice(err.message || 'Сеть недоступна. Попробуйте ещё раз.');
      })
      .then(function () {
        state.sending = false;
        if (btn) { btn.disabled = false; }
      });
  }

  /**
   * Забрать сообщения. after=0 — вся история (при открытии), иначе только новые.
   */
  function poll(after) {
    if (!state.token) { return Promise.resolve(); }
    var from = (typeof after === 'number') ? after : state.lastId;

    return api('poll?token=' + encodeURIComponent(state.token) + '&after=' + from)
      .then(function (res) {
        if (!res || !res.ok) {
          if (res && res.expired) {
            state.token = null;
            drop(KEY_TOKEN);
          }
          return;
        }
        var incoming = res.messages || [];
        var unseenOut = 0;

        incoming.forEach(function (m) {
          addMessage(m);
          if (m.direction === 'out' && !state.open) { unseenOut++; }
        });

        if (unseenOut > 0) { showBadge(unseenOut); }
      })
      .catch(function () { /* тихо: следующий опрос */ });
  }

  function startPolling() {
    if (state.polling) { return; }
    state.polling = true;
    setInterval(function () {
      if (state.open) { poll(); }
    }, POLL_MS);
  }

  function showBadge(count) {
    badge.hidden = false;
    badge.textContent = count > 1 ? String(count) : '1';
  }
  function hideBadge() {
    badge.hidden = true;
  }

  function startChatView() {
    refreshConfig();
    if (state.token) {
      state.loading = true;
      poll(0).then(function () { state.loading = false; });
    } else {
      ensureThread()
        .then(function () { return poll(0); })
        .catch(function (err) {
          if (/соглас/i.test(err.message || '')) {
            drop(KEY_CONSENT);
            showConsentGate();
            return;
          }
          addNotice(err.message || 'Чат недоступен.');
        });
    }
    startPolling();
    els.input.focus();
  }

  function openWithConfig() {
    if (!state.token) { state.token = load(KEY_TOKEN); }
    if (consentRequired() && !isConsentValid()) {
      showConsentGate();
      return;
    }
    state.consentGranted = isConsentValid();
    els.consent.hidden = true;
    els.body.hidden = false;
    els.form.hidden = false;
    startChatView();
  }

  function open() {
    if (state.open) { return; }
    state.open = true;
    panel.hidden = false;
    bubble.hidden = true;   // иконка скрывается, пока окно открыто
    hideBadge();

    // История и приветствие — заново, чтобы не было дублей после переоткрытия.
    clearMessages();
    addNotice((state.config && state.config.greeting) || '');
    els.body.scrollTop = 0;

    // Config tells whether consent is required; wait for it when it is not cached.
    refreshConfig().then(openWithConfig);
  }

  function close() {
    state.open = false;
    panel.hidden = true;
    bubble.hidden = false;
  }

  // ------------------------------------------------------------------ события

  els.consentBox.addEventListener('change', function () {
    els.consentBtn.disabled = !els.consentBox.checked;
  });
  els.consentBtn.addEventListener('click', function () {
    if (!els.consentBox.checked) { return; }
    store(KEY_CONSENT, JSON.stringify({
      version: consentVersion(),
      url: consentUrl(),
      at: new Date().toISOString()
    }));
    state.consentGranted = true;
    els.consent.hidden = true;
    els.body.hidden = false;
    els.form.hidden = false;
    startChatView();
  });

  bubble.addEventListener('click', function () {
    if (state.open) { close(); } else { open(); }
  });
  els.close.addEventListener('click', close);

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && state.open) { close(); }
  });

  els.form.addEventListener('submit', function (e) {
    e.preventDefault();
    var text = els.input.value.trim();
    if (!text) { return; }
    els.input.value = '';
    els.input.style.height = 'auto';
    send(text);
  });

  els.input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey) {
      e.preventDefault();
      els.form.dispatchEvent(new Event('submit', { cancelable: true }));
    }
  });

  els.input.addEventListener('input', function () {
    els.input.style.height = 'auto';
    els.input.style.height = Math.min(els.input.scrollHeight, 120) + 'px';
  });

  // ------------------------------------------------------------------ старт

  // Кеш настроек — чтобы цвет и заголовок были верными с первого кадра,
  // а не после ответа сервера.
  var cached = loadJson(KEY_CONFIG);
  if (cached) { applyConfig(cached); }

  refreshConfig();
  mount();

  // Токен уже есть → узнать, не ответил ли оператор, пока посетитель
  // ходил по другим страницам. Один запрос на загрузку страницы.
  state.token = load(KEY_TOKEN);
  refreshConfig().then(function () {
    if (state.token && (!consentRequired() || isConsentValid())) {
      var seenId = parseInt(load(KEY_SEEN) || '0', 10) || 0;
      api('poll?token=' + encodeURIComponent(state.token) + '&after=' + seenId)
        .then(function (res) {
          if (!res || !res.ok) {
            if (res && res.expired) { state.token = null; drop(KEY_TOKEN); }
            return;
          }
          var count = (res.messages || []).filter(function (m) { return m.direction === 'out'; }).length;
          if (count > 0) { showBadge(count); }
        })
        .catch(function () { /* молча */ });
    }
  });
})();
