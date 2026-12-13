// The only script of ThreadCare, and no page needs it: <button data-copy="#id"> copies the text of that element. Such buttons
// are hidden until this file runs (class "js-only"). Copied from ThreadSafe.
(function () {
  'use strict';
  document.documentElement.classList.add('js');

  var copy = function (text, button) {
    var done = function (ok) {
      var old = button.getAttribute('data-label') || button.textContent;
      button.setAttribute('data-label', old);
      button.textContent = ok ? 'Copied' : 'Select it and copy by hand';
      window.setTimeout(function () { button.textContent = old; }, 2000);
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
      return;
    }
    // without HTTPS there is no clipboard object
    var area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.className = 'offscreen';
    document.body.appendChild(area);
    area.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    document.body.removeChild(area);
    done(ok);
  };

  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('button[data-copy]') : null;
    var source = button ? document.querySelector(button.getAttribute('data-copy')) : null;
    if (source) {
      copy(source.textContent, button);
    }
  });
}());
