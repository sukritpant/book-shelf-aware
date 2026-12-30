// Move several books at once: tick books, pick a place, press Move.
(function () {
  'use strict';
  var form = document.getElementById('bulk');
  if (!form) return;
  var all = document.getElementById('bulkAll');
  var bar = document.getElementById('moveBar');
  var count = document.getElementById('moveCount');
  var scope = document.getElementById('moveScope');
  var clear = document.getElementById('moveClear');
  var total = parseInt(form.getAttribute('data-total'), 10) || 0;
  var picks = Array.prototype.slice.call(form.querySelectorAll('input.pick'));

  function update() {
    var n = picks.filter(function (p) { return p.checked; }).length;
    var everything = scope && scope.checked;
    if (everything) n = total;
    bar.hidden = n === 0;
    document.body.classList.toggle('moving', n > 0);
    count.textContent = n + (n === 1 ? ' book' : ' books') + ' selected';
    all.checked = picks.length > 0 && picks.every(function (p) { return p.checked; });
    all.indeterminate = !all.checked && picks.some(function (p) { return p.checked; });
    picks.forEach(function (p) { p.disabled = !!everything; });
  }

  all.addEventListener('change', function () {
    picks.forEach(function (p) { p.checked = all.checked; });
    if (!all.checked && scope) scope.checked = false;
    update();
  });
  picks.forEach(function (p) { p.addEventListener('change', update); });
  if (scope) scope.addEventListener('change', update);
  clear.addEventListener('click', function () {
    picks.forEach(function (p) { p.checked = false; });
    if (scope) scope.checked = false;
    update();
  });
  form.addEventListener('submit', function (ev) {
    var sel = form.querySelector('select[name="to"]');
    var dest = sel.options[sel.selectedIndex];
    var n = scope && scope.checked ? total : picks.filter(function (p) { return p.checked; }).length;
    var place = dest.getAttribute('data-path') || dest.textContent.replace(/^[\s—]+|[\s—]+$/g, '');
    if (!window.confirm('Move ' + n + (n === 1 ? ' book' : ' books') + ' to ' + place + '?')) ev.preventDefault();
  });
  update();
})();
