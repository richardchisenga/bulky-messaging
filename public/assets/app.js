// CSP-safe (external file). Select-all for bulk tables.
document.querySelectorAll('[data-select-all]').forEach(function (master) {
  master.addEventListener('change', function () {
    document.querySelectorAll('input[name="ids[]"]').forEach(function (c) { c.checked = master.checked; });
  });
});
document.querySelectorAll('[data-confirm]').forEach(function (el) {
  el.addEventListener('submit', function (ev) { if (!window.confirm(el.getAttribute('data-confirm'))) { ev.preventDefault(); } });
});
// Campaign form: template -> textarea, live character count.
(function () {
  var sel = document.querySelector('[data-template-select]'), ta = document.querySelector('[data-counter]'), out = document.querySelector('[data-counter-out]');
  if (sel && ta) { sel.addEventListener('change', function () { var o = sel.options[sel.selectedIndex]; if (o && o.dataset.body) { ta.value = o.dataset.body; ta.dispatchEvent(new Event('input')); } }); }
  if (ta && out) { var base = out.innerHTML; ta.addEventListener('input', function () { out.innerHTML = '<b>' + ta.value.length + ' characters</b> (template, before variables are filled). ' + base; }); }
})();
