// The only script of ThreadCare, and no page needs it: <button data-copy="#id"> copies the text of that element (such buttons
// are hidden until this file runs, class "js-only"), and the switch of the colour scheme works without loading the page again
// (without this file it is a form). Copied in part from ThreadSafe.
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

  // the cookie the server reads, for the directory ThreadCare lies in
  var choose = function (theme) {
    var automatic = theme !== 'light' && theme !== 'dark';
    if (automatic) {
      document.documentElement.removeAttribute('data-theme');
    } else {
      document.documentElement.setAttribute('data-theme', theme);
    }
    document.querySelectorAll('.theme button').forEach(function (other) {
      other.setAttribute('aria-pressed', other.value === theme ? 'true' : 'false');
    });
    var path = location.pathname.slice(0, location.pathname.lastIndexOf('/') + 1);
    document.cookie = 'tc_theme=' + (automatic ? '; Max-Age=0' : theme + '; Max-Age=31536000') + '; Path=' + path + '; SameSite=Strict'
      + (location.protocol === 'https:' ? '; Secure' : '');
  };

  document.addEventListener('click', function (event) {
    var scheme = event.target.closest ? event.target.closest('.theme button') : null;
    if (scheme) {
      event.preventDefault();
      choose(scheme.value);
      return;
    }
    var button = event.target.closest ? event.target.closest('button[data-copy]') : null;
    var source = button ? document.querySelector(button.getAttribute('data-copy')) : null;
    if (source) {
      copy(source.textContent, button);
    }
  });
}());
