/* Grapheus Assistant: chat, approve, undo (right in the chat), and the paperclip that adds a document to the open chart. */
(function () {
  'use strict';
  var root = document.getElementById('grapheus');
  var API = root.dataset.api, CSRF = root.dataset.csrf;
  var $ = function (id) { return document.getElementById(id); };
  var state = null, history = [];
  var MAX_FILE = 15 * 1048576;

  function api(action, body) {
    var init = { method: body ? 'POST' : 'GET', credentials: 'same-origin', headers: { 'X-CSRF-Token': CSRF } };
    if (body instanceof FormData) init.body = body;
    else if (body) { init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(body); }
    return fetch(API + '?action=' + action, init).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unexpected response (' + r.status + ')' }; }); })
      .catch(function () { return { ok: false, error: 'Could not reach OpenEMR.' }; });
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  /** Insert HTML built from escaped values, sanitized again by OpenEMR's DOMPurify. */
  function put(el, html) {
    var frag = window.DOMPurify.sanitize(html, { RETURN_DOM_FRAGMENT: true });
    el.replaceChildren(frag);
  }
  function msg(t, kind) { var m = $('g-msg'); if (!t) { m.className = 'alert d-none'; return; } m.className = 'alert alert-' + (kind || 'info'); m.textContent = t; }
  function bubble(html, who) { var d = document.createElement('div'); d.className = 'g-bubble ' + (who === 'me' ? 'g-me' : 'g-ai'); put(d, html); $('a-thread').appendChild(d); $('a-thread').scrollTop = 1e9; return d; }

  /** The model's light formatting (bold, bullets) as HTML, after escaping. */
  function md(t) { return esc(t).replace(/\*\*(.+?)\*\*/g, '<b>$1</b>').replace(/^\s*[-*] /gm, '• '); }

  /** Open an OpenEMR page in an EMR tab (the tabbed main screen), or a browser tab if there is none. */
  function openInEmr(url, title) {
    try {
      if (window.top && typeof window.top.navigateTab === 'function') {
        if (typeof window.top.restoreSession === 'function') window.top.restoreSession();
        window.top.navigateTab(url, 'grapheus-doc', function () { if (typeof window.top.activateTabByName === 'function') window.top.activateTabByName('grapheus-doc', true); }, title);
        return;
      }
    } catch (e) { /* a different origin: fall through */ }
    window.open(url, '_blank', 'noopener');
  }

  function describe(c) {
    var a = c.args || {};
    switch (c.op) {
      case 'set_global': return 'Set <b>' + esc(a.name) + '</b> to “' + esc(a.value) + '”';
      case 'upsert_facility': return 'Facility <b>' + esc(a.name) + '</b>' + [a.street, a.city, a.state, a.facility_npi && 'NPI ' + a.facility_npi].filter(Boolean).map(function (x) { return ' · ' + esc(x); }).join('');
      case 'add_list_option': return 'Add “' + esc(a.title || a.option_id) + '” to list ' + esc(a.list_id);
      case 'update_list_option': return 'Change ' + esc(a.option_id) + ' in ' + esc(a.list_id) + (a.title ? ' to “' + esc(a.title) + '”' : '') + (a.active === false ? ' (hide)' : '');
      case 'upsert_fee': return esc(a.code_type || 'CPT4') + ' <b>' + esc(a.code) + '</b> ' + esc(a.description || '') + ' — $' + esc(a.price);
      case 'upsert_appt_category': return 'Visit type <b>' + esc(a.name) + '</b>, ' + esc(a.duration_minutes) + ' min';
      case 'set_form_enabled': return (a.enabled ? 'Turn on' : 'Turn off') + ' form <b>' + esc(a.directory) + '</b>';
      case 'create_appointment': return 'Book <b>' + esc(a.patient_name) + '</b> with ' + esc(a.provider_username) + ' on <b>' + esc(a.date) + ' ' + esc(a.time) + '</b>' + (a.category_name ? ' (' + esc(a.category_name) + ')' : '');
      default: return esc(c.op);
    }
  }

  function load() {
    api('assistant-state').then(function (j) {
      if (!j.ok) return msg(j.error, 'danger');
      state = j;
      $('a-role').textContent = 'Your access: ' + ({ admin: 'administrator — whole EMR, including connections', clinician: 'provider — notes, scribe, connections', scheduler: 'front office — scheduling, connections', viewer: 'how-to, and connections the practice saved' }[j.role] || j.role);
      var connected = j.practiceConnected;
      $('a-connect').classList.toggle('d-none', connected);
      $('a-chat').classList.toggle('d-none', !connected);
      $('a-connect-text').textContent = j.role === 'admin' ? 'Connect your practice’s Grapheus account. Assistant requests are billed to it.' : 'An administrator needs to connect the practice’s Grapheus account before the Assistant can be used.';
      $('a-connect-btn').classList.toggle('d-none', j.role !== 'admin');
      var docs = connected && !!j.documents;
      $('a-clip').classList.toggle('d-none', !docs);
      $('a-menu-doc').classList.toggle('d-none', !docs);
      if (j.server) { $('a-menu-account').href = j.server + '/app'; $('a-menu-account').classList.remove('d-none'); }
      var scribe = j.scribe || {};
      if (scribe.offer_record && scribe.chart_open) {
        $('a-menu-record').href = API.replace(/api\.php.*$/, 'recorder.php');
        $('a-menu-record').classList.remove('d-none');
      }
      renderConnections(j.connections || []);
    });
  }

  // ---- the ⋯ menu
  function menu(open) {
    $('a-menu').classList.toggle('d-none', !open);
    $('a-menu-btn').setAttribute('aria-expanded', open ? 'true' : 'false');
  }
  $('a-menu-btn').onclick = function (e) { e.stopPropagation(); menu($('a-menu').classList.contains('d-none')); };
  document.addEventListener('click', function (e) { if (!$('a-menu').contains(e.target)) menu(false); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') menu(false); });
  $('a-menu-conn').onclick = function () { menu(false); $('a-conn').classList.remove('d-none'); };
  $('a-conn-close').onclick = function () { $('a-conn').classList.add('d-none'); };
  function renderConnections(rows) {
    var html = rows.length ? rows.map(function (c) {
      return '<div class="border rounded p-2 mb-2"><b>' + esc(c.name) + '</b> <span class="text-muted">' + esc(c.kind) + '</span>'
        + '<div class="small">' + esc(c.url) + (c.username ? ' · ' + esc(c.username) : '') + '</div>'
        + '<div class="small text-muted">' + (c.has_secret ? 'Secret on file' : 'No secret') + (c.note ? ' · ' + esc(c.note) : '') + '</div>'
        + '<button type="button" class="btn btn-sm btn-link px-0" data-conn-del="' + esc(c.id) + '">Remove</button></div>';
    }).join('') : '<p class="small text-muted">Nothing saved yet.</p>';
    put($('a-conn-list'), html);
  }
  $('a-conn-list').addEventListener('click', function (e) {
    var b = e.target.closest('[data-conn-del]');
    if (!b) return;
    api('assistant-connection-delete', { id: +b.getAttribute('data-conn-del') }).then(function (j) {
      if (!j.ok) return msg(j.error || 'Could not remove.', 'danger');
      load();
    });
  });
  $('a-conn-form').onsubmit = function (e) {
    e.preventDefault();
    var f = e.target;
    api('assistant-connection-save', { name: f.name.value, kind: f.kind.value, url: f.url.value, username: f.username.value, header: f.header.value, secret: f.secret.value, note: f.note.value })
      .then(function (j) {
        if (!j.ok) return msg(j.error || 'Could not save.', 'danger');
        f.reset();
        msg('Saved. The secret is not shown again.', 'success');
        load();
      });
  };
  $('a-menu-account').addEventListener('click', function () { menu(false); });

  $('a-connect-btn').onclick = function () {
    var w = window.open(state.server + '/app#connect-emr=' + encodeURIComponent(location.origin), 'grapheus-connect', 'width=520,height=680');
    if (!w) msg('Allow pop-ups for OpenEMR, then try again.', 'warning');
  };
  window.addEventListener('message', function (e) {
    if (!state || e.origin !== state.server || !e.data || e.data.type !== 'grapheus-connect') return;
    api('assistant-connect', { key: e.data.key }).then(function (j) { msg(j.ok ? 'Practice account connected.' : j.error, j.ok ? 'success' : 'danger'); load(); });
  });

  // ---- the paperclip: a file into the chart that is open in OpenEMR
  function pickFile() { menu(false); $('a-file').value = ''; $('a-file').click(); }
  $('a-clip').onclick = pickFile;
  $('a-menu-doc').onclick = pickFile;
  $('a-file').onchange = function () {
    var file = this.files && this.files[0];
    if (!file) return;
    if (file.size > MAX_FILE) { bubble('<span class="text-danger">' + esc(file.name) + ' is over 15 MB. Grapheus can add files up to 15 MB.</span>', 'ai'); return; }
    api('assistant-doc-target').then(function (t) {
      if (!t.ok) { bubble('<span class="text-danger">' + esc(t.error) + '</span>', 'ai'); return; }
      if (!t.patient) { bubble('Open the patient’s chart in OpenEMR first, then use the paperclip to add <b>' + esc(file.name) + '</b> to it.', 'ai'); return; }
      confirmAttach(file, t);
    });
  };

  function confirmAttach(file, t) {
    var p = t.patient;
    var card = bubble('Add <b>' + esc(file.name) + '</b> to the chart of <b>' + esc(p.name) + '</b>' + (p.dob ? ' (DOB ' + esc(p.dob) + ')' : '') + '?' +
      '<div class="g-attach mt-2"><label class="small mb-1 d-block">Label <select class="form-control form-control-sm">' +
      t.categories.map(function (c) { return '<option value="' + esc(c.id) + '"' + (c.id === t.category ? ' selected' : '') + '>' + esc(c.name) + '</option>'; }).join('') +
      '</select></label><button type="button" class="btn btn-sm btn-primary" data-go>Add to chart</button> <button type="button" class="btn btn-sm btn-link" data-no>Cancel</button></div>', 'ai');
    card.classList.add('g-attach-card');
    card.querySelector('[data-no]').onclick = function () { put(card, '<span class="text-muted">Not added.</span>'); };
    card.querySelector('[data-go]').onclick = function () {
      var go = this;
      go.disabled = true;
      go.textContent = 'Adding…';
      var fd = new FormData();
      fd.append('file', file);
      fd.append('pid', String(p.pid));
      fd.append('category', card.querySelector('select').value);
      api('assistant-add-document', fd).then(function (r) {
        if (!r.ok) { go.disabled = false; go.textContent = 'Add to chart'; bubble('<span class="text-danger">' + esc(r.error) + '</span>', 'ai'); return; }
        put(card, '✓ Added <b>' + esc(r.name) + '</b> to ' + esc(p.name) + '’s chart under ' + esc(r.label) + '.' +
          (r.read ? '<div class="mt-2"><button type="button" class="btn btn-sm btn-primary" data-read>Have Grapheus read it</button>' +
            '<div class="g-why mt-1">A summary and the allergies, medications, problems, vitals and labs in it, for you to check and sign.</div></div>' : ''));
        var read = card.querySelector('[data-read]');
        if (read) read.onclick = function () { openInEmr(r.read, 'Grapheus document'); };
      });
    };
  }

  // ---- chat
  $('a-form').onsubmit = function (e) {
    e.preventDefault();
    var text = $('a-input').value.trim();
    if (!text) return;
    $('a-input').value = '';
    bubble(esc(text), 'me');
    history.push({ role: 'user', content: text });
    var wait = bubble('<span class="text-muted">Thinking…</span>', 'ai');
    $('a-send').disabled = true;
    api('assistant-chat', { messages: history }).then(function (j) {
      $('a-send').disabled = false;
      if (!j.ok) { put(wait, '<span class="text-danger">' + esc(j.error) + '</span>'); history.pop(); return; }
      history.push({ role: 'assistant', content: j.reply + (j.changes && j.changes.length ? '\n[Proposed ' + j.changes.length + ' change(s).]' : '') });
      put(wait, md(j.reply) + (j.questions && j.questions.length ? '<ul class="mb-0 mt-2">' + j.questions.map(function (q) { return '<li>' + md(q) + '</li>'; }).join('') + '</ul>' : '') +
        (j.chargeCents != null ? '<div class="g-why mt-1">' + esc(chargeText(j)) + '</div>' : ''));
      if (j.changes && j.changes.length) plan(wait, j);
    });
  };

  // $30 a month covers 100 requests; the server says which request this was and what it added.
  function chargeText(j) {
    var n = Number(j.requestNumber) || 0, inc = Number(j.includedRequests) || 0, c = Number(j.chargeCents) || 0;
    if (!n || !inc) return 'This request: $' + (c / 100).toFixed(2);
    if (n === 1) return 'Request 1 of ' + inc + ' this month. Starts this month’s Assistant plan ($' + (c / 100).toFixed(2) + ').';
    if (n <= inc) return 'Request ' + n + ' of ' + inc + ' included this month.';
    return 'Request ' + n + ' this month (over ' + inc + '): $' + (c / 100).toFixed(2) + '.';
  }

  function plan(container, j) {
    var groups = {};
    j.changes.forEach(function (c, i) { (groups[c.group || 'Changes'] = groups[c.group || 'Changes'] || []).push([c, i]); });
    var box = document.createElement('div');
    box.className = 'g-plan';
    put(box, Object.keys(groups).map(function (g) {
      return '<h6>' + esc(g) + '</h6>' + groups[g].map(function (p) {
        var c = p[0], i = p[1];
        return '<div class="g-change' + (c.allowed ? '' : ' g-no') + '"><input type="checkbox" data-i="' + i + '"' + (c.allowed ? ' checked' : ' disabled') + '><div>' + describe(c) +
          '<div class="g-why">' + esc(c.why) + (c.allowed ? '' : ' — needs an administrator') + '</div><div class="g-pick" data-pick="' + i + '"></div></div></div>';
      }).join('');
    }).join('') + '<button class="btn btn-sm btn-primary mt-2">Approve checked</button> <span class="small text-muted">You can undo each one afterwards.</span>');
    container.appendChild(box);
    // Appointments: find the patient here, in OpenEMR, and let the user choose.
    j.changes.forEach(function (c, i) {
      if (c.op !== 'create_appointment' || !c.allowed) return;
      var slot = box.querySelector('[data-pick="' + i + '"]');
      api('assistant-find-patient', { name: c.args.patient_name, dob: c.args.patient_dob || '' }).then(function (r) {
        var ps = r.patients || [];
        put(slot, ps.length ? ps.map(function (p, k) {
          return '<label class="d-block small mb-0"><input type="radio" name="pick' + i + '" value="' + esc(p.pid) + '"' + (ps.length === 1 && k === 0 ? ' checked' : '') + '> ' + esc(p.fname + ' ' + p.lname) + ' · DOB ' + esc(p.DOB) + '</label>';
        }).join('') : '<span class="text-danger small">No patient found with that name. Register them first, or say the full name.</span>');
        if (!ps.length) box.querySelector('[data-i="' + i + '"]').checked = false;
      });
    });
    box.querySelector('button').onclick = function () {
      var picked = [];
      var problem = '';
      box.querySelectorAll('input[data-i]:checked').forEach(function (cb) {
        var i = Number(cb.dataset.i), c = j.changes[i], item = { op: c.op, args: c.args };
        if (c.op === 'create_appointment') {
          var r = box.querySelector('input[name="pick' + i + '"]:checked');
          if (!r) { problem = 'Choose which patient for the appointment.'; return; }
          item.pid = Number(r.value);
        }
        picked.push(item);
      });
      if (problem) return msg(problem, 'warning');
      if (!picked.length) return;
      this.disabled = true;
      var btn = this;
      api('assistant-apply', { requestId: j.requestId, changes: picked }).then(function (r) {
        if (!r.ok) { btn.disabled = false; return msg(r.error, 'danger'); }
        done(r, picked.length);
        history.push({ role: 'assistant', content: 'Applied: ' + r.results.map(function (x) { return x.ok ? x.result : 'failed: ' + x.error; }).join('; ') });
      });
    };
  }

  /** What was done, each with its own Undo (no separate change log). */
  function done(r, asked) {
    var d = bubble('<b>Done (' + r.applied + ' of ' + asked + ')</b>' + r.results.map(function (x) {
      return '<div>' + (x.ok ? '✓ ' + esc(x.result) + (x.log_id ? ' <button type="button" class="btn btn-sm btn-link p-0 ml-1 align-baseline" data-undo="' + esc(x.log_id) + '">Undo</button>' : '')
        : '✗ ' + esc(x.error)) + '</div>';
    }).join(''), 'ai');
    d.querySelectorAll('[data-undo]').forEach(function (b) {
      b.onclick = function () {
        b.disabled = true;
        api('assistant-undo', { logId: Number(b.dataset.undo) }).then(function (u) {
          if (!u.ok) { b.disabled = false; return msg(u.error, 'danger'); }
          var s = document.createElement('span');
          s.className = 'text-muted small ml-1';
          s.textContent = '(undone)';
          b.replaceWith(s);
          history.push({ role: 'assistant', content: 'Undid: ' + (s.parentNode ? s.parentNode.textContent.replace('(undone)', '').replace('✓', '').trim() : 'a change') });
        });
      };
    });
  }

  load();
})();
