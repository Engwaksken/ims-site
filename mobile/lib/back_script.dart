/// Run in the page when the phone's back button is pressed. Closes what is open on top
/// (a three-dot row menu, a question, a pop-up window) and answers true; false means
/// nothing was open, so the app goes back a page.
const closeOpenLayerScript = '''
(function(){
  try {
    var menu = document.querySelector('[popover]:popover-open');
    if (menu) { menu.hidePopover(); return true; }
  } catch (e) { /* older WebView without popovers */ }
  var ask = document.querySelector('#hrDialog.show [data-hr-dialog="cancel"]');
  if (ask) { ask.click(); return true; }
  var open = Array.prototype.filter.call(document.querySelectorAll('.modal, dialog[open]'), function(m){
    return m.getClientRects().length > 0 && getComputedStyle(m).visibility !== 'hidden';
  });
  for (var i = open.length - 1; i >= 0; i--) {
    var close = open[i].querySelector('.modal-close, .close, .btn-close, [data-bs-dismiss="modal"], [data-close-modal]');
    // Just tried and still open: its button does not close it, so let Back leave the page.
    if (open[i].__imsBack && Date.now() - open[i].__imsBack < 5000) continue;
    if (close) { open[i].__imsBack = Date.now(); close.click(); return true; }
  }
  return false;
})()''';
