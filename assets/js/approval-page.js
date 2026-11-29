/* GripMCP: approval page. "Approve anyway" stays greyed out until the impact check is acknowledged. */
(function () {
  var box = document.getElementById('gripmcp-ack');
  var button = document.getElementById('gripmcp-approve-button');
  var hint = document.getElementById('gripmcp-ack-hint');

  if (!box || !button) return;

  function sync() {
    button.disabled = !box.checked;
    if (hint) hint.hidden = box.checked;
  }

  box.addEventListener('change', sync);
  // The browser may restore a ticked box after this runs (back button, reload).
  window.addEventListener('pageshow', sync);
  sync();
})();
