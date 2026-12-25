/* Suggestions while typing: matching authors, books in your library and
   books scanned before. Used on the Scan page and the search boxes. */
(function () {
  'use strict';

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({
      '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[c]));
  }

  // Words get suggestions. Digits without spaces are a barcode or ISBN,
  // so a barcode scanner typing into the box is left alone.
  function wantsSuggestions(text) {
    return text.length >= 2 && (/\s/.test(text) || !/\d/.test(text));
  }

  function attach(input, opts) {
    opts = opts || {};
    const box = document.createElement('ul');
    box.className = 'suggest';
    box.hidden = true;
    box.setAttribute('role', 'listbox');
    input.setAttribute('autocomplete', 'off');
    input.parentElement.classList.add('suggest-wrap');
    input.parentElement.appendChild(box);

    let timer = null;
    let seq = 0;
    let items = [];
    let active = -1;

    function hide() {
      box.hidden = true;
      items = [];
      active = -1;
    }

    function highlight(i) {
      active = i;
      box.querySelectorAll('li[data-i]').forEach((li) => {
        li.classList.toggle('active', Number(li.dataset.i) === i);
      });
      const el = box.querySelector('li.active');
      if (el) el.scrollIntoView({ block: 'nearest' });
    }

    async function load(q) {
      const mine = ++seq;
      let data;
      try {
        const res = await fetch('api.php?action=search&q=' + encodeURIComponent(q), { credentials: 'same-origin' });
        data = await res.json();
      } catch (e) {
        return;
      }
      if (mine !== seq || input.value.trim() !== q || data.error) return;
      render(q, data);
    }

    function render(q, data) {
      items = [];
      (data.authors || []).forEach((a) => items.push({ type: 'author', a }));
      (data.library || []).slice(0, 6).forEach((b) => items.push({ type: 'library', b }));
      (data.catalog || []).slice(0, 4).forEach((c) => items.push({ type: 'catalog', c }));
      items.push({ type: 'all', q });

      let html = '';
      if (items.length === 1) html += '<li class="s-none">No books match yet</li>';
      items.forEach((it, i) => {
        if (it.type === 'author') {
          html += '<li role="option" data-i="' + i + '"><span class="s-main"><span class="s-title">' + esc(it.a.name) + '</span>' +
            '<span class="s-sub">Author, ' + it.a.books + ' book' + (it.a.books === 1 ? '' : 's') + ' in your library</span></span>' +
            '<span class="tag">Author</span></li>';
        } else if (it.type === 'library') {
          html += '<li role="option" data-i="' + i + '"><span class="s-main"><span class="s-title">' + esc(it.b.title) + '</span>' +
            (it.b.authors ? '<span class="s-sub">' + esc(it.b.authors) + '</span>' : '') +
            '<span class="s-where">' + (it.b.location_path ? esc(it.b.location_path) : 'Not stored yet') + '</span></span>' +
            '<span class="tag tag--in">In</span></li>';
        } else if (it.type === 'catalog') {
          html += '<li role="option" data-i="' + i + '"><span class="s-main"><span class="s-title">' + esc(it.c.title) + '</span>' +
            (it.c.authors ? '<span class="s-sub">' + esc(it.c.authors) + '</span>' : '') + '</span>' +
            '<span class="tag tag--out">Scanned before</span></li>';
        } else {
          html += '<li role="option" data-i="' + i + '" class="s-all">Search for “' + esc(it.q) + '”</li>';
        }
      });
      box.innerHTML = html;
      box.hidden = false;
      active = -1;
    }

    function pick(it) {
      hide();
      seq++;
      if (opts.onPick && opts.onPick(it) !== false) return;
      // Default (search boxes): go to the right page.
      if (it.type === 'library') location.href = 'book.php?id=' + it.b.id;
      else if (it.type === 'catalog') location.href = 'book.php?new=1&catalog=' + it.c.id;
      else if (it.type === 'author') location.href = 'books.php?q=' + encodeURIComponent(it.a.name);
      else if (input.form) input.form.requestSubmit ? input.form.requestSubmit() : input.form.submit();
    }

    input.addEventListener('input', () => {
      clearTimeout(timer);
      const q = input.value.trim();
      if (!wantsSuggestions(q)) {
        seq++;
        hide();
        return;
      }
      timer = setTimeout(() => load(q), 200);
    });
    input.addEventListener('keydown', (ev) => {
      if (box.hidden) return;
      if (ev.key === 'ArrowDown') { ev.preventDefault(); highlight(Math.min(active + 1, items.length - 1)); }
      else if (ev.key === 'ArrowUp') { ev.preventDefault(); highlight(Math.max(active - 1, 0)); }
      else if (ev.key === 'Escape') { hide(); }
      else if (ev.key === 'Enter' && active >= 0) { ev.preventDefault(); pick(items[active]); }
    });
    // mousedown fires before the input loses focus, so the tap isn't lost.
    box.addEventListener('mousedown', (ev) => {
      const li = ev.target.closest('li[data-i]');
      if (!li) return;
      ev.preventDefault();
      pick(items[Number(li.dataset.i)]);
    });
    input.addEventListener('blur', () => setTimeout(hide, 150));
    if (input.form) input.form.addEventListener('submit', () => { clearTimeout(timer); seq++; hide(); });

    return { hide };
  }

  window.BookSuggest = attach;
  document.querySelectorAll('input[data-suggest]').forEach((el) => attach(el));
})();
