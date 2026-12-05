/* Panel Admin Temp Email — logika antarmuka.
   Semua data lewat POST php/admin-api.php {action: ...}.
   Bila API gagal total (server statis / belum terinstal), panel
   beralih ke Mode Statis/Demo: login lokal admin/admin123,
   pengaturan disimpan di localStorage, data lain contoh lokal. */
(function () {
  'use strict';

  var API_URL = 'php/admin-api.php';
  var SETTINGS_KEY = 'tempemail_settings';
  var DEMO_KEY = 'tempemail_demo';

  var SETTING_FIELDS = [
    'site_name', 'tagline', 'logo_text', 'accent_color', 'announcement',
    'maintenance', 'footer_text',
    'imap_host', 'imap_port', 'imap_encryption', 'imap_username',
    'imap_password', 'imap_mailbox',
    'default_expiry_minutes', 'max_expiry_minutes', 'allow_custom',
    'max_addresses_per_ip', 'rate_create_per_hour', 'rate_poll_per_minute',
    'banned_words', 'cleanup_days', 'allow_attachments', 'max_attachment_mb',
    'seo_title', 'seo_description', 'og_image',
    'ad_header', 'ad_sidebar', 'ad_footer'
  ];
  var NUMBER_FIELDS = [
    'imap_port', 'default_expiry_minutes', 'max_expiry_minutes',
    'max_addresses_per_ip', 'rate_create_per_hour', 'rate_poll_per_minute',
    'cleanup_days', 'max_attachment_mb'
  ];
  var CHECK_FIELDS = ['maintenance', 'allow_custom', 'allow_attachments'];

  var DEFAULT_SETTINGS = {
    site_name: 'Temp Email',
    tagline: 'Alamat email sementara, tanpa daftar',
    logo_text: 'Temp Email',
    accent_color: '#6366f1',
    announcement: '',
    maintenance: 0,
    footer_text: 'Temp Email — alamat sementara untuk keperluan sekali pakai.',
    imap_host: '', imap_port: 993, imap_encryption: 'ssl',
    imap_username: '', imap_password: '', imap_mailbox: 'INBOX',
    default_expiry_minutes: 60, max_expiry_minutes: 1440, allow_custom: 1,
    max_addresses_per_ip: 20, rate_create_per_hour: 30,
    rate_poll_per_minute: 30,
    banned_words: 'admin,administrator,root,support,webmaster,postmaster,abuse,noreply,no-reply,info,office,security,billing',
    cleanup_days: 7, allow_attachments: 1, max_attachment_mb: 10,
    seo_title: 'Temp Email — Alamat Email Sementara',
    seo_description: 'Buat alamat email sementara dalam hitungan detik. Terima pesan tanpa mendaftar, alamat kedaluwarsa otomatis.',
    og_image: '', ad_header: '', ad_sidebar: '', ad_footer: ''
  };

  var state = {
    csrf: '',
    admin: '',
    staticMode: false,
    settings: {},
    maskedImapPassword: '',
    loaded: {}
  };

  /* ---------- util ---------- */
  function $(id) { return document.getElementById(id); }
  function esc(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function toast(message, kind) {
    var box = $('toasts');
    var el = document.createElement('div');
    el.className = 'a-toast' + (kind ? ' ' + kind : '');
    el.textContent = message;
    box.appendChild(el);
    setTimeout(function () { el.remove(); }, 4200);
  }
  function fmtNum(n) {
    var v = Number(n);
    if (!isFinite(v)) return '0';
    return v.toLocaleString('id-ID');
  }
  function fmtDate(value) {
    if (!value) return '—';
    var d = new Date(String(value).replace(' ', 'T'));
    if (isNaN(d.getTime())) return String(value);
    return d.toLocaleString('id-ID', {
      day: '2-digit', month: 'short', year: 'numeric',
      hour: '2-digit', minute: '2-digit'
    });
  }

  var confirmResolve = null;
  function confirmDialog(title, text, okLabel) {
    $('confirmTitle').textContent = title;
    $('confirmText').textContent = text;
    $('confirmOk').textContent = okLabel || 'Ya, lanjutkan';
    $('confirmBack').classList.add('show');
    return new Promise(function (resolve) { confirmResolve = resolve; });
  }
  function closeConfirm(result) {
    $('confirmBack').classList.remove('show');
    if (confirmResolve) { confirmResolve(result); confirmResolve = null; }
  }
  $('confirmOk').addEventListener('click', function () { closeConfirm(true); });
  $('confirmCancel').addEventListener('click', function () { closeConfirm(false); });
  $('confirmBack').addEventListener('click', function (e) {
    if (e.target === this) closeConfirm(false);
  });

  /* ---------- API ---------- */
  function api(action, payload) {
    var body = { action: action };
    if (payload) {
      Object.keys(payload).forEach(function (k) { body[k] = payload[k]; });
    }
    var headers = { 'Content-Type': 'application/json' };
    if (state.csrf) headers['X-CSRF-Token'] = state.csrf;
    return fetch(API_URL + '?action=' + encodeURIComponent(action), {
      method: 'POST',
      headers: headers,
      credentials: 'same-origin',
      body: JSON.stringify(body)
    }).then(function (res) {
      return res.text().then(function (text) {
        var data = null;
        try { data = JSON.parse(text); } catch (e) { data = null; }
        if (!data || typeof data !== 'object') {
          var err = new Error('Server tidak memberi respons yang valid.');
          err.totalFailure = true;
          throw err;
        }
        if (data.csrf) state.csrf = data.csrf;
        if (!data.ok) {
          var apiErr = new Error(data.error || data.message || 'Permintaan ditolak server.');
          apiErr.code = data.code || '';
          throw apiErr;
        }
        return data;
      });
    }, function () {
      var err = new Error('Tidak bisa menghubungi server.');
      err.totalFailure = true;
      throw err;
    });
  }

  /* ---------- data demo mode statis ---------- */
  function demoData() {
    try {
      var raw = localStorage.getItem(DEMO_KEY);
      if (raw) return JSON.parse(raw);
    } catch (e) { /* abaikan */ }
    var now = new Date().toISOString();
    return {
      domains: [
        { id: 1, domain: 'tempmail.example.com', is_active: 1, created_at: now },
        { id: 2, domain: 'inbox.example.net', is_active: 0, created_at: now }
      ],
      blocked: [
        { id: 1, ip: '203.0.113.10', reason: 'Contoh blokir', created_at: now }
      ],
      admins: [{ id: 1, username: 'admin', created_at: now }],
      installerLocked: true,
      nextId: 100
    };
  }
  function saveDemo(data) {
    try { localStorage.setItem(DEMO_KEY, JSON.stringify(data)); } catch (e) { /* abaikan */ }
  }
  function demoStats() {
    var chart = [];
    var base = [42, 58, 37, 71, 66, 90, 84];
    for (var i = 6; i >= 0; i--) {
      var d = new Date();
      d.setDate(d.getDate() - i);
      var a = base[6 - i];
      chart.push({
        date: d.toISOString().slice(0, 10),
        addresses: a,
        messages: Math.round(a * 1.6)
      });
    }
    return {
      ok: true,
      addresses_total: 12840, messages_total: 31205,
      addresses_today: 84, messages_today: 134,
      top_domains: [
        { domain: 'tempmail.example.com', total: 8230 },
        { domain: 'inbox.example.net', total: 4610 }
      ],
      chart: chart
    };
  }
  function demoLogs() {
    var now = Date.now();
    function ago(min) { return new Date(now - min * 60000).toISOString(); }
    return [
      { id: 5, action: 'login', detail: 'Admin masuk (contoh)', created_at: ago(12) },
      { id: 4, action: 'settings_save', detail: 'Pengaturan disimpan (contoh)', created_at: ago(95) },
      { id: 3, action: 'cleanup', detail: '128 alamat kedaluwarsa dibersihkan (contoh)', created_at: ago(60 * 9) },
      { id: 2, action: 'domains_add', detail: 'Domain inbox.example.net ditambahkan (contoh)', created_at: ago(60 * 30) },
      { id: 1, action: 'install', detail: 'Instalasi selesai (contoh)', created_at: ago(60 * 72) }
    ];
  }

  /* ---------- pengaturan: baca / tulis form ---------- */
  function normalizeSettings(raw) {
    var out = {};
    var src = raw || {};
    SETTING_FIELDS.forEach(function (key) {
      var v = src[key];
      if (key === 'accent_color' && (v == null || v === '')) v = src.accent;
      out[key] = (v == null || v === '') && DEFAULT_SETTINGS[key] !== ''
        ? DEFAULT_SETTINGS[key] : (v == null ? '' : v);
    });
    return out;
  }
  function fillSettingsForm() {
    var s = state.settings;
    SETTING_FIELDS.forEach(function (key) {
      var el = $('f_' + key);
      if (!el) return;
      if (CHECK_FIELDS.indexOf(key) !== -1) {
        el.checked = s[key] === 1 || s[key] === '1' || s[key] === true;
      } else {
        el.value = s[key] == null ? '' : s[key];
      }
    });
    var picker = $('f_accent_picker');
    if (/^#[0-9a-fA-F]{6}$/.test(String(s.accent_color || ''))) {
      picker.value = s.accent_color;
    }
    state.maskedImapPassword = String(s.imap_password || '');
    if (s.site_name) $('sideSiteName').textContent = s.site_name;
    applyAccent(s.accent_color);
  }
  function applyAccent(color) {
    if (/^#[0-9a-fA-F]{6}$/.test(String(color || ''))) {
      document.documentElement.style.setProperty('--a-accent', color);
    }
  }
  function readSettingsForm(keys) {
    var out = {};
    keys.forEach(function (key) {
      var el = $('f_' + key);
      if (!el) return;
      if (CHECK_FIELDS.indexOf(key) !== -1) {
        out[key] = el.checked ? 1 : 0;
      } else if (NUMBER_FIELDS.indexOf(key) !== -1) {
        var n = parseInt(el.value, 10);
        out[key] = isFinite(n) ? n : DEFAULT_SETTINGS[key];
      } else {
        out[key] = el.value.trim();
      }
    });
    return out;
  }
  function loadSettings() {
    if (state.staticMode) {
      var saved = null;
      try { saved = JSON.parse(localStorage.getItem(SETTINGS_KEY) || 'null'); } catch (e) { saved = null; }
      state.settings = normalizeSettings(saved || DEFAULT_SETTINGS);
      fillSettingsForm();
      return Promise.resolve();
    }
    return api('settings_get').then(function (data) {
      state.settings = normalizeSettings(data.settings || {});
      fillSettingsForm();
    });
  }
  function saveSettings(keys, successMsg) {
    var values = readSettingsForm(keys);
    var merged = {};
    SETTING_FIELDS.forEach(function (k) { merged[k] = state.settings[k]; });
    Object.keys(values).forEach(function (k) { merged[k] = values[k]; });

    if (state.staticMode) {
      state.settings = normalizeSettings(merged);
      try { localStorage.setItem(SETTINGS_KEY, JSON.stringify(state.settings)); } catch (e) { /* abaikan */ }
      fillSettingsForm();
      toast(successMsg + ' (tersimpan lokal, mode statis)', 'ok');
      return Promise.resolve();
    }

    var payload = {};
    SETTING_FIELDS.forEach(function (k) { payload[k] = merged[k]; });
    /* Kata sandi IMAP tersamar dan tidak diubah: jangan kirim,
       agar nilai asli di server tidak tertimpa teks samaran. */
    if (String(merged.imap_password || '') === state.maskedImapPassword) {
      delete payload.imap_password;
    }
    payload.accent = payload.accent_color;
    return api('settings_save', { settings: payload }).then(function (data) {
      state.settings = normalizeSettings(
        data && data.settings ? data.settings : merged);
      fillSettingsForm();
      toast(successMsg, 'ok');
    }).catch(function (err) {
      toast('Gagal menyimpan: ' + err.message, 'err');
    });
  }

  /* ---------- dashboard ---------- */
  function renderStats(data) {
    $('statAddressesTotal').textContent = fmtNum(data.addresses_total != null ? data.addresses_total : data.total_addresses);
    $('statMessagesTotal').textContent = fmtNum(data.messages_total != null ? data.messages_total : data.total_messages);
    $('statAddressesToday').textContent = fmtNum(data.addresses_today);
    $('statMessagesToday').textContent = fmtNum(data.messages_today);

    var chart = Array.isArray(data.chart) ? data.chart : (Array.isArray(data.chart_7_days) ? data.chart_7_days : []);
    var max = 1;
    chart.forEach(function (row) {
      max = Math.max(max, Number(row.addresses) || 0, Number(row.messages) || 0);
    });
    var html = '';
    chart.forEach(function (row) {
      var a = Number(row.addresses) || 0;
      var m = Number(row.messages) || 0;
      var label = String(row.date || '');
      var d = new Date(label + 'T00:00:00');
      if (!isNaN(d.getTime())) {
        label = d.toLocaleDateString('id-ID', { day: 'numeric', month: 'short' });
      }
      html += '<div class="a-chart-col">'
        + '<div class="a-chart-bars">'
        + '<div class="a-bar a-bar-addr" style="height:' + Math.max(2, Math.round(a / max * 100)) + '%" title="Alamat: ' + esc(fmtNum(a)) + '"></div>'
        + '<div class="a-bar a-bar-msg" style="height:' + Math.max(2, Math.round(m / max * 100)) + '%" title="Pesan: ' + esc(fmtNum(m)) + '"></div>'
        + '</div><div class="a-chart-label">' + esc(label) + '</div></div>';
    });
    $('chartBox').innerHTML = html || '<div class="a-empty">Belum ada data grafik.</div>';

    var top = Array.isArray(data.top_domains) ? data.top_domains : (Array.isArray(data.popular_domains) ? data.popular_domains : []);
    $('topDomains').innerHTML = top.length ? top.map(function (row) {
      return '<li><span class="a-top-domain">' + esc(row.domain) + '</span>'
        + '<span>' + esc(fmtNum(row.total)) + ' alamat</span></li>';
    }).join('') : '<li><span class="a-top-domain">Belum ada data</span></li>';
  }
  function loadStats() {
    if (state.staticMode) { renderStats(demoStats()); return Promise.resolve(); }
    return api('stats').then(renderStats).catch(function (err) {
      toast('Gagal memuat statistik: ' + err.message, 'err');
    });
  }

  /* ---------- domain ---------- */
  function renderDomains(domains) {
    var body = $('domainsBody');
    $('domainsEmpty').classList.toggle('hidden', domains.length > 0);
    body.innerHTML = domains.map(function (d) {
      var active = d.is_active === 1 || d.is_active === '1' || d.is_active === true || d.active === true;
      return '<tr><td><strong>' + esc(d.domain) + '</strong></td>'
        + '<td><span class="a-pill ' + (active ? 'a-pill-on' : 'a-pill-off') + '">'
        + (active ? 'Aktif' : 'Nonaktif') + '</span></td>'
        + '<td><div class="a-row-actions">'
        + '<button class="a-btn a-btn-ghost a-btn-sm" type="button" data-domain-toggle="' + esc(d.id) + '">'
        + (active ? 'Nonaktifkan' : 'Aktifkan') + '</button>'
        + '<button class="a-btn a-btn-danger a-btn-sm" type="button" data-domain-delete="' + esc(d.id)
        + '" data-domain-name="' + esc(d.domain) + '">Hapus</button>'
        + '</div></td></tr>';
    }).join('');
  }
  function loadDomains() {
    if (state.staticMode) { renderDomains(demoData().domains); return Promise.resolve(); }
    return api('domains_list').then(function (data) {
      renderDomains(Array.isArray(data.domains) ? data.domains : []);
    }).catch(function (err) { toast('Gagal memuat domain: ' + err.message, 'err'); });
  }
  $('domainAddForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var domain = $('domainNew').value.trim().toLowerCase();
    if (!/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/.test(domain)) {
      toast('Format domain tidak valid. Contoh: mail.domainanda.com', 'err');
      return;
    }
    var done = function () {
      $('domainNew').value = '';
      toast('Domain ' + domain + ' ditambahkan.', 'ok');
      loadDomains();
    };
    if (state.staticMode) {
      var demo = demoData();
      if (demo.domains.some(function (d) { return d.domain === domain; })) {
        toast('Domain sudah ada.', 'err'); return;
      }
      demo.domains.push({ id: demo.nextId++, domain: domain, is_active: 1, created_at: new Date().toISOString() });
      saveDemo(demo); done(); return;
    }
    api('domains_add', { domain: domain }).then(done)
      .catch(function (err) { toast('Gagal menambah domain: ' + err.message, 'err'); });
  });
  $('domainsBody').addEventListener('click', function (e) {
    var toggleBtn = e.target.closest('[data-domain-toggle]');
    var deleteBtn = e.target.closest('[data-domain-delete]');
    if (toggleBtn) {
      var id = toggleBtn.getAttribute('data-domain-toggle');
      if (state.staticMode) {
        var demo = demoData();
        demo.domains.forEach(function (d) {
          if (String(d.id) === String(id)) d.is_active = d.is_active ? 0 : 1;
        });
        saveDemo(demo);
        toast('Status domain diubah (mode statis).', 'ok');
        loadDomains(); return;
      }
      api('domains_toggle', { id: id }).then(function () {
        toast('Status domain diubah.', 'ok'); loadDomains();
      }).catch(function (err) { toast('Gagal: ' + err.message, 'err'); });
    }
    if (deleteBtn) {
      var delId = deleteBtn.getAttribute('data-domain-delete');
      var name = deleteBtn.getAttribute('data-domain-name');
      confirmDialog('Hapus domain?', 'Domain ' + name + ' akan dihapus. Alamat yang memakai domain ini tidak bisa menerima pesan lagi.', 'Hapus domain')
        .then(function (yes) {
          if (!yes) return;
          if (state.staticMode) {
            var demo2 = demoData();
            demo2.domains = demo2.domains.filter(function (d) { return String(d.id) !== String(delId); });
            saveDemo(demo2);
            toast('Domain dihapus (mode statis).', 'ok');
            loadDomains(); return;
          }
          api('domains_delete', { id: delId }).then(function () {
            toast('Domain ' + name + ' dihapus.', 'ok'); loadDomains();
          }).catch(function (err) { toast('Gagal menghapus: ' + err.message, 'err'); });
        });
    }
  });

  /* ---------- IMAP tes ---------- */
  $('imapTestBtn').addEventListener('click', function () {
    var btn = this;
    var result = $('imapTestResult');
    var values = readSettingsForm(['imap_host', 'imap_port', 'imap_encryption', 'imap_username', 'imap_password', 'imap_mailbox']);
    if (!values.imap_host) { toast('Isi host IMAP dulu.', 'err'); return; }
    if (String(values.imap_password || '') === state.maskedImapPassword) {
      delete values.imap_password;
    }
    btn.disabled = true;
    result.textContent = 'Menghubungi server IMAP…';
    var finish = function (ok, msg) {
      btn.disabled = false;
      result.textContent = msg;
      result.style.color = ok ? 'var(--a-ok)' : 'var(--a-danger)';
      toast(msg, ok ? 'ok' : 'err');
    };
    if (state.staticMode) {
      setTimeout(function () {
        finish(true, 'Mode statis: koneksi IMAP tidak benar-benar dites. Jalankan di server untuk tes sungguhan.');
      }, 500);
      return;
    }
    api('imap_test', values).then(function (data) {
      finish(true, data.message || 'Koneksi IMAP berhasil.');
    }).catch(function (err) {
      finish(false, 'Koneksi IMAP gagal: ' + err.message);
    });
  });

  /* ---------- cleanup ---------- */
  $('cleanupBtn').addEventListener('click', function () {
    confirmDialog('Bersihkan alamat kedaluwarsa?',
      'Semua alamat yang masa berlakunya habis beserta pesannya akan dihapus permanen.', 'Bersihkan')
      .then(function (yes) {
        if (!yes) return;
        if (state.staticMode) { toast('Mode statis: tidak ada data sungguhan yang dibersihkan.', 'ok'); return; }
        api('cleanup').then(function (data) {
          var n = data.deleted != null ? data.deleted
            : (data.addresses_deleted != null ? data.addresses_deleted : null);
          toast(n != null ? 'Selesai. ' + fmtNum(n) + ' alamat kedaluwarsa dihapus.'
            : (data.message || 'Pembersihan selesai.'), 'ok');
          loadStats();
        }).catch(function (err) { toast('Gagal membersihkan: ' + err.message, 'err'); });
      });
  });

  /* ---------- IP terblokir ---------- */
  function renderBlocked(list) {
    $('blockedEmpty').classList.toggle('hidden', list.length > 0);
    $('blockedBody').innerHTML = list.map(function (row) {
      return '<tr><td><strong>' + esc(row.ip) + '</strong></td>'
        + '<td>' + esc(row.reason || '—') + '</td>'
        + '<td>' + esc(fmtDate(row.created_at)) + '</td>'
        + '<td><button class="a-btn a-btn-danger a-btn-sm" type="button" data-blocked-delete="'
        + esc(row.id) + '" data-blocked-ip="' + esc(row.ip) + '">Hapus</button></td></tr>';
    }).join('');
  }
  function loadBlocked() {
    if (state.staticMode) { renderBlocked(demoData().blocked); return Promise.resolve(); }
    return api('blocked_list').then(function (data) {
      renderBlocked(Array.isArray(data.blocked) ? data.blocked : (data.ips || []));
    }).catch(function (err) { toast('Gagal memuat IP terblokir: ' + err.message, 'err'); });
  }
  $('blockedAddForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var ip = $('blockedNewIp').value.trim();
    var reason = $('blockedNewReason').value.trim();
    var v4 = /^(\d{1,3}\.){3}\d{1,3}$/.test(ip) && ip.split('.').every(function (p) { return Number(p) <= 255; });
    var v6 = /^[0-9a-fA-F:]+$/.test(ip) && ip.indexOf(':') !== -1;
    if (!v4 && !v6) { toast('Format alamat IP tidak valid.', 'err'); return; }
    var done = function () {
      $('blockedNewIp').value = ''; $('blockedNewReason').value = '';
      toast('IP ' + ip + ' diblokir.', 'ok'); loadBlocked();
    };
    if (state.staticMode) {
      var demo = demoData();
      demo.blocked.push({ id: demo.nextId++, ip: ip, reason: reason, created_at: new Date().toISOString() });
      saveDemo(demo); done(); return;
    }
    api('blocked_add', { ip: ip, reason: reason }).then(done)
      .catch(function (err) { toast('Gagal memblokir: ' + err.message, 'err'); });
  });
  $('blockedBody').addEventListener('click', function (e) {
    var btn = e.target.closest('[data-blocked-delete]');
    if (!btn) return;
    var id = btn.getAttribute('data-blocked-delete');
    var ip = btn.getAttribute('data-blocked-ip');
    confirmDialog('Hapus blokir IP?', 'IP ' + ip + ' akan bisa memakai situs lagi.', 'Hapus blokir')
      .then(function (yes) {
        if (!yes) return;
        if (state.staticMode) {
          var demo = demoData();
          demo.blocked = demo.blocked.filter(function (r) { return String(r.id) !== String(id); });
          saveDemo(demo); toast('Blokir dihapus (mode statis).', 'ok'); loadBlocked(); return;
        }
        api('blocked_delete', { id: id }).then(function () {
          toast('Blokir IP ' + ip + ' dihapus.', 'ok'); loadBlocked();
        }).catch(function (err) { toast('Gagal: ' + err.message, 'err'); });
      });
  });

  /* ---------- admin & kata sandi ---------- */
  function renderAdmins(list) {
    $('adminsEmpty').classList.toggle('hidden', list.length > 0);
    $('adminsBody').innerHTML = list.map(function (row) {
      var isSelf = row.username === state.admin;
      return '<tr><td><strong>' + esc(row.username) + '</strong>'
        + (isSelf ? ' <span class="a-pill a-pill-on">Anda</span>' : '') + '</td>'
        + '<td>' + esc(fmtDate(row.created_at)) + '</td>'
        + '<td>' + (isSelf ? '<span class="a-empty">—</span>'
          : '<button class="a-btn a-btn-danger a-btn-sm" type="button" data-admin-delete="'
            + esc(row.id) + '" data-admin-name="' + esc(row.username) + '">Hapus</button>')
        + '</td></tr>';
    }).join('');
  }
  function loadAdmins() {
    if (state.staticMode) { renderAdmins(demoData().admins); return Promise.resolve(); }
    return api('admins_list').then(function (data) {
      renderAdmins(Array.isArray(data.admins) ? data.admins : []);
    }).catch(function (err) { toast('Gagal memuat daftar admin: ' + err.message, 'err'); });
  }
  $('adminAddForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var username = $('adminNewUsername').value.trim();
    var password = $('adminNewPassword').value;
    if (!/^[A-Za-z0-9_.-]{3,60}$/.test(username)) {
      toast('Nama pengguna 3–60 karakter: huruf, angka, titik, strip, garis bawah.', 'err'); return;
    }
    if (password.length < 8) { toast('Kata sandi minimal 8 karakter.', 'err'); return; }
    var done = function () {
      $('adminNewUsername').value = ''; $('adminNewPassword').value = '';
      toast('Admin ' + username + ' ditambahkan.', 'ok'); loadAdmins();
    };
    if (state.staticMode) {
      var demo = demoData();
      if (demo.admins.some(function (a) { return a.username === username; })) {
        toast('Nama pengguna sudah dipakai.', 'err'); return;
      }
      demo.admins.push({ id: demo.nextId++, username: username, created_at: new Date().toISOString() });
      saveDemo(demo); done(); return;
    }
    api('admins_add', { username: username, password: password }).then(done)
      .catch(function (err) { toast('Gagal menambah admin: ' + err.message, 'err'); });
  });
  $('adminsBody').addEventListener('click', function (e) {
    var btn = e.target.closest('[data-admin-delete]');
    if (!btn) return;
    var id = btn.getAttribute('data-admin-delete');
    var name = btn.getAttribute('data-admin-name');
    confirmDialog('Hapus admin?', 'Admin ' + name + ' tidak akan bisa masuk ke panel lagi.', 'Hapus admin')
      .then(function (yes) {
        if (!yes) return;
        if (state.staticMode) {
          var demo = demoData();
          demo.admins = demo.admins.filter(function (a) { return String(a.id) !== String(id); });
          saveDemo(demo); toast('Admin dihapus (mode statis).', 'ok'); loadAdmins(); return;
        }
        api('admins_delete', { id: id }).then(function () {
          toast('Admin ' + name + ' dihapus.', 'ok'); loadAdmins();
        }).catch(function (err) { toast('Gagal: ' + err.message, 'err'); });
      });
  });
  $('formChangePassword').addEventListener('submit', function (e) {
    e.preventDefault();
    var current = $('cpCurrent').value;
    var next = $('cpNew').value;
    var confirm = $('cpConfirm').value;
    if (next.length < 8) { toast('Kata sandi baru minimal 8 karakter.', 'err'); return; }
    if (next !== confirm) { toast('Ulangi kata sandi baru tidak sama.', 'err'); return; }
    var done = function () {
      $('cpCurrent').value = ''; $('cpNew').value = ''; $('cpConfirm').value = '';
      toast('Kata sandi berhasil diganti.', 'ok');
    };
    if (state.staticMode) {
      if (current !== 'admin123') { toast('Kata sandi saat ini salah (mode statis: admin123).', 'err'); return; }
      done(); return;
    }
    api('change_password', {
      current_password: current, new_password: next, confirm_password: confirm
    }).then(done).catch(function (err) { toast('Gagal mengganti kata sandi: ' + err.message, 'err'); });
  });

  /* ---------- installer status ---------- */
  function renderInstallerStatus(data) {
    var locked = data.locked === true || data.locked === 1 || data.locked === '1'
      || data.installer_locked === true
      || data.root_lock === true || data.php_lock === true;
    var installed = data.installed === true || data.installed === 1 || data.installed === '1';
    var html = '<span class="a-pill ' + (locked ? 'a-pill-on' : 'a-pill-off') + '">'
      + (locked ? 'Installer terkunci' : 'Installer terbuka') + '</span>'
      + ' <span class="a-pill ' + (installed ? 'a-pill-on' : 'a-pill-off') + '">'
      + (installed ? 'Sudah terinstal' : 'Belum terinstal') + '</span>';
    if (data.message) html += '<div style="margin-top:10px">' + esc(data.message) + '</div>';
    $('installerStatusBox').innerHTML = html;
    $('installerStatusBox').classList.remove('a-empty');
  }
  function loadInstallerStatus() {
    if (state.staticMode) {
      renderInstallerStatus({ locked: demoData().installerLocked, installed: true,
        message: 'Mode statis: status contoh lokal.' });
      return Promise.resolve();
    }
    return api('installer_status').then(renderInstallerStatus)
      .catch(function (err) {
        $('installerStatusBox').textContent = 'Gagal memuat status: ' + err.message;
      });
  }
  $('installerRelockBtn').addEventListener('click', function () {
    confirmDialog('Kunci ulang installer?',
      'Berkas kunci installer akan dibuat ulang sehingga wizard instalasi tidak bisa dijalankan.', 'Kunci ulang')
      .then(function (yes) {
        if (!yes) return;
        if (state.staticMode) {
          var demo = demoData(); demo.installerLocked = true; saveDemo(demo);
          toast('Installer dikunci (mode statis).', 'ok'); loadInstallerStatus(); return;
        }
        api('installer_relock').then(function () {
          toast('Installer berhasil dikunci ulang.', 'ok'); loadInstallerStatus();
        }).catch(function (err) { toast('Gagal: ' + err.message, 'err'); });
      });
  });
  $('installerUnlockBtn').addEventListener('click', function () {
    confirmDialog('Buka kunci installer?',
      'PERINGATAN: siapa pun yang membuka halaman installer bisa menginstal ulang dan menimpa pengaturan situs. Hanya buka bila Anda benar-benar perlu, lalu kunci lagi segera setelah selesai.',
      'Ya, buka kunci')
      .then(function (yes) {
        if (!yes) return;
        if (state.staticMode) {
          var demo = demoData(); demo.installerLocked = false; saveDemo(demo);
          toast('Kunci installer dibuka (mode statis).', 'ok'); loadInstallerStatus(); return;
        }
        api('installer_unlock', { confirm: 'BUKA' }).then(function () {
          toast('Kunci installer dibuka. Kunci lagi setelah selesai.', 'ok'); loadInstallerStatus();
        }).catch(function (err) { toast('Gagal: ' + err.message, 'err'); });
      });
  });

  /* ---------- log ---------- */
  function renderLogs(logs) {
    $('logsEmpty').classList.toggle('hidden', logs.length > 0);
    $('logsBody').innerHTML = logs.map(function (row) {
      return '<tr><td>' + esc(fmtDate(row.created_at)) + '</td>'
        + '<td><strong>' + esc(row.action) + '</strong></td>'
        + '<td>' + esc(row.detail || '—') + '</td></tr>';
    }).join('');
  }
  function loadLogs() {
    if (state.staticMode) { renderLogs(demoLogs()); return Promise.resolve(); }
    return api('logs').then(function (data) {
      renderLogs(Array.isArray(data.logs) ? data.logs : []);
    }).catch(function (err) { toast('Gagal memuat log: ' + err.message, 'err'); });
  }
  $('refreshLogsBtn').addEventListener('click', loadLogs);
  $('refreshStatsBtn').addEventListener('click', loadStats);

  /* ---------- backup ---------- */
  function downloadJson(filename, obj) {
    var blob = new Blob([JSON.stringify(obj, null, 2)], { type: 'application/json' });
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url; a.download = filename;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
  }
  $('exportBtn').addEventListener('click', function () {
    var stamp = new Date().toISOString().slice(0, 10);
    if (state.staticMode) {
      downloadJson('tempemail-backup-' + stamp + '.json', state.settings);
      toast('Backup diunduh (mode statis).', 'ok'); return;
    }
    api('export_settings').then(function (data) {
      downloadJson('tempemail-backup-' + stamp + '.json', data.settings || data);
      toast('Backup pengaturan diunduh.', 'ok');
    }).catch(function (err) { toast('Gagal ekspor: ' + err.message, 'err'); });
  });
  function doImport(obj) {
    var settings = (obj && typeof obj === 'object' && obj.settings && typeof obj.settings === 'object')
      ? obj.settings : obj;
    if (!settings || typeof settings !== 'object' || Array.isArray(settings)) {
      toast('Isi JSON tidak dikenali sebagai pengaturan.', 'err'); return;
    }
    confirmDialog('Impor pengaturan?',
      'Pengaturan saat ini akan ditimpa oleh isi backup. Tindakan ini tidak bisa dibatalkan.', 'Impor sekarang')
      .then(function (yes) {
        if (!yes) return;
        if (state.staticMode) {
          state.settings = normalizeSettings(settings);
          try { localStorage.setItem(SETTINGS_KEY, JSON.stringify(state.settings)); } catch (e) { /* abaikan */ }
          fillSettingsForm();
          toast('Pengaturan diimpor (mode statis).', 'ok'); return;
        }
        api('import_settings', { settings: settings }).then(function () {
          toast('Pengaturan berhasil diimpor.', 'ok');
          loadSettings();
        }).catch(function (err) { toast('Gagal impor: ' + err.message, 'err'); });
      });
  }
  $('importBtn').addEventListener('click', function () {
    var file = $('importFile').files && $('importFile').files[0];
    var paste = $('importPaste').value.trim();
    if (file) {
      var reader = new FileReader();
      reader.onload = function () {
        try { doImport(JSON.parse(String(reader.result))); }
        catch (e) { toast('Berkas bukan JSON yang valid.', 'err'); }
      };
      reader.onerror = function () { toast('Gagal membaca berkas.', 'err'); };
      reader.readAsText(file);
    } else if (paste) {
      try { doImport(JSON.parse(paste)); }
      catch (e) { toast('Teks yang ditempel bukan JSON yang valid.', 'err'); }
    } else {
      toast('Pilih berkas JSON atau tempel isinya dulu.', 'err');
    }
  });

  /* ---------- form pengaturan per tab ---------- */
  $('formUmum').addEventListener('submit', function (e) {
    e.preventDefault();
    saveSettings(['site_name', 'tagline', 'logo_text', 'accent_color',
      'announcement', 'maintenance', 'footer_text'], 'Pengaturan umum disimpan.');
  });
  $('formImap').addEventListener('submit', function (e) {
    e.preventDefault();
    saveSettings(['imap_host', 'imap_port', 'imap_encryption',
      'imap_username', 'imap_password', 'imap_mailbox'], 'Pengaturan IMAP disimpan.');
  });
  $('formBatas').addEventListener('submit', function (e) {
    e.preventDefault();
    saveSettings(['default_expiry_minutes', 'max_expiry_minutes', 'allow_custom',
      'max_addresses_per_ip', 'rate_create_per_hour', 'rate_poll_per_minute',
      'banned_words', 'cleanup_days', 'allow_attachments', 'max_attachment_mb'],
      'Pengaturan alamat & batas disimpan.');
  });
  $('formTampilan').addEventListener('submit', function (e) {
    e.preventDefault();
    saveSettings(['seo_title', 'seo_description', 'og_image',
      'ad_header', 'ad_sidebar', 'ad_footer'], 'Tampilan, SEO & iklan disimpan.');
  });
  $('f_accent_picker').addEventListener('input', function () {
    $('f_accent_color').value = this.value;
    applyAccent(this.value);
  });
  $('f_accent_color').addEventListener('input', function () {
    if (/^#[0-9a-fA-F]{6}$/.test(this.value.trim())) {
      $('f_accent_picker').value = this.value.trim();
      applyAccent(this.value.trim());
    }
  });

  /* ---------- navigasi tab ---------- */
  var TAB_TITLES = {
    dashboard: 'Dashboard', umum: 'Pengaturan Umum', domain: 'Domain & IMAP',
    batas: 'Alamat & Batas', tampilan: 'Tampilan, SEO & Iklan',
    keamanan: 'Keamanan', log: 'Log Aktivitas', backup: 'Backup'
  };
  function showTab(name) {
    document.querySelectorAll('.a-tab').forEach(function (el) {
      el.classList.toggle('active', el.id === 'tab-' + name);
    });
    document.querySelectorAll('#sideNav .a-nav-btn').forEach(function (btn) {
      btn.classList.toggle('active', btn.getAttribute('data-tab') === name);
    });
    $('pageTitle').textContent = TAB_TITLES[name] || 'Panel Admin';
    if (!state.loaded[name]) {
      state.loaded[name] = true;
      if (name === 'domain') loadDomains();
      if (name === 'keamanan') { loadBlocked(); loadAdmins(); loadInstallerStatus(); }
      if (name === 'log') loadLogs();
    }
    window.scrollTo({ top: 0 });
  }
  $('sideNav').addEventListener('click', function (e) {
    var btn = e.target.closest('[data-tab]');
    if (btn) showTab(btn.getAttribute('data-tab'));
  });

  /* ---------- masuk / keluar ---------- */
  function enterApp() {
    $('loginView').classList.add('hidden');
    $('appView').classList.remove('hidden');
    $('staticBadge').classList.toggle('hidden', !state.staticMode);
    var badge = $('adminBadge');
    badge.textContent = state.admin ? 'Masuk sebagai ' + state.admin : '';
    badge.classList.toggle('hidden', !state.admin);
    $('defaultPassWarn').classList.toggle('hidden', state.admin !== 'admin');
    state.loaded = { dashboard: true };
    loadSettings().then(loadStats).catch(function (err) {
      toast('Gagal memuat pengaturan: ' + err.message, 'err');
      loadStats();
    });
  }
  function showLoginError(msg) {
    var box = $('loginError');
    box.textContent = msg;
    box.classList.add('show');
  }
  $('loginForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var username = $('loginUsername').value.trim();
    var password = $('loginPassword').value;
    var btn = $('loginBtn');
    $('loginError').classList.remove('show');
    btn.disabled = true;
    btn.textContent = 'Memeriksa…';
    var reset = function () { btn.disabled = false; btn.textContent = 'Masuk'; };

    api('login', { username: username, password: password }).then(function (data) {
      if (data.csrf) state.csrf = data.csrf;
      return api('me').then(function (me) {
        state.admin = (me.admin && (me.admin.username || me.admin)) || username;
        if (me.csrf) state.csrf = me.csrf;
        state.staticMode = false;
        reset();
        enterApp();
        toast('Selamat datang, ' + state.admin + '.', 'ok');
      });
    }).catch(function (err) {
      reset();
      if (err.totalFailure || err.code === 'not_installed') {
        /* API gagal total: mode statis/demo lokal. */
        if (username === 'admin' && password === 'admin123') {
          state.staticMode = true;
          state.admin = 'admin';
          state.csrf = '';
          enterApp();
          toast('Server belum terhubung. Anda masuk dalam Mode Statis/Demo.', 'ok');
        } else {
          showLoginError('Server tidak terhubung (mode statis). Gunakan admin / admin123 untuk pratinjau lokal.');
        }
      } else {
        showLoginError(err.message || 'Nama pengguna atau kata sandi salah.');
      }
    });
  });
  $('logoutBtn').addEventListener('click', function () {
    var finish = function () {
      state.csrf = ''; state.admin = ''; state.staticMode = false;
      $('appView').classList.add('hidden');
      $('loginView').classList.remove('hidden');
      $('loginPassword').value = '';
      toast('Anda sudah keluar.', 'ok');
    };
    if (state.staticMode) { finish(); return; }
    api('logout').then(finish).catch(finish);
  });

  /* Sesi yang masih aktif: langsung masuk panel. */
  api('me').then(function (me) {
    if (!me.admin) return; // belum masuk: tampilkan form login
    state.admin = me.admin.username || me.admin;
    if (me.csrf) state.csrf = me.csrf;
    state.staticMode = false;
    enterApp();
  }).catch(function () {
    /* Belum masuk / server statis: tampilkan form login. */
  });
})();
