(function () {
  'use strict';

  var API = 'php/api.php';
  var DEFAULT_SETTINGS = {
    site_name: 'Surel Kilat',
    tagline: 'Buat alamat email dalam hitungan detik untuk pendaftaran dan verifikasi, tanpa membagikan alamat email pribadi Anda.',
    logo_text: 'SK',
    accent: '#6366f1',
    default_expiry_minutes: 60,
    max_expiry_minutes: 1440,
    allow_custom: true,
    announcement: '',
    ad_header: '',
    ad_sidebar: '',
    ad_footer: '',
    footer_text: 'Surel Kilat — alamat email sementara untuk pendaftaran dan verifikasi tanpa spam.',
    seo_title: '',
    seo_description: '',
    og_image: ''
  };
  var FALLBACK_DOMAINS = [
    { id: 1, domain: 'kilatmail.example' },
    { id: 2, domain: 'surelsementara.example' },
    { id: 3, domain: 'inboxkilat.example' }
  ];
  var WORDS = ['bintang', 'senja', 'pagi', 'ombak', 'rusa', 'kancil', 'melati', 'anggrek', 'cendana', 'laras', 'bayu', 'embun', 'fajar', 'gita', 'hutan', 'intan', 'jati', 'kirana', 'langit', 'merpati'];

  var state = {
    settings: Object.assign({}, DEFAULT_SETTINGS),
    domains: FALLBACK_DOMAINS.slice(),
    demo: false,
    maintenance: false,
    address: '',
    token: '',
    expiresAt: 0,
    durationMinutes: 60,
    messages: [],
    demoFull: [],
    filter: 'all',
    sort: 'new',
    query: '',
    currentMessage: null,
    knownIds: null,
    loadingInbox: false,
    expiredNotified: false
  };

  function $(id) { return document.getElementById(id); }
  function escapeHtml(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function storageGet(key, fallback) {
    try {
      var raw = localStorage.getItem(key);
      return raw ? JSON.parse(raw) : fallback;
    } catch (e) { return fallback; }
  }
  function storageSet(key, value) {
    try { localStorage.setItem(key, JSON.stringify(value)); } catch (e) { /* abaikan */ }
  }
  function parseTime(value) {
    if (!value) return 0;
    if (typeof value === 'number') return value > 1e12 ? value : value * 1000;
    var text = String(value).trim();
    if (/^\d+$/.test(text)) {
      var num = Number(text);
      return num > 1e12 ? num : num * 1000;
    }
    var parsed = Date.parse(text.replace(' ', 'T'));
    return isNaN(parsed) ? 0 : parsed;
  }
  function formatDateTime(ms) {
    if (!ms) return '';
    try {
      return new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(ms));
    } catch (e) { return new Date(ms).toLocaleString(); }
  }
  function relativeTime(ms) {
    if (!ms) return '';
    var diff = Date.now() - ms;
    if (diff < 45000) return 'baru saja';
    var minutes = Math.floor(diff / 60000);
    if (minutes < 60) return minutes + ' menit lalu';
    var hours = Math.floor(minutes / 60);
    if (hours < 24) return hours + ' jam lalu';
    var days = Math.floor(hours / 24);
    if (days < 30) return days + ' hari lalu';
    return formatDateTime(ms);
  }
  function formatBytes(size) {
    var num = Number(size) || 0;
    if (num < 1024) return num + ' B';
    if (num < 1024 * 1024) return (num / 1024).toFixed(1).replace('.', ',') + ' KB';
    return (num / (1024 * 1024)).toFixed(1).replace('.', ',') + ' MB';
  }
  function toast(message, isError) {
    var wrap = $('toastWrap');
    var el = document.createElement('div');
    el.className = 'toast' + (isError ? ' error' : '');
    el.textContent = message;
    wrap.appendChild(el);
    setTimeout(function () {
      el.classList.add('out');
      setTimeout(function () { el.remove(); }, 320);
    }, 3200);
  }
  var confirmCallback = null;
  function askConfirm(title, text, callback) {
    $('confirmTitle').textContent = title;
    $('confirmText').textContent = text;
    confirmCallback = callback;
    $('confirmModal').hidden = false;
    $('confirmYes').focus();
  }
  function closeConfirm() {
    $('confirmModal').hidden = true;
    confirmCallback = null;
  }

  /* ---------- Pengaturan ---------- */
  function storedSettings() {
    var saved = storageGet('tempemail_settings', null);
    if (saved && typeof saved === 'object') {
      return saved.settings && typeof saved.settings === 'object' ? saved.settings : saved;
    }
    return null;
  }
  function renderAd(slotId, contentId, value) {
    var slot = $(slotId);
    var box = $(contentId);
    var text = value == null ? '' : String(value).trim();
    if (!text) { slot.hidden = true; box.textContent = ''; return; }
    if (text.indexOf('<') !== -1) box.innerHTML = text;
    else box.textContent = text;
    slot.hidden = false;
  }
  function applySettings() {
    var s = state.settings;
    var name = s.site_name || DEFAULT_SETTINGS.site_name;
    $('siteName').textContent = name;
    $('logoMark').textContent = String(s.logo_text || 'SK').slice(0, 3);
    $('taglineEl').textContent = s.tagline || DEFAULT_SETTINGS.tagline;
    $('footerText').textContent = s.footer_text || DEFAULT_SETTINGS.footer_text;
    var title = s.seo_title || (name + ' — Email Sementara Gratis');
    document.title = title;
    $('pageTitle').textContent = title;
    $('ogTitle').setAttribute('content', title);
    var desc = s.seo_description || s.tagline || DEFAULT_SETTINGS.tagline;
    $('metaDescription').setAttribute('content', desc);
    $('ogDescription').setAttribute('content', desc);
    if (s.og_image) $('ogImage').setAttribute('content', s.og_image);
    var accent = String(s.accent || '').trim();
    var named = { indigo: '#6366f1', violet: '#8b5cf6', biru: '#2563eb', teal: '#0f766e', rose: '#e11d63', oranye: '#ea580c' };
    if (named[accent.toLowerCase()]) accent = named[accent.toLowerCase()];
    if (/^#[0-9a-fA-F]{6}$/.test(accent)) {
      document.documentElement.style.setProperty('--accent', accent);
    }
    var announcement = String(s.announcement || '').trim();
    var banner = $('announcementBanner');
    banner.textContent = announcement;
    banner.hidden = !announcement;
    renderAd('adHeader', 'adHeaderContent', s.ad_header);
    renderAd('adSidebar', 'adSidebarContent', s.ad_sidebar);
    renderAd('adFooter', 'adFooterContent', s.ad_footer);
    $('customCard').hidden = s.allow_custom === false || s.allow_custom === 0 || s.allow_custom === '0';
    buildExpiryOptions();
    buildDomainOptions();
    document.querySelectorAll('[data-extend]').forEach(function (btn) {
      var minutes = Number(btn.getAttribute('data-extend'));
      btn.hidden = minutes > maxExpiry();
    });
  }
  function defaultExpiry() {
    var value = Number(state.settings.default_expiry_minutes) || 60;
    return Math.min(Math.max(value, 5), maxExpiry());
  }
  function maxExpiry() {
    return Number(state.settings.max_expiry_minutes) || 1440;
  }
  function buildExpiryOptions() {
    var select = $('expirySelect');
    var previous = select.value;
    var options = [10, 30, 60, 120, 360, 720, 1440].filter(function (m) { return m <= maxExpiry(); });
    if (options.indexOf(defaultExpiry()) === -1) options.push(defaultExpiry());
    options.sort(function (a, b) { return a - b; });
    select.textContent = '';
    options.forEach(function (minutes) {
      var opt = document.createElement('option');
      opt.value = String(minutes);
      opt.textContent = minutes < 60 ? minutes + ' menit'
        : minutes < 1440 ? (minutes / 60) + ' jam' : (minutes / 1440) + ' hari';
      select.appendChild(opt);
    });
    select.value = previous && options.indexOf(Number(previous)) !== -1 ? previous : String(defaultExpiry());
  }
  function buildDomainOptions() {
    var select = $('customDomain');
    var previous = select.value;
    select.textContent = '';
    state.domains.forEach(function (item) {
      var domain = typeof item === 'string' ? item : item.domain;
      if (!domain) return;
      var opt = document.createElement('option');
      opt.value = domain;
      opt.textContent = '@' + domain;
      select.appendChild(opt);
    });
    if (previous) select.value = previous;
  }

  /* ---------- Statistik pribadi, riwayat, favorit ---------- */
  function personalStats() {
    return storageGet('tempemail_stats', { created: 0, received: 0 });
  }
  function renderPersonalStats() {
    var stats = personalStats();
    $('statCreated').textContent = String(stats.created || 0);
    $('statReceived').textContent = String(stats.received || 0);
  }
  function countCreated() {
    var stats = personalStats();
    stats.created = (stats.created || 0) + 1;
    storageSet('tempemail_stats', stats);
    renderPersonalStats();
  }
  function countReceived(messages) {
    var seen = storageGet('tempemail_seen_ids', []);
    var seenSet = {};
    seen.forEach(function (id) { seenSet[id] = true; });
    var added = 0;
    messages.forEach(function (msg) {
      var key = state.address + '|' + msg.id;
      if (!seenSet[key]) { seenSet[key] = true; seen.push(key); added++; }
    });
    if (added) {
      storageSet('tempemail_seen_ids', seen.slice(-600));
      var stats = personalStats();
      stats.received = (stats.received || 0) + added;
      storageSet('tempemail_stats', stats);
      renderPersonalStats();
    }
  }
  function history() { return storageGet('tempemail_history', []); }
  function saveHistory(list) { storageSet('tempemail_history', list.slice(0, 30)); }
  function rememberAddress() {
    if (!state.address) return;
    var list = history();
    var existing = null;
    list = list.filter(function (item) {
      if (item.address === state.address) { existing = item; return false; }
      return true;
    });
    list.unshift({
      address: state.address,
      token: state.token,
      expires_at: state.expiresAt,
      duration_minutes: state.durationMinutes,
      demo: state.demo,
      favorite: existing ? !!existing.favorite : false,
      created_at: existing ? existing.created_at : Date.now()
    });
    saveHistory(list);
    storageSet('tempemail_current', {
      address: state.address, token: state.token, expires_at: state.expiresAt,
      duration_minutes: state.durationMinutes, demo: state.demo
    });
    renderHistory();
  }
  function isFavorite(address) {
    return history().some(function (item) { return item.address === address && item.favorite; });
  }
  function toggleFavorite(address) {
    var list = history();
    var found = false;
    list.forEach(function (item) {
      if (item.address === address) { item.favorite = !item.favorite; found = true; }
    });
    if (!found && address === state.address) {
      rememberAddress();
      list = history();
      list.forEach(function (item) { if (item.address === address) item.favorite = true; });
    }
    saveHistory(list);
    renderHistory();
    renderAddress();
    toast(isFavorite(address) ? 'Ditambahkan ke favorit.' : 'Dihapus dari favorit.');
  }
  function historyItemEl(item) {
    var row = document.createElement('div');
    row.className = 'history-item' + (item.address === state.address ? ' current' : '');
    var use = document.createElement('button');
    use.type = 'button';
    use.className = 'history-use';
    use.title = 'Pakai alamat ini lagi';
    var addr = document.createElement('span');
    addr.className = 'history-addr';
    addr.textContent = item.address;
    var meta = document.createElement('span');
    meta.className = 'history-meta';
    var expiry = parseTime(item.expires_at);
    meta.textContent = (item.demo ? 'Demo · ' : '') +
      (expiry && expiry < Date.now() ? 'sudah kedaluwarsa' : 'berlaku s.d. ' + formatDateTime(expiry));
    use.appendChild(addr);
    use.appendChild(meta);
    use.addEventListener('click', function () { reuseAddress(item); });
    var star = document.createElement('button');
    star.type = 'button';
    star.className = 'history-star' + (item.favorite ? ' active' : '');
    star.innerHTML = item.favorite ? '&#9733;' : '&#9734;';
    star.setAttribute('aria-label', item.favorite ? 'Hapus dari favorit' : 'Jadikan favorit');
    star.addEventListener('click', function () { toggleFavorite(item.address); });
    row.appendChild(use);
    row.appendChild(star);
    return row;
  }
  function renderHistory() {
    var list = history();
    var box = $('historyList');
    box.textContent = '';
    list.forEach(function (item) { box.appendChild(historyItemEl(item)); });
    $('historyEmpty').hidden = list.length > 0;
    var favorites = list.filter(function (item) { return item.favorite; });
    var favBox = $('favoritesList');
    favBox.textContent = '';
    favorites.forEach(function (item) { favBox.appendChild(historyItemEl(item)); });
    $('favoritesEmpty').hidden = favorites.length > 0;
  }

  /* ---------- Jaringan ---------- */
  function fetchJson(url, options, timeoutMs) {
    var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var timer = controller ? setTimeout(function () { controller.abort(); }, timeoutMs || 8000) : null;
    var opts = options || {};
    if (controller) opts.signal = controller.signal;
    return fetch(url, opts).then(function (response) {
      if (timer) clearTimeout(timer);
      return response.text().then(function (text) {
        var data = null;
        try { data = JSON.parse(text); } catch (e) { data = null; }
        if (!response.ok && !data) throw new Error('Server menjawab ' + response.status);
        if (!data) throw new Error('Jawaban server tidak dapat dibaca.');
        return data;
      });
    }).catch(function (error) {
      if (timer) clearTimeout(timer);
      throw error;
    });
  }
  function apiGet(params) {
    var query = Object.keys(params).map(function (key) {
      return encodeURIComponent(key) + '=' + encodeURIComponent(params[key] == null ? '' : params[key]);
    }).join('&');
    return fetchJson(API + '?' + query);
  }
  function apiPost(payload) {
    return fetchJson(API, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
  }

  /* ---------- Mode demo lokal ---------- */
  var demoData = null;
  function loadDemoData() {
    if (demoData) return Promise.resolve(demoData);
    return fetchJson('data/demo.json', null, 5000).then(function (data) {
      demoData = data;
      return data;
    }).catch(function () {
      demoData = { domains: FALLBACK_DOMAINS, messages: [] };
      return demoData;
    });
  }
  function freshDemoMessages() {
    return loadDemoData().then(function (data) {
      var now = Date.now();
      return (data.messages || []).map(function (msg, index) {
        var copy = JSON.parse(JSON.stringify(msg));
        copy.id = String(msg.id || ('demo-' + (index + 1)));
        copy.received_at = now - (Number(msg.minutes_ago) || 0) * 60000;
        copy.demo = true;
        return copy;
      });
    });
  }
  function saveDemoState() {
    storageSet('tempemail_demo_state', { address: state.address, messages: state.demoFull });
  }
  function loadDemoMessagesFor(address) {
    var saved = storageGet('tempemail_demo_state', null);
    if (saved && saved.address === address && Array.isArray(saved.messages)) {
      state.demoFull = saved.messages;
      return Promise.resolve();
    }
    return freshDemoMessages().then(function (messages) {
      state.demoFull = messages;
      saveDemoState();
    });
  }
  function setDemoMode(on) {
    state.demo = !!on;
    $('demoBadge').hidden = !state.demo;
    $('demoTag').hidden = !state.demo;
  }
  function randomUsername() {
    var word = WORDS[Math.floor(Math.random() * WORDS.length)];
    var word2 = WORDS[Math.floor(Math.random() * WORDS.length)];
    return word + '.' + word2 + Math.floor(10 + Math.random() * 990);
  }
  function createDemoAddress(username, domain, expiryMinutes) {
    var chosenDomain = domain || (state.domains[0] && state.domains[0].domain) || FALLBACK_DOMAINS[0].domain;
    state.address = (username || randomUsername()) + '@' + chosenDomain;
    state.token = 'demo';
    state.durationMinutes = expiryMinutes || defaultExpiry();
    state.expiresAt = Date.now() + state.durationMinutes * 60000;
    state.expiredNotified = false;
    state.knownIds = null;
    return loadDemoMessagesFor(state.address).then(function () {
      rememberAddress();
      renderAddress();
      renderInboxFromDemo();
    });
  }

  /* ---------- Alamat ---------- */
  function renderAddress() {
    $('currentAddress').textContent = state.address || 'Belum ada alamat';
    var fav = state.address && isFavorite(state.address);
    var btn = $('favCurrentBtn');
    btn.innerHTML = fav ? '&#9733;' : '&#9734;';
    btn.classList.toggle('active', !!fav);
    btn.setAttribute('aria-pressed', fav ? 'true' : 'false');
    updateCountdown();
  }
  function createAddress(options) {
    options = options || {};
    var expiry = options.expiry_minutes || defaultExpiry();
    if (state.demo) {
      return createDemoAddress(options.username, options.domain, expiry).then(function () {
        if (!options.silent) toast('Alamat demo baru dibuat: ' + state.address);
      });
    }
    var payload = { action: 'create_address', expiry_minutes: expiry };
    if (options.username) payload.username = options.username;
    if (options.domain) payload.domain = options.domain;
    return apiPost(payload).then(function (data) {
      if (!data.ok) throw { apiError: data.error || 'Alamat tidak dapat dibuat.' };
      state.address = data.address;
      state.token = data.token || '';
      state.expiresAt = parseTime(data.expires_at) || (Date.now() + expiry * 60000);
      state.durationMinutes = expiry;
      state.expiredNotified = false;
      state.knownIds = null;
      rememberAddress();
      renderAddress();
      state.messages = [];
      renderInbox();
      return fetchInbox(true);
    }).catch(function (error) {
      if (error && error.apiError) throw error;
      /* Server tidak terjangkau: beralih ke mode demo lokal. */
      setDemoMode(true);
      toast('Server tidak terjangkau. Beralih ke mode demo lokal.', true);
      return loadDemoData().then(function (data) {
        if (data.domains && data.domains.length) {
          state.domains = data.domains;
          buildDomainOptions();
        }
        return createDemoAddress(options.username, options.domain, expiry);
      });
    });
  }
  function reuseAddress(item) {
    if (item.address === state.address) { toast('Alamat ini sedang dipakai.'); return; }
    var wasDemo = state.demo;
    setDemoMode(!!item.demo);
    state.address = item.address;
    state.token = item.token || '';
    state.expiresAt = parseTime(item.expires_at);
    state.durationMinutes = item.duration_minutes || defaultExpiry();
    state.expiredNotified = false;
    state.knownIds = null;
    rememberAddress();
    renderAddress();
    state.messages = [];
    renderInbox();
    if (state.expiresAt && state.expiresAt < Date.now()) {
      toast('Alamat ini sudah kedaluwarsa. Perpanjang atau buat alamat baru.', true);
    } else {
      toast('Memakai alamat ' + state.address);
    }
    if (state.demo) {
      loadDemoMessagesFor(state.address).then(renderInboxFromDemo);
    } else {
      if (wasDemo) loadPublicStats();
      fetchInbox(true);
    }
    document.getElementById('kotak-masuk').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  function updateCountdown() {
    var el = $('expiryCountdown');
    var bar = $('expiryBar');
    if (!state.address || !state.expiresAt) {
      el.textContent = '--:--';
      bar.style.width = '0%';
      return;
    }
    var remaining = state.expiresAt - Date.now();
    if (remaining <= 0) {
      el.textContent = 'Kedaluwarsa';
      el.classList.add('expired');
      bar.style.width = '0%';
      if (!state.expiredNotified) {
        state.expiredNotified = true;
        toast('Alamat sudah kedaluwarsa. Buat alamat baru atau perpanjang.', true);
      }
      return;
    }
    el.classList.remove('expired');
    var totalSeconds = Math.floor(remaining / 1000);
    var hours = Math.floor(totalSeconds / 3600);
    var minutes = Math.floor((totalSeconds % 3600) / 60);
    var seconds = totalSeconds % 60;
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    el.textContent = hours > 0
      ? hours + ':' + pad(minutes) + ':' + pad(seconds)
      : pad(minutes) + ':' + pad(seconds);
    var total = Math.max(state.durationMinutes * 60000, remaining);
    bar.style.width = Math.min(100, Math.max(0, (remaining / total) * 100)) + '%';
  }
  function extendAddress(minutes) {
    if (!state.address) return;
    if (state.demo) {
      var cap = Date.now() + maxExpiry() * 60000;
      var base = Math.max(state.expiresAt, Date.now());
      var next = Math.min(base + minutes * 60000, cap);
      if (next <= state.expiresAt) {
        toast('Sudah mencapai batas masa berlaku maksimum.', true);
        return;
      }
      state.expiresAt = next;
      state.durationMinutes = Math.max(state.durationMinutes, Math.round((next - Date.now()) / 60000));
      state.expiredNotified = false;
      rememberAddress();
      renderAddress();
      toast('Masa berlaku diperpanjang ' + minutes + ' menit.');
      return;
    }
    apiPost({ action: 'extend', address: state.address, token: state.token, minutes: minutes })
      .then(function (data) {
        if (!data.ok) throw new Error(data.error || 'Perpanjangan gagal.');
        if (data.expires_at) state.expiresAt = parseTime(data.expires_at);
        else state.expiresAt = Math.max(state.expiresAt, Date.now()) + minutes * 60000;
        state.durationMinutes = Math.max(state.durationMinutes, Math.round((state.expiresAt - Date.now()) / 60000));
        state.expiredNotified = false;
        rememberAddress();
        renderAddress();
        toast('Masa berlaku diperpanjang ' + minutes + ' menit.');
      })
      .catch(function (error) { toast(error.message || 'Perpanjangan gagal.', true); });
  }

  /* ---------- Kotak masuk ---------- */
  function normalizeMessage(msg) {
    return {
      id: String(msg.id),
      from_name: msg.from_name || '',
      from_email: msg.from_email || '',
      subject: msg.subject || '(tanpa subjek)',
      preview: msg.preview || '',
      received_at: parseTime(msg.received_at),
      is_read: !!msg.is_read && msg.is_read !== '0',
      has_attachment: !!msg.has_attachment && msg.has_attachment !== '0',
      attachment_count: Number(msg.attachment_count) || (msg.attachments ? msg.attachments.length : 0),
      demo: !!msg.demo || state.demo
    };
  }
  function visibleMessages() {
    var list = state.messages.slice();
    var query = state.query.trim().toLowerCase();
    if (query) {
      list = list.filter(function (msg) {
        return (msg.from_name + ' ' + msg.from_email + ' ' + msg.subject + ' ' + msg.preview)
          .toLowerCase().indexOf(query) !== -1;
      });
    }
    if (state.filter === 'unread') list = list.filter(function (m) { return !m.is_read; });
    if (state.filter === 'read') list = list.filter(function (m) { return m.is_read; });
    list.sort(function (a, b) {
      return state.sort === 'old' ? a.received_at - b.received_at : b.received_at - a.received_at;
    });
    return list;
  }
  function renderInbox() {
    $('inboxSkeleton').hidden = true;
    var list = visibleMessages();
    var box = $('inboxList');
    box.textContent = '';
    var unread = state.messages.filter(function (m) { return !m.is_read; }).length;
    var badge = $('unreadBadge');
    badge.textContent = String(unread);
    badge.hidden = unread === 0;
    var empty = $('emptyState');
    empty.hidden = list.length > 0;
    if (!list.length) {
      if (state.query || state.filter !== 'all') {
        $('emptyTitle').textContent = 'Tidak ada email yang cocok';
        $('emptyText').textContent = 'Coba ubah kata pencarian atau saringan yang dipilih.';
      } else {
        $('emptyTitle').textContent = 'Belum ada email';
        $('emptyText').textContent = 'Email yang dikirim ke alamat Anda akan muncul di sini secara otomatis.';
      }
    }
    list.forEach(function (msg) {
      var item = document.createElement('button');
      item.type = 'button';
      item.className = 'mail-item' + (msg.is_read ? '' : ' unread');
      var sender = msg.from_name || msg.from_email || 'Pengirim tidak dikenal';
      var avatar = document.createElement('span');
      avatar.className = 'avatar';
      avatar.textContent = sender.trim().charAt(0).toUpperCase() || '?';
      var main = document.createElement('span');
      main.className = 'mail-main';
      var top = document.createElement('span');
      top.className = 'mail-top';
      var from = document.createElement('span');
      from.className = 'mail-from';
      from.textContent = sender;
      var time = document.createElement('span');
      time.className = 'mail-time';
      time.textContent = relativeTime(msg.received_at);
      time.title = formatDateTime(msg.received_at);
      top.appendChild(from);
      top.appendChild(time);
      var subject = document.createElement('span');
      subject.className = 'mail-subject';
      subject.style.display = 'block';
      subject.textContent = msg.subject;
      var preview = document.createElement('span');
      preview.className = 'mail-preview';
      preview.style.display = 'block';
      preview.textContent = msg.preview;
      var meta = document.createElement('span');
      meta.className = 'mail-meta';
      if (!msg.is_read) {
        var tag = document.createElement('span');
        tag.className = 'tag tag-unread';
        tag.textContent = 'Belum dibaca';
        meta.appendChild(tag);
      }
      if (msg.demo) {
        var demoTag = document.createElement('span');
        demoTag.className = 'tag tag-demo';
        demoTag.textContent = 'DEMO';
        meta.appendChild(demoTag);
      }
      if (msg.has_attachment || msg.attachment_count > 0) {
        var att = document.createElement('span');
        att.className = 'tag';
        att.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.4 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.2-9.19a4 4 0 0 1 5.65 5.66l-9.2 9.19a2 2 0 0 1-2.82-2.83l8.49-8.48"/></svg>';
        att.appendChild(document.createTextNode((msg.attachment_count || 1) + ' lampiran'));
        meta.appendChild(att);
      }
      main.appendChild(top);
      main.appendChild(subject);
      main.appendChild(preview);
      if (meta.childNodes.length) main.appendChild(meta);
      item.appendChild(avatar);
      item.appendChild(main);
      item.addEventListener('click', function () { openMessage(msg.id); });
      box.appendChild(item);
    });
  }
  function renderInboxFromDemo() {
    state.messages = state.demoFull.map(normalizeMessage);
    countReceived(state.messages);
    detectNewMail(state.messages);
    renderInbox();
  }
  function detectNewMail(messages) {
    if (state.query || state.filter !== 'all') return;
    var ids = messages.map(function (m) { return m.id; });
    if (state.knownIds === null) {
      state.knownIds = ids;
      return;
    }
    var fresh = messages.filter(function (m) {
      return state.knownIds.indexOf(m.id) === -1 && !m.is_read;
    });
    state.knownIds = ids;
    if (!fresh.length) return;
    toast(fresh.length === 1 ? 'Email baru dari ' + (fresh[0].from_name || fresh[0].from_email)
      : fresh.length + ' email baru masuk.');
    var prefs = storageGet('tempemail_prefs', {});
    if (prefs.sound) playSound();
    if (prefs.notif && 'Notification' in window && Notification.permission === 'granted') {
      try {
        new Notification('Email baru masuk', {
          body: (fresh[0].from_name || fresh[0].from_email) + ': ' + fresh[0].subject
        });
      } catch (e) { /* abaikan */ }
    }
  }
  function playSound() {
    try {
      var Ctx = window.AudioContext || window.webkitAudioContext;
      if (!Ctx) return;
      var ctx = new Ctx();
      var osc = ctx.createOscillator();
      var gain = ctx.createGain();
      osc.type = 'sine';
      osc.frequency.value = 880;
      gain.gain.setValueAtTime(0.12, ctx.currentTime);
      gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.35);
      osc.connect(gain);
      gain.connect(ctx.destination);
      osc.start();
      osc.stop(ctx.currentTime + 0.36);
    } catch (e) { /* abaikan */ }
  }
  function fetchInbox(manual) {
    if (!state.address || state.loadingInbox) return Promise.resolve();
    if (state.demo) {
      renderInboxFromDemo();
      return Promise.resolve();
    }
    state.loadingInbox = true;
    $('checkingIndicator').classList.add('on');
    return apiGet({
      action: 'inbox', address: state.address, token: state.token,
      q: state.query, filter: state.filter, sort: state.sort
    }).then(function (data) {
      if (!data.ok) throw new Error(data.error || 'Kotak masuk tidak dapat dimuat.');
      if (data.demo) setDemoMode(true);
      if (data.expires_at) {
        state.expiresAt = parseTime(data.expires_at) || state.expiresAt;
        updateCountdown();
      }
      state.messages = (data.messages || []).map(normalizeMessage);
      /* Saringan server dapat menyembunyikan sebagian; hitungan belum dibaca dari server. */
      countReceived(state.messages);
      detectNewMail(state.messages);
      renderInbox();
      if (typeof data.unread === 'number' && !state.query && state.filter === 'all') {
        $('unreadBadge').textContent = String(data.unread);
        $('unreadBadge').hidden = data.unread === 0;
      }
      if (manual) toast('Kotak masuk diperbarui.');
    }).catch(function (error) {
      $('inboxSkeleton').hidden = true;
      if (manual) toast(error.message || 'Gagal memeriksa kotak masuk.', true);
      if (!state.messages.length) renderInbox();
    }).then(function () {
      state.loadingInbox = false;
      $('checkingIndicator').classList.remove('on');
    });
  }

  /* ---------- Membuka email ---------- */
  function setMessageTab(tab) {
    document.querySelectorAll('[data-tab]').forEach(function (btn) {
      btn.classList.toggle('active', btn.getAttribute('data-tab') === tab);
    });
    $('msgHtmlFrame').hidden = tab !== 'html';
    $('msgText').hidden = tab !== 'text';
  }
  function renderMessageDetail(msg) {
    state.currentMessage = msg;
    $('msgSubject').textContent = msg.subject || '(tanpa subjek)';
    $('msgFrom').textContent = 'Dari: ' + (msg.from_name ? msg.from_name + ' <' + msg.from_email + '>' : msg.from_email);
    $('msgTime').textContent = formatDateTime(parseTime(msg.received_at)) +
      (state.demo ? ' · contoh demo' : '');
    var frame = $('msgHtmlFrame');
    if (msg.body_html) {
      frame.srcdoc = msg.body_html;
    } else {
      frame.srcdoc = '<pre style="font-family:system-ui,sans-serif;white-space:pre-wrap;padding:16px;color:#1e293b">'
        + escapeHtml(msg.body_text || '') + '</pre>';
    }
    $('msgText').textContent = msg.body_text || '(tidak ada versi teks)';
    setMessageTab(msg.body_html ? 'html' : 'text');
    var list = $('attachmentsList');
    list.textContent = '';
    (msg.attachments || []).forEach(function (att) {
      var row = document.createElement('div');
      row.className = 'attach-item';
      row.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.4 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.2-9.19a4 4 0 0 1 5.65 5.66l-9.2 9.19a2 2 0 0 1-2.82-2.83l8.49-8.48"/></svg>';
      var name = document.createElement('span');
      name.className = 'attach-name';
      name.textContent = att.filename || 'lampiran';
      var size = document.createElement('span');
      size.className = 'attach-size';
      size.textContent = formatBytes(att.size) + (att.mime ? ' · ' + att.mime : '');
      name.appendChild(size);
      var download = document.createElement('button');
      download.type = 'button';
      download.className = 'btn btn-sm btn-soft';
      download.textContent = 'Unduh';
      download.addEventListener('click', function () { downloadAttachment(att); });
      row.appendChild(name);
      row.appendChild(download);
      list.appendChild(row);
    });
    updateToggleReadLabel();
    $('messageModal').hidden = false;
  }
  function updateToggleReadLabel() {
    var msg = state.currentMessage;
    if (!msg) return;
    var summary = state.messages.filter(function (m) { return m.id === String(msg.id); })[0];
    var isRead = summary ? summary.is_read : !!msg.is_read;
    $('msgToggleReadBtn').textContent = isRead ? 'Tandai Belum Dibaca' : 'Tandai Sudah Dibaca';
  }
  function openMessage(id) {
    if (state.demo) {
      var found = state.demoFull.filter(function (m) { return String(m.id) === String(id); })[0];
      if (!found) { toast('Email contoh tidak ditemukan.', true); return; }
      renderMessageDetail(JSON.parse(JSON.stringify(found)));
      setReadState(id, true, true);
      return;
    }
    $('msgSubject').textContent = 'Memuat…';
    $('msgFrom').textContent = '';
    $('msgTime').textContent = '';
    $('attachmentsList').textContent = '';
    $('messageModal').hidden = false;
    apiGet({ action: 'message', id: id, address: state.address, token: state.token })
      .then(function (data) {
        if (!data.ok || !data.message) throw new Error(data.error || 'Email tidak dapat dibuka.');
        renderMessageDetail(data.message);
        setReadState(id, true, true);
      })
      .catch(function (error) {
        $('messageModal').hidden = true;
        toast(error.message || 'Email tidak dapat dibuka.', true);
      });
  }
  function setReadState(id, read, silent) {
    state.messages.forEach(function (m) { if (m.id === String(id)) m.is_read = read; });
    renderInbox();
    updateToggleReadLabel();
    if (state.demo) {
      state.demoFull.forEach(function (m) { if (String(m.id) === String(id)) m.is_read = read; });
      saveDemoState();
      if (!silent) toast(read ? 'Ditandai sudah dibaca.' : 'Ditandai belum dibaca.');
      return;
    }
    apiPost({ action: 'mark_read', id: id, address: state.address, token: state.token, read: read })
      .then(function (data) {
        if (!data.ok) throw new Error(data.error || 'Gagal mengubah status baca.');
        if (!silent) toast(read ? 'Ditandai sudah dibaca.' : 'Ditandai belum dibaca.');
      })
      .catch(function (error) { toast(error.message || 'Gagal mengubah status baca.', true); });
  }
  function deleteMessage(id) {
    if (state.demo) {
      state.demoFull = state.demoFull.filter(function (m) { return String(m.id) !== String(id); });
      saveDemoState();
      $('messageModal').hidden = true;
      renderInboxFromDemo();
      toast('Email dihapus.');
      return;
    }
    apiPost({ action: 'delete_message', id: id, address: state.address, token: state.token })
      .then(function (data) {
        if (!data.ok) throw new Error(data.error || 'Email gagal dihapus.');
        state.messages = state.messages.filter(function (m) { return m.id !== String(id); });
        $('messageModal').hidden = true;
        renderInbox();
        toast('Email dihapus.');
      })
      .catch(function (error) { toast(error.message || 'Email gagal dihapus.', true); });
  }
  function downloadAttachment(att) {
    if (state.demo) {
      var content = att.content_text || ('Lampiran contoh demo: ' + (att.filename || 'lampiran') + '\n');
      var blob = new Blob([content], { type: att.mime || 'text/plain' });
      var url = URL.createObjectURL(blob);
      var link = document.createElement('a');
      link.href = url;
      link.download = att.filename || 'lampiran.txt';
      document.body.appendChild(link);
      link.click();
      link.remove();
      setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
      toast('Lampiran contoh diunduh.');
      return;
    }
    var target = API + '?action=attachment&id=' + encodeURIComponent(att.id)
      + '&address=' + encodeURIComponent(state.address)
      + '&token=' + encodeURIComponent(state.token);
    window.open(target, '_blank', 'noopener');
  }

  /* ---------- Statistik publik ---------- */
  function loadPublicStats() {
    if (state.demo) { $('publicStats').hidden = true; return; }
    apiGet({ action: 'stats' }).then(function (data) {
      if (!data.ok) return;
      $('statPublicAddresses').textContent = Number(data.addresses_total || 0).toLocaleString('id-ID');
      $('statPublicMessages').textContent = Number(data.messages_total || 0).toLocaleString('id-ID');
      $('statPublicDomains').textContent = Number(data.domains_total || 0).toLocaleString('id-ID');
      $('publicStats').hidden = false;
    }).catch(function () { $('publicStats').hidden = true; });
  }

  /* ---------- Salin, bagikan, QR ---------- */
  function copyText(text, message) {
    function done() { toast(message || 'Alamat disalin ke papan klip.'); }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done).catch(function () { fallbackCopy(text, done); });
    } else {
      fallbackCopy(text, done);
    }
  }
  function fallbackCopy(text, done) {
    var area = document.createElement('textarea');
    area.value = text;
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    try { document.execCommand('copy'); done(); }
    catch (e) { toast('Gagal menyalin. Salin alamat secara manual.', true); }
    area.remove();
  }

  /* ---------- Peristiwa ---------- */
  function bindEvents() {
    $('copyBtn').addEventListener('click', function () {
      if (state.address) copyText(state.address);
    });
    $('newAddressBtn').addEventListener('click', function () {
      var btn = $('newAddressBtn');
      btn.disabled = true;
      createAddress({ expiry_minutes: defaultExpiry() })
        .then(function () { countCreated(); })
        .catch(function (error) { toast((error && error.apiError) || 'Alamat baru gagal dibuat.', true); })
        .then(function () { btn.disabled = false; });
    });
    $('qrBtn').addEventListener('click', function () {
      if (!state.address) return;
      $('qrImg').src = 'https://api.qrserver.com/v1/create-qr-code/?size=180x180&data='
        + encodeURIComponent(state.address);
      $('qrAddress').textContent = state.address;
      $('qrModal').hidden = false;
    });
    $('qrClose').addEventListener('click', function () { $('qrModal').hidden = true; });
    $('qrCopyBtn').addEventListener('click', function () { copyText(state.address); });
    $('shareBtn').addEventListener('click', function () {
      if (!state.address) return;
      if (navigator.share) {
        navigator.share({
          title: state.settings.site_name || 'Email Sementara',
          text: 'Alamat email sementara saya: ' + state.address
        }).catch(function () { /* dibatalkan pengguna */ });
      } else {
        copyText(state.address, 'Fitur bagikan tidak tersedia, alamat disalin.');
      }
    });
    $('favCurrentBtn').addEventListener('click', function () {
      if (state.address) toggleFavorite(state.address);
    });
    document.querySelectorAll('[data-extend]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        extendAddress(Number(btn.getAttribute('data-extend')));
      });
    });
    $('customForm').addEventListener('submit', function (event) {
      event.preventDefault();
      var username = $('customUsername').value.trim().toLowerCase();
      var domain = $('customDomain').value;
      var expiry = Number($('expirySelect').value) || defaultExpiry();
      var errorBox = $('customError');
      function fail(text) { errorBox.textContent = text; errorBox.hidden = false; }
      errorBox.hidden = true;
      if (!/^[a-z0-9][a-z0-9._-]{1,28}[a-z0-9]$/.test(username) && !/^[a-z0-9]{3,30}$/.test(username)) {
        fail('Nama pengguna harus 3-30 karakter: huruf kecil, angka, titik, garis bawah, atau tanda hubung.');
        return;
      }
      if (!domain) { fail('Belum ada domain yang tersedia.'); return; }
      var btn = $('createCustomBtn');
      btn.disabled = true;
      createAddress({ username: username, domain: domain, expiry_minutes: expiry })
        .then(function () {
          countCreated();
          toast('Alamat ' + state.address + ' berhasil dibuat.');
          document.getElementById('kotak-masuk').scrollIntoView({ behavior: 'smooth' });
        })
        .catch(function (error) { fail((error && error.apiError) || 'Alamat tidak dapat dibuat, mungkin nama sudah dipakai.'); })
        .then(function () { btn.disabled = false; });
    });
    $('refreshBtn').addEventListener('click', function () { fetchInbox(true); });
    $('deleteAllBtn').addEventListener('click', function () {
      if (!state.messages.length) { toast('Kotak masuk sudah kosong.'); return; }
      askConfirm('Hapus semua email?', 'Semua email di alamat ini akan dihapus permanen.', function () {
        if (state.demo) {
          state.demoFull = [];
          saveDemoState();
          renderInboxFromDemo();
          toast('Semua email contoh dihapus.');
          return;
        }
        apiPost({ action: 'delete_all', address: state.address, token: state.token })
          .then(function (data) {
            if (!data.ok) throw new Error(data.error || 'Gagal menghapus semua email.');
            state.messages = [];
            renderInbox();
            toast('Semua email dihapus.');
          })
          .catch(function (error) { toast(error.message || 'Gagal menghapus semua email.', true); });
      });
    });
    var searchTimer = null;
    $('inboxSearch').addEventListener('input', function (event) {
      clearTimeout(searchTimer);
      searchTimer = setTimeout(function () {
        state.query = event.target.value;
        if (state.demo) renderInbox();
        else fetchInbox(false);
      }, 350);
    });
    document.querySelectorAll('[data-filter]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.querySelectorAll('[data-filter]').forEach(function (b) { b.classList.remove('active'); });
        btn.classList.add('active');
        state.filter = btn.getAttribute('data-filter');
        if (state.demo) renderInbox();
        else fetchInbox(false);
      });
    });
    $('sortSelect').addEventListener('change', function (event) {
      state.sort = event.target.value;
      if (state.demo) renderInbox();
      else fetchInbox(false);
    });
    var prefs = storageGet('tempemail_prefs', {});
    $('notifToggle').checked = !!prefs.notif;
    $('soundToggle').checked = !!prefs.sound;
    $('notifToggle').addEventListener('change', function (event) {
      var current = storageGet('tempemail_prefs', {});
      current.notif = event.target.checked;
      storageSet('tempemail_prefs', current);
      if (event.target.checked && 'Notification' in window && Notification.permission === 'default') {
        Notification.requestPermission().then(function (permission) {
          if (permission !== 'granted') {
            toast('Izin notifikasi tidak diberikan oleh peramban.', true);
            event.target.checked = false;
            current.notif = false;
            storageSet('tempemail_prefs', current);
          }
        });
      } else if (event.target.checked && !('Notification' in window)) {
        toast('Peramban ini tidak mendukung notifikasi.', true);
        event.target.checked = false;
      }
    });
    $('soundToggle').addEventListener('change', function (event) {
      var current = storageGet('tempemail_prefs', {});
      current.sound = event.target.checked;
      storageSet('tempemail_prefs', current);
      if (event.target.checked) playSound();
    });
    document.querySelectorAll('[data-tab]').forEach(function (btn) {
      btn.addEventListener('click', function () { setMessageTab(btn.getAttribute('data-tab')); });
    });
    $('msgClose').addEventListener('click', function () { $('messageModal').hidden = true; });
    $('msgDeleteBtn').addEventListener('click', function () {
      if (!state.currentMessage) return;
      var id = state.currentMessage.id;
      askConfirm('Hapus email ini?', 'Email yang dihapus tidak dapat dikembalikan.', function () {
        deleteMessage(id);
      });
    });
    $('msgToggleReadBtn').addEventListener('click', function () {
      if (!state.currentMessage) return;
      var id = String(state.currentMessage.id);
      var summary = state.messages.filter(function (m) { return m.id === id; })[0];
      setReadState(id, !(summary && summary.is_read), false);
    });
    $('confirmYes').addEventListener('click', function () {
      var callback = confirmCallback;
      closeConfirm();
      if (callback) callback();
    });
    $('confirmNo').addEventListener('click', closeConfirm);
    ['qrModal', 'messageModal', 'confirmModal'].forEach(function (id) {
      $(id).addEventListener('click', function (event) {
        if (event.target === $(id)) $(id).hidden = true;
      });
    });
    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') {
        $('qrModal').hidden = true;
        $('messageModal').hidden = true;
        closeConfirm();
      }
      if (event.ctrlKey && event.shiftKey && (event.key === 'A' || event.key === 'a')) {
        event.preventDefault();
        window.location.href = 'admin.html';
      }
    });
    function checkHash() {
      if (window.location.hash === '#admin') window.location.href = 'admin.html';
    }
    window.addEventListener('hashchange', checkHash);
    checkHash();
    var logoClicks = 0;
    var logoTimer = null;
    $('logoBtn').addEventListener('click', function () {
      logoClicks++;
      clearTimeout(logoTimer);
      logoTimer = setTimeout(function () { logoClicks = 0; }, 1600);
      if (logoClicks >= 5) {
        logoClicks = 0;
        window.location.href = 'admin.html';
        return;
      }
      window.scrollTo({ top: 0, behavior: 'smooth' });
    });
    $('clearHistoryBtn').addEventListener('click', function () {
      var list = history();
      if (!list.length) { toast('Riwayat sudah kosong.'); return; }
      askConfirm('Hapus riwayat alamat?', 'Riwayat akan dihapus. Alamat favorit tetap disimpan.', function () {
        saveHistory(list.filter(function (item) { return item.favorite; }));
        renderHistory();
        toast('Riwayat alamat dihapus.');
      });
    });
    document.querySelectorAll('.faq-item').forEach(function (item) {
      var button = item.querySelector('.faq-q');
      button.addEventListener('click', function () {
        var open = item.classList.toggle('open');
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
    });
    var backTop = $('backToTop');
    window.addEventListener('scroll', function () {
      backTop.classList.toggle('show', window.scrollY > 500);
    }, { passive: true });
    backTop.addEventListener('click', function () {
      window.scrollTo({ top: 0, behavior: 'smooth' });
    });
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden && state.address && !state.demo) fetchInbox(false);
    });
  }

  /* ---------- Mulai ---------- */
  function init() {
    bindEvents();
    renderPersonalStats();
    renderHistory();
    apiGet({ action: 'status' }).then(function (data) {
      if (!data || data.ok === false) throw new Error('status tidak tersedia');
      state.settings = Object.assign({}, DEFAULT_SETTINGS, data.settings || {});
      if (Array.isArray(data.domains) && data.domains.length) state.domains = data.domains;
      state.maintenance = !!data.maintenance;
      setDemoMode(!!data.demo || data.installed === false);
      return data;
    }).catch(function () {
      var saved = storedSettings();
      state.settings = Object.assign({}, DEFAULT_SETTINGS, saved || {});
      var rawSaved = storageGet('tempemail_settings', null);
      if (rawSaved && Array.isArray(rawSaved.domains) && rawSaved.domains.length) {
        state.domains = rawSaved.domains;
      }
      setDemoMode(true);
      return null;
    }).then(function () {
      applySettings();
      $('maintenanceBanner').hidden = !state.maintenance;
      if (state.demo) {
        return loadDemoData().then(function (data) {
          if ((!state.domains.length || state.domains === FALLBACK_DOMAINS) && data.domains && data.domains.length) {
            state.domains = data.domains;
            buildDomainOptions();
          }
        });
      }
      return null;
    }).then(function () {
      if (state.maintenance && !state.demo) {
        $('currentAddress').textContent = 'Layanan sedang perawatan';
        $('inboxSkeleton').hidden = true;
        renderInbox();
        $('newAddressBtn').disabled = true;
        $('createCustomBtn').disabled = true;
        return null;
      }
      var saved = storageGet('tempemail_current', null);
      if (saved && saved.address && !!saved.demo === state.demo
          && parseTime(saved.expires_at) > Date.now()) {
        state.address = saved.address;
        state.token = saved.token || '';
        state.expiresAt = parseTime(saved.expires_at);
        state.durationMinutes = saved.duration_minutes || defaultExpiry();
        rememberAddress();
        renderAddress();
        if (state.demo) {
          return loadDemoMessagesFor(state.address).then(renderInboxFromDemo);
        }
        return fetchInbox(false);
      }
      return createAddress({ expiry_minutes: defaultExpiry(), silent: true }).then(function () {
        countCreated();
      });
    }).then(function () {
      loadPublicStats();
      setInterval(updateCountdown, 1000);
      updateCountdown();
      setInterval(function () {
        if (!document.hidden && state.address && !state.demo) fetchInbox(false);
      }, 10000);
    }).catch(function (error) {
      $('inboxSkeleton').hidden = true;
      toast((error && error.apiError) || 'Terjadi kendala saat memulai. Coba muat ulang halaman.', true);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
