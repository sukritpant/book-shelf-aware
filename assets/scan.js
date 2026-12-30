/* Scan page: camera / USB scanner / typed ISBN -> lookup -> add, move or remove. */
(function () {
  'use strict';

  const $ = (id) => document.getElementById(id);
  const app = $('app');
  const CSRF = app.dataset.csrf;
  const els = {
    form: $('scanForm'), code: $('code'), result: $('result'),
    defaultLoc: $('defaultLoc'), camBtn: $('camBtn'), camStop: $('camStop'),
    camWrap: $('camWrap'), video: $('video'), camNote: $('camNote'), camDest: $('camDest'),
    continuous: $('continuous'), quickAdd: $('quickAdd'),
    history: $('history'), historyCard: $('historyCard'),
    sheet: $('sheet'), sheetClose: $('sheetClose'),
    newLocName: $('newLocName'), newLocKind: $('newLocKind'),
    newLocParent: $('newLocParent'), newLocBtn: $('newLocBtn'),
  };

  let locations = [];
  let busy = false;
  let lastCode = '';
  let lastCodeAt = 0;

  /* ---------- helpers ---------- */

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({
      '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[c]));
  }

  async function api(action, body, query) {
    const opts = body === undefined
      ? { credentials: 'same-origin' }
      : {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
          body: JSON.stringify(body),
        };
    const url = 'api.php?action=' + encodeURIComponent(action) + (query ? '&' + query : '');
    const res = await fetch(url, opts);
    if (res.status === 401) {
      location.href = 'login.php?next=scan.php';
      throw new Error('Logged out');
    }
    const data = await res.json().catch(() => ({ error: 'Bad response from server' }));
    if (!res.ok || data.error) throw new Error(data.error || ('HTTP ' + res.status));
    return data;
  }

  function beep(ok) {
    try {
      const ctx = beep.ctx || (beep.ctx = new (window.AudioContext || window.webkitAudioContext)());
      const o = ctx.createOscillator();
      const g = ctx.createGain();
      o.frequency.value = ok ? 880 : 330;
      g.gain.value = 0.08;
      o.connect(g); g.connect(ctx.destination);
      o.start(); o.stop(ctx.currentTime + 0.12);
    } catch (e) { /* no audio, fine */ }
    if (navigator.vibrate) navigator.vibrate(ok ? 60 : [60, 60, 60]);
  }

  function locOptions(selected, allowNone = true) {
    let html = allowNone ? '<option value="">— Not stored anywhere yet —</option>' : '';
    for (const l of locations) {
      const pad = '\u2003'.repeat(l.depth);
      html += '<option value="' + l.id + '"' + (String(selected) === String(l.id) ? ' selected' : '') +
        '>' + esc(pad + l.name) + '</option>';
    }
    return html;
  }

  function pathOf(id) {
    const l = locations.find((x) => String(x.id) === String(id));
    return l ? l.path : '';
  }

  function refreshLocationSelects(selectId) {
    const keep = selectId !== undefined ? selectId : els.defaultLoc.value;
    els.defaultLoc.innerHTML = locOptions(keep);
    els.newLocParent.innerHTML = '<option value="">— Top level —</option>' + locOptions(els.newLocParent.value, false);
    document.querySelectorAll('select[data-loc-select]').forEach((s) => {
      const v = s.value; s.innerHTML = locOptions(v);
    });
  }

  function addHistory(text, link) {
    els.historyCard.hidden = false;
    const li = document.createElement('li');
    li.innerHTML = link ? '<a href="' + esc(link) + '">' + esc(text) + '</a>' : esc(text);
    els.history.prepend(li);
  }

  /* Scan results open in a pop-up sheet over the page. */
  function showDest() {
    if (!els.camDest) return;
    const opt = els.defaultLoc.selectedOptions[0];
    const path = opt && opt.value ? (opt.dataset.path || opt.textContent.trim()) : '';
    els.camDest.textContent = path ? 'New books go to ' + path : 'New books are not stored anywhere yet';
  }

  function setResult(html) {
    els.result.innerHTML = html;
    els.sheet.hidden = !html;
    document.body.classList.toggle('sheet-open', !!html);
  }

  function closeSheet() {
    clearTimeout(closeSheet.timer);
    setResult('');
    // lastCode is kept, so the camera doesn't re-open the same book that is still in view.
    busy = false;
    ready();
  }

  function ready() {
    busy = false;
    if (els.continuous.checked && camera.active) {
      camera.resume();
    } else if (!camera.active) {
      els.code.value = '';
      els.code.focus();
    }
  }

  /* ---------- lookup and render ---------- */

  async function lookup(raw) {
    const code = String(raw || '').trim();
    if (!code || busy) return;
    const t = Date.now();
    if (code === lastCode && t - lastCodeAt < 3000) return; // same barcode seen twice in a row
    lastCode = code; lastCodeAt = t;
    busy = true;
    camera.pause();
    els.code.value = code;
    setResult('<div class="result muted">Looking up ' + esc(code) + '…</div>');
    let data;
    try {
      data = await api('lookup', undefined, 'code=' + encodeURIComponent(code));
    } catch (e) {
      setResult('<div class="result flash flash-error">Lookup failed: ' + esc(e.message) + '</div>');
      beep(false);
      busy = false;
      return;
    }
    if (data.in_library.length) {
      beep(true);
      renderExisting(data);
      addHistory('Found: ' + data.in_library[0].title + ' → ' + (data.in_library[0].location_path || 'not stored'),
        'book.php?id=' + data.in_library[0].id);
      busy = false; // the pop-up stays open until the person closes it or taps Scan next
      return;
    }
    beep(!!data.metadata);
    if (data.metadata && els.quickAdd.checked) {
      await addBook(bookFromLookup(data, els.defaultLoc.value));
      return;
    }
    renderNew(data);
    busy = false;
  }

  /* Words search by title or author. A barcode has digits and no spaces
     (that also covers ISBNs and labels such as BOX-012). */
  function looksLikeName(text) {
    return /\s/.test(text) || !/\d/.test(text);
  }

  async function search(q) {
    if (busy) return;
    busy = true;
    camera.pause();
    setResult('<div class="result muted">Searching for “' + esc(q) + '”…</div>');
    let data;
    try {
      data = await api('search', undefined, 'q=' + encodeURIComponent(q));
    } catch (e) {
      setResult('<div class="result flash flash-error">Search failed: ' + esc(e.message) + '</div>');
      busy = false;
      return;
    }
    renderSearch(q, data);
    busy = false;
  }

  function renderSearch(q, data) {
    let html = '<div class="result"><h2>Results for “' + esc(q) + '”</h2>';
    if (data.library.length) {
      html += '<h3>In your library</h3>';
      for (const b of data.library) {
        html += '<div class="book-row">' + coverHtml(b.cover_url) +
          '<div class="book-info"><div class="title"><a href="book.php?id=' + b.id + '">' + esc(b.title) + '</a></div>' +
          '<div class="muted">' + esc(b.authors || '') + '</div>' +
          '<div class="where">' + whereHtml(b.location_path) + '</div></div></div>';
      }
    }
    if (data.catalog.length) {
      html += '<h3>Scanned before, not in your library</h3>';
      data.catalog.forEach((c, i) => {
        html += '<div class="book-row">' + coverHtml(c.cover_url) +
          '<div class="book-info"><div class="title">' + esc(c.title) + '</div>' +
          '<div class="muted">' + esc(c.authors || '') + '</div>' +
          '<button class="btn" data-add="' + i + '">Add to library</button></div></div>';
      });
    }
    if (!data.library.length && !data.catalog.length) {
      html += '<p class="muted">Nothing in your library or in books you scanned before matches.</p>';
    }
    html += '<div class="actions"><button class="btn" data-act="newtitle">Add “' + esc(q) + '” as a new book</button>' +
      '<button class="btn" data-act="asbarcode">Look it up as a barcode</button></div></div>';
    setResult(html);

    els.result.querySelectorAll('[data-add]').forEach((btn) => {
      btn.onclick = () => {
        const c = data.catalog[Number(btn.dataset.add)];
        renderNew({
          code: { raw: c.barcode || c.isbn13 || '', isbn13: c.isbn13, isbn10: c.isbn10, is_isbn: !!c.isbn13 },
          metadata: Object.assign({}, c, { source: 'books you scanned before' }),
        });
      };
    });
    els.result.querySelector('[data-act=newtitle]').onclick = () => {
      renderNew({ code: { raw: '', isbn13: null, isbn10: null, is_isbn: false }, metadata: { title: q } },
        false, 'New book');
    };
    els.result.querySelector('[data-act=asbarcode]').onclick = () => {
      busy = false;
      lastCode = '';
      lookup(q);
    };
  }

  function bookFromLookup(data, locationId) {
    const m = data.metadata || {};
    return {
      isbn13: data.code.isbn13 || '', isbn10: data.code.isbn10 || '', barcode: data.code.raw,
      title: m.title || '', subtitle: m.subtitle || '', authors: m.authors || '',
      publisher: m.publisher || '', published: m.published || '', pages: m.pages || '',
      cover_url: m.cover_url || '', description: m.description || '', location_id: locationId || '',
    };
  }

  function whereHtml(path) {
    return path ? '<span class="locpath">' + esc(path) + '</span>' : '<span class="tag tag--out">Not stored yet</span>';
  }

  function coverHtml(url) {
    return url
      ? '<img class="cover" src="' + esc(url) + '" alt="" referrerpolicy="no-referrer">'
      : '<div class="cover cover-empty" aria-hidden="true"></div>';
  }

  function renderExisting(data) {
    const copies = data.in_library;
    let html = '<div class="result found"><p class="result-state"><span class="tag tag--in">In your library</span>' +
      (copies.length > 1 ? ' <span class="muted">' + copies.length + ' copies</span>' : '') + '</p>';
    for (const b of copies) {
      html += '<div class="book-row" data-id="' + b.id + '">' + coverHtml(b.cover_url) +
        '<div class="book-info"><div class="title"><a href="book.php?id=' + b.id + '">' + esc(b.title) + '</a></div>' +
        '<div class="muted">' + esc(b.authors || '') + '</div>' +
        '<div class="belongs shelfmark"><span class="shelfmark-label">Belongs in</span>' +
        '<span class="shelfmark-place">' + (b.location_path ? esc(b.location_path) : '<span class="tag tag--out">Not stored yet</span>') + '</span></div>' +
        (b.notes ? '<div class="muted small">' + esc(b.notes) + '</div>' : '') +
        '<div class="row move-row"><select data-loc-select aria-label="Move to">' + locOptions(b.location_id) + '</select>' +
        '<button class="btn" data-act="move">Move</button>' +
        '<button class="btn danger" data-act="delete">Remove from library</button></div>' +
        '</div></div>';
    }
    html += '<div class="actions"><button class="btn" data-act="copy">Add another copy</button>' +
      '<button class="btn primary" data-act="next">Scan next</button></div></div>';
    setResult(html);

    els.result.querySelectorAll('.book-row').forEach((row) => {
      const id = row.dataset.id;
      row.querySelector('[data-act=move]').onclick = async () => {
        const loc = row.querySelector('select').value;
        try {
          const r = await api('move_book', { id: id, location_id: loc });
          row.querySelector('.belongs strong').textContent = r.book.location_path || 'Not stored anywhere yet';
          addHistory('Moved: ' + r.book.title + ' → ' + (r.book.location_path || 'not stored'), 'book.php?id=' + id);
        } catch (e) { alertBox(e.message); }
      };
      row.querySelector('[data-act=delete]').onclick = async () => {
        if (!confirm('Remove this book from your library?')) return;
        try {
          await api('delete_book', { id: id });
          const title = row.querySelector('.title').textContent;
          row.outerHTML = '<p class="muted">Removed “' + esc(title) + '”.</p>';
          addHistory('Removed: ' + title);
        } catch (e) { alertBox(e.message); }
      };
    });
    els.result.querySelector('[data-act=copy]').onclick = () => {
      const b = copies[0];
      renderNew({
        code: data.code,
        metadata: { title: b.title, subtitle: b.subtitle, authors: b.authors, cover_url: b.cover_url, source: 'your library' },
      }, true);
    };
    els.result.querySelector('[data-act=next]').onclick = closeSheet;
  }

  function renderNew(data, isCopy, headingHtml) {
    const m = data.metadata;
    const b = bookFromLookup(data, els.defaultLoc.value);
    let heading;
    if (headingHtml) heading = headingHtml;
    else if (isCopy) heading = 'Another copy';
    else if (m) heading = 'New book <span class="h-note">Details from ' + esc(m.source) + '</span>';
    else if (data.code.is_isbn) heading = 'New book <span class="h-note">Not in Open Library or Google Books</span>';
    else heading = 'Not an ISBN barcode <span class="h-note">No details online</span>';

    // Nothing online: send the person to the full form, with photos and what Open Library needs.
    const notOnline = !isCopy && !(m && m.source);
    let full = '';
    if (notOnline) {
      const q = new URLSearchParams({ new: '1', from: 'scan' });
      if (data.code.raw) { q.set('code', data.code.raw); q.set('nf', '1'); }
      if (b.title) q.set('title', b.title);
      if (els.defaultLoc.value) q.set('loc', els.defaultLoc.value);
      full = '<p class="ol-ask-short">Take a photo of the cover and the title page, and note the publisher and year. ' +
        'It will be tagged “For Open Library” so you can add it there later.</p>' +
        '<div class="actions"><a class="btn primary" href="book.php?' + q.toString() + '">Add details and photos</a>' +
        '<button type="button" class="btn" data-act="skip">Skip</button></div>' +
        '<details class="disclosure quick-add"><summary>Quick add with just the title</summary>';
    }

    setResult('<div class="result new"><h2>' + heading + '</h2>' + full +
      '<form id="addForm" class="book-row">' + coverHtml(b.cover_url) +
      '<div class="book-info grid-form">' +
      '<label class="wide">Title <input name="title" required value="' + esc(b.title) + '"></label>' +
      '<label class="wide">Author(s) <input name="authors" value="' + esc(b.authors) + '"></label>' +
      '<label>ISBN <input name="isbn13" value="' + esc(b.isbn13 || '') + '" inputmode="numeric"></label>' +
      '<label>Store in <select name="location_id" data-loc-select>' + locOptions(b.location_id) + '</select></label>' +
      '<label class="wide">Notes <input name="notes" placeholder="Optional"></label>' +
      '<div class="actions wide"><button type="submit" class="btn primary">Add to library</button>' +
      (notOnline ? '' : '<button type="button" class="btn" data-act="skip">Skip</button>') + '</div>' +
      '</div></form>' + (notOnline ? '</details>' : '') + '</div>');

    const form = $('addForm');
    form.onsubmit = async (ev) => {
      ev.preventDefault();
      const fd = new FormData(form);
      const book = Object.assign({}, b, Object.fromEntries(fd.entries()));
      if (!book.title.trim()) { form.title.focus(); return; }
      if (notOnline) book.ol_todo = 1;
      await addBook(book);
    };
    els.result.querySelector('[data-act=skip]').onclick = closeSheet;
    if (!camera.active) {
      (notOnline ? els.result.querySelector('a.btn.primary')
        : (b.title ? form.querySelector('button[type=submit]') : form.title)).focus();
    }
  }

  async function addBook(book) {
    try {
      const r = await api('add_book', book);
      const where = r.book.location_path || 'Not stored yet';
      setResult('<div class="result added">' + coverHtml(r.book.cover_url) +
        '<div><p class="result-state"><span class="tag tag--in">Added</span></p><h2 class="title"><a href="book.php?id=' + r.book.id + '">' + esc(r.book.title) + '</a></h2>' +
        '<div class="belongs shelfmark"><span class="shelfmark-label">Put it in</span><span class="shelfmark-place">' + esc(where) + '</span></div></div></div>');
      addHistory('Added: ' + r.book.title + ' → ' + where, 'book.php?id=' + r.book.id);
      // Remember the location the person used, ready for the next book.
      if (book.location_id !== undefined) {
        els.defaultLoc.value = book.location_id;
        localStorage.setItem('booklib.defaultLoc', book.location_id);
      }
      // Close the pop-up by itself, ready for the next book.
      closeSheet.timer = setTimeout(closeSheet, 1200);
    } catch (e) {
      alertBox('Could not add the book: ' + e.message);
      busy = false;
    }
  }

  function alertBox(msg) {
    const d = document.createElement('div');
    d.className = 'flash flash-error';
    d.textContent = msg;
    els.result.prepend(d);
    els.sheet.hidden = false;
    document.body.classList.add('sheet-open');
    beep(false);
  }

  /* ---------- camera ---------- */

  const FORMATS = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39'];

  const camera = {
    active: false, paused: false, stream: null, detector: null, zxing: null, timer: null,

    async start() {
      if (!window.isSecureContext || !navigator.mediaDevices) {
        els.camNote.hidden = false;
        els.camNote.textContent = 'The camera only works over https. Open this site with https:// (DirectAdmin can add a free Let’s Encrypt certificate).';
        return;
      }
      try {
        this.stream = await navigator.mediaDevices.getUserMedia({
          audio: false,
          video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
        });
      } catch (e) {
        els.camNote.hidden = false;
        els.camNote.textContent = 'Could not open the camera: ' + e.message;
        return;
      }
      els.camWrap.hidden = false;
      els.camWrap.classList.remove('paused');
      document.body.classList.add('cam-open');
      showDest();
      els.camNote.hidden = true;
      this.active = true;
      this.paused = false;
      els.camBtn.textContent = 'Camera on';

      if ('BarcodeDetector' in window) {
        try {
          const supported = await window.BarcodeDetector.getSupportedFormats();
          const formats = FORMATS.filter((f) => supported.includes(f));
          if (formats.includes('ean_13')) this.detector = new window.BarcodeDetector({ formats });
        } catch (e) { this.detector = null; }
      }
      if (this.detector) {
        els.video.srcObject = this.stream;
        await els.video.play().catch(() => {});
        this.loopNative();
      } else {
        await this.startZxing();
      }
    },

    loopNative() {
      clearTimeout(this.timer);
      if (!this.active) return;
      this.timer = setTimeout(async () => {
        if (!this.paused && els.video.readyState >= 2) {
          try {
            const codes = await this.detector.detect(els.video);
            if (codes.length) this.onCode(codes[0].rawValue);
          } catch (e) { /* frame not ready */ }
        }
        this.loopNative();
      }, 120);
    },

    async startZxing() {
      if (!window.ZXing) {
        await new Promise((resolve, reject) => {
          const s = document.createElement('script');
          s.src = 'assets/vendor/zxing.min.js';
          s.onload = resolve; s.onerror = reject;
          document.head.appendChild(s);
        }).catch(() => null);
      }
      if (!window.ZXing) {
        els.camNote.hidden = false;
        els.camNote.textContent = 'Could not load the barcode reader.';
        return;
      }
      const Z = window.ZXing;
      const hints = new Map();
      hints.set(Z.DecodeHintType.POSSIBLE_FORMATS, [
        Z.BarcodeFormat.EAN_13, Z.BarcodeFormat.EAN_8, Z.BarcodeFormat.UPC_A,
        Z.BarcodeFormat.UPC_E, Z.BarcodeFormat.CODE_128, Z.BarcodeFormat.CODE_39,
      ]);
      this.zxing = new Z.BrowserMultiFormatReader(hints, 150);
      // ZXing attaches the stream to the video itself and waits for it to
      // start, so the video must not already be playing this stream.
      this.zxing.decodeFromStream(this.stream, els.video, (result) => {
        if (result && !this.paused) this.onCode(result.getText());
      }).catch((e) => {
        els.camNote.hidden = false;
        els.camNote.textContent = 'Barcode reader stopped: ' + e;
      });
    },

    onCode(text) {
      // Ignore the barcode we just handled while it is still in view.
      if (this.paused || busy || text === lastCode) return;
      lookup(text);
    },

    pause() { this.paused = true; els.camWrap.classList.add('paused'); },
    resume() { this.paused = false; els.camWrap.classList.remove('paused'); },

    stop() {
      this.active = false;
      clearTimeout(this.timer);
      if (this.zxing) { try { this.zxing.reset(); } catch (e) {} this.zxing = null; }
      if (this.stream) this.stream.getTracks().forEach((t) => t.stop());
      this.stream = null;
      els.video.srcObject = null;
      els.camWrap.hidden = true;
      document.body.classList.remove('cam-open');
      els.camBtn.textContent = 'Use camera';
    },
  };

  /* ---------- wire up ---------- */

  els.form.addEventListener('submit', (ev) => {
    ev.preventDefault();
    const text = els.code.value.trim();
    if (!text) return;
    lastCode = '';
    if (looksLikeName(text)) search(text);
    else lookup(text);
  });
  els.camBtn.onclick = () => (camera.active ? camera.stop() : camera.start());
  els.camStop.onclick = () => camera.stop();
  els.sheetClose.onclick = closeSheet;
  els.sheet.addEventListener('click', (ev) => { if (ev.target === els.sheet) closeSheet(); });
  document.addEventListener('keydown', (ev) => {
    if (ev.key !== 'Escape') return;
    if (!els.sheet.hidden) closeSheet();
    else if (camera.active) camera.stop();
  });
  els.defaultLoc.onchange = () => { localStorage.setItem('booklib.defaultLoc', els.defaultLoc.value); showDest(); };
  ['continuous', 'quickAdd'].forEach((k) => {
    const saved = localStorage.getItem('booklib.' + k);
    if (saved !== null) els[k].checked = saved === '1';
    els[k].onchange = () => localStorage.setItem('booklib.' + k, els[k].checked ? '1' : '0');
  });

  els.newLocBtn.onclick = async () => {
    const name = els.newLocName.value.trim();
    if (!name) { els.newLocName.focus(); return; }
    try {
      const r = await api('add_location', { name, kind: els.newLocKind.value, parent_id: els.newLocParent.value });
      locations = r.locations;
      refreshLocationSelects(String(r.id));
      localStorage.setItem('booklib.defaultLoc', String(r.id));
      els.newLocName.value = '';
      addHistory('New location: ' + pathOf(r.id));
    } catch (e) { alertBox(e.message); }
  };

  // Suggestions under the scan box while typing a title or author.
  if (window.BookSuggest) {
    window.BookSuggest(els.code, {
      onPick(it) {
        lastCode = '';
        busy = false;
        camera.pause();
        if (it.type === 'library') {
          const b = it.b;
          els.code.value = b.title;
          renderExisting({
            code: { raw: b.barcode || '', isbn13: b.isbn13, isbn10: b.isbn10, is_isbn: !!b.isbn13 },
            in_library: [b],
          });
        } else if (it.type === 'catalog') {
          const c = it.c;
          els.code.value = c.title;
          renderNew({
            code: { raw: c.barcode || c.isbn13 || '', isbn13: c.isbn13, isbn10: c.isbn10, is_isbn: !!c.isbn13 },
            metadata: Object.assign({}, c, { source: 'books you scanned before' }),
          });
        } else if (it.type === 'author') {
          els.code.value = it.a.name;
          search(it.a.name);
        } else {
          search(it.q);
        }
        return true;
      },
    });
  }

  api('locations').then((r) => {
    locations = r.locations;
    const saved = localStorage.getItem('booklib.defaultLoc');
    if (saved !== null && (saved === '' || locations.some((l) => String(l.id) === saved))) {
      els.defaultLoc.value = saved;
    }
  }).catch(() => {});

  window.addEventListener('pagehide', () => camera.stop());
})();
