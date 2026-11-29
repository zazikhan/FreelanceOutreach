(function () {
  // confirm dialogs on forms
  document.addEventListener('submit', function (e) {
    var m = e.target.getAttribute('data-confirm');
    if (m && !confirm(m)) e.preventDefault();
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-confirm-btn]') : null;
    if (b && !confirm(b.getAttribute('data-confirm-btn') || 'Are you sure?')) e.preventDefault();
  });
  // mailbox: filters apply on change; select-all + live count + bulk bar
  document.querySelectorAll('form[data-autosubmit] select').forEach(function (s) {
    s.addEventListener('change', function () { s.form.submit(); });
  });
  var bf = document.querySelector('[data-bulk]');
  if (bf) {
    var boxes = bf.querySelectorAll('input[name="emails[]"]'), all = bf.querySelector('[data-selall]'),
        acts = bf.querySelector('[data-bulkactions]'), lbl = bf.querySelector('[data-selcount]'), orig = lbl ? lbl.textContent : '';
    var upd = function () {
      var n = 0; boxes.forEach(function (b) { if (b.checked) n++; });
      if (acts) acts.hidden = n === 0;
      if (lbl) lbl.textContent = n ? n + ' selected' : orig;
      if (all) { all.checked = n > 0 && n === boxes.length; all.indeterminate = n > 0 && n < boxes.length; }
    };
    boxes.forEach(function (b) { b.addEventListener('change', upd); });
    if (all) all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); upd(); });
    upd();
  }
  // mailbox: fit to the window (no page scrollbar) and a draggable list/reading-pane divider
  var mail = document.querySelector('[data-mail]');
  if (mail) {
    document.body.classList.add('page-inbox');
    var fit = function () {
      if (window.innerWidth <= 860) { mail.style.height = ''; return; }
      mail.style.height = Math.max(440, window.innerHeight - mail.getBoundingClientRect().top - window.scrollY - 16) + 'px';
    };
    fit(); window.addEventListener('resize', fit);
    var split = mail.querySelector('[data-split]');
    var setW = function (w, save) {
      var max = Math.min(720, mail.clientWidth - 420);
      w = Math.round(Math.max(260, Math.min(max, w)));
      mail.style.setProperty('--list-w', w + 'px');
      split.setAttribute('aria-valuenow', w);
      if (save) document.cookie = 'lw=' + w + ';path=/;max-age=31536000;SameSite=Lax';
    };
    if (split) {
      split.addEventListener('pointerdown', function (e) {
        e.preventDefault(); split.setPointerCapture(e.pointerId); split.classList.add('dragging'); document.body.classList.add('resizing');
        var left = mail.getBoundingClientRect().left;
        var move = function (ev) { setW(ev.clientX - left - 7, false); };
        var up = function () {
          split.removeEventListener('pointermove', move); split.removeEventListener('pointerup', up);
          split.classList.remove('dragging'); document.body.classList.remove('resizing');
          setW(parseInt(split.getAttribute('aria-valuenow'), 10), true);
        };
        split.addEventListener('pointermove', move); split.addEventListener('pointerup', up);
      });
      split.addEventListener('keydown', function (e) {
        var w = parseInt(split.getAttribute('aria-valuenow'), 10) || 380;
        if (e.key === 'ArrowLeft') w -= 20; else if (e.key === 'ArrowRight') w += 20;
        else if (e.key === 'Home') w = 260; else if (e.key === 'End') w = 720; else return;
        e.preventDefault(); setW(w, true);
      });
      split.addEventListener('dblclick', function () { setW(380, true); });
    }
  }
  // live signature preview in Settings
  var sigSrc = document.querySelector('[data-sig-src]'), sigPrev = document.querySelector('[data-sig-prev]');
  if (sigSrc && sigPrev) {
    var paint = function () {
      sigPrev.srcdoc = '<body style="margin:12px;font-family:Arial,sans-serif;font-size:14px;color:#222">' +
        (sigSrc.value.trim() || '<span style="color:#999">Your signature will appear here.</span>') + '</body>';
    };
    sigSrc.addEventListener('input', paint);
  }
  // collapsible sidebar
  document.querySelectorAll('[data-side-toggle]').forEach(function (b) {
    b.addEventListener('click', function () {
      var c = document.documentElement.classList.toggle('sb-c');
      document.cookie = 'sb=' + (c ? 'c' : 'o') + ';path=/;max-age=31536000;SameSite=Lax';
      b.setAttribute('aria-expanded', c ? 'false' : 'true');
      var t = c ? 'Expand sidebar' : 'Collapse sidebar';
      b.setAttribute('aria-label', t); b.title = t;
    });
  });
  // show/hide password
  document.querySelectorAll('[data-toggle-pw]').forEach(function (b) {
    b.addEventListener('click', function () {
      var i = b.parentNode.querySelector('input'), show = i.type === 'password';
      i.type = show ? 'text' : 'password';
      b.setAttribute('aria-pressed', show ? 'true' : 'false');
      b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
  });
  // bulk action guard + select all
  document.querySelectorAll('[data-confirm-bulk]').forEach(function (b) {
    b.addEventListener('click', function (e) {
      var f = b.form, sel = f.querySelector('[name=bulk]');
      if (!sel.value) { e.preventDefault(); alert('Choose an action first.'); return; }
      if (sel.value === 'delete' && !confirm('Delete the selected contacts?')) e.preventDefault();
    });
  });
  var all = document.querySelector('[data-all]');
  if (all) all.addEventListener('change', function () {
    document.querySelectorAll('input[name="ids[]"]').forEach(function (c) { c.checked = all.checked; });
  });

  // campaign step editor
  var box = document.getElementById('steps');
  if (!box) return;
  var tpls = JSON.parse(box.getAttribute('data-templates') || '[]');

  function renumber() {
    var steps = box.querySelectorAll('.step');
    steps.forEach(function (s, i) {
      s.querySelector('.num').textContent = i + 1;
      s.querySelectorAll('[name^="steps["]').forEach(function (el) {
        el.name = el.name.replace(/^steps\[\d+\]/, 'steps[' + i + ']');
      });
      var d = s.querySelector('.delay');
      d.style.display = i === 0 ? 'none' : '';
      s.querySelector('.rm').style.display = steps.length === 1 ? 'none' : '';
    });
  }
  document.getElementById('addstep').addEventListener('click', function () {
    var copy = box.querySelector('.step:last-child').cloneNode(true);
    copy.querySelectorAll('input[type=number]').forEach(function (i) { i.value = 3; });
    copy.querySelector('input:not([type=number])').value = '';
    copy.querySelector('textarea').value = '';
    var pick = copy.querySelector('.tplpick'); if (pick) pick.value = '';
    box.appendChild(copy);
    renumber();
  });
  box.addEventListener('click', function (e) {
    if (e.target.classList.contains('rm')) { e.target.closest('.step').remove(); renumber(); }
  });
  box.addEventListener('change', function (e) {
    if (!e.target.classList.contains('tplpick') || !e.target.value) return;
    var t = tpls.filter(function (x) { return String(x.id) === e.target.value; })[0];
    if (!t) return;
    var step = e.target.closest('.step');
    step.querySelector('input:not([type=number])').value = t.subject || '';
    step.querySelector('textarea').value = t.body || '';
    e.target.value = '';
  });
  renumber();
})();
