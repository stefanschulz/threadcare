// The only script of ThreadCare, and no page needs it: <button data-copy="#id"> copies the text of that element (such buttons
// are hidden until this file runs, class "js-only"), and the switch of the colour scheme and the folding of the
// menu work without loading the page again (without this file they are forms). A button that reads sites shows that it
// is at it. Copied in part from ThreadSafe.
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

  // a cookie the server reads, for the directory ThreadCare lies in; an empty value removes it
  var keep = function (name, value) {
    var path = location.pathname.slice(0, location.pathname.lastIndexOf('/') + 1);
    document.cookie = name + '=' + value + '; Max-Age=' + (value ? 31536000 : 0) + '; Path=' + path + '; SameSite=Strict'
      + (location.protocol === 'https:' ? '; Secure' : '');
  };

  var fold = function (button) {
    var folded = button.value === 'collapsed';
    if (folded) {
      document.documentElement.setAttribute('data-nav', 'collapsed');
    } else {
      document.documentElement.removeAttribute('data-nav');
    }
    button.value = folded ? 'open' : 'collapsed';
    button.setAttribute('aria-expanded', folded ? 'false' : 'true');
    button.title = folded ? 'Unfold the menu' : 'Fold the menu';
    keep('tc_nav', folded ? 'collapsed' : '');
  };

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
    keep('tc_theme', automatic ? '' : theme);
  };

  // reading a site takes a while: the button says so until the next page is there
  document.addEventListener('submit', function (event) {
    var button = event.target.querySelector('button[data-busy]');
    if (!button) {
      return;
    }
    if (button.getAttribute('aria-busy') === 'true') {
      event.preventDefault(); // not a second time
      return;
    }
    button.setAttribute('data-label', button.textContent);
    button.setAttribute('aria-busy', 'true');
    button.textContent = button.getAttribute('data-busy');
  });
  // a running update takes its next step by itself; without this file the button does it
  // The step is asked for in the background: a host that gives up on a long request then costs an answer, not the page
  var auto = document.querySelector('form[data-auto]');
  if (auto && window.fetch && window.URLSearchParams) {
    var asked = false;
    var renew = function () { window.location.reload(); };
    var step = function () {
      if (asked) {
        return;
      }
      asked = true;
      var button = auto.querySelector('button');
      button.setAttribute('aria-busy', 'true');
      button.textContent = button.getAttribute('data-busy');
      window.fetch(auto.getAttribute('action'), { method: 'POST', body: new URLSearchParams(new FormData(auto)), redirect: 'manual' })
        .then(renew, function () { window.setTimeout(renew, 5000); });
    };
    auto.addEventListener('submit', function (event) {
      event.preventDefault();
      event.stopPropagation();
      step();
    });
    window.setTimeout(step, Number(auto.getAttribute('data-auto')) || 1500);
  }
  // below a choice stands what the chosen entry is about (the path of a backup profile)
  document.querySelectorAll('select[data-about]').forEach(function (select) {
    var about = document.querySelector(select.getAttribute('data-about'));
    select.addEventListener('change', function () {
      about.textContent = select.options[select.selectedIndex].getAttribute('data-about') || '';
    });
  });
  // "Back" may show the page as it was left
  window.addEventListener('pageshow', function () {
    document.querySelectorAll('button[aria-busy]').forEach(function (button) {
      button.removeAttribute('aria-busy');
      button.textContent = button.getAttribute('data-label');
    });
  });

  document.addEventListener('click', function (event) {
    var folder = event.target.closest ? event.target.closest('.fold button') : null;
    if (folder) {
      event.preventDefault();
      fold(folder);
      return;
    }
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
