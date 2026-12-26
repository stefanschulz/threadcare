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
  // a confirmation can be closed, and fades by itself after a while; warnings and errors stay. Fading leaves the room it
  // took, so that nothing below moves under the pointer
  document.querySelectorAll('p.notice.ok').forEach(function (notice) {
    var close = document.createElement('button');
    var timer;
    var wait = function () {
      timer = window.setTimeout(function () { notice.classList.add('gone'); }, Math.max(8000, notice.textContent.length * 70));
    };
    close.type = 'button';
    close.className = 'close';
    close.setAttribute('aria-label', 'Close');
    close.textContent = '×';
    close.addEventListener('click', function () {
      window.clearTimeout(timer);
      notice.remove();
    });
    wait();
    // not while it is being read
    notice.addEventListener('mouseenter', function () { window.clearTimeout(timer); });
    notice.addEventListener('mouseleave', wait);
    notice.appendChild(close);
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
  // Passkeys (docs/PHASE5.md 3.3), copied from ThreadSafe. The binary values travel as base64url. Nothing is kept in the page.
  var toBytes = function (text) {
    var b64 = text.replace(/-/g, '+').replace(/_/g, '/');
    while (b64.length % 4) { b64 += '='; }
    var raw = atob(b64);
    var out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) { out[i] = raw.charCodeAt(i); }
    return out.buffer;
  };
  var toText = function (buffer) {
    var bytes = new Uint8Array(buffer);
    var raw = '';
    for (var i = 0; i < bytes.length; i++) { raw += String.fromCharCode(bytes[i]); }
    return btoa(raw).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  };
  var passkeyError = function (error, what) {
    return error && error.shown ? error.shown
      : error && error.name === 'NotAllowedError' ? 'The request was cancelled or ran out of time.'
      : error && error.name === 'InvalidStateError' ? 'This device has a passkey for this site already.'
      : error && error.name === 'NotSupportedError' ? 'This device cannot do what is asked for.'
      : 'The browser could not ' + what + (error && error.name ? ' (' + error.name + ')' : '') + '.';
  };

  // <form id="passkey-add"> asks for the options (the password again), lets the browser make the passkey and sends the answer
  var passkeyForm = document.getElementById('passkey-add');
  if (passkeyForm) {
    var message = document.getElementById('passkey-message');
    var say = function (text, kind) {
      message.textContent = text;
      message.className = 'notice ' + (kind || '');
      message.hidden = !text;
    };
    passkeyForm.addEventListener('submit', function (event) {
      event.preventDefault();
      if (!(window.PublicKeyCredential && navigator.credentials && navigator.credentials.create)) {
        say('This browser cannot make passkeys.', 'error');
        return;
      }
      var button = passkeyForm.querySelector('button[type="submit"]');
      button.disabled = true;
      say('Asking the server …', 'ok');
      passkeyForm.elements.step.value = 'options';
      window.fetch(passkeyForm.getAttribute('action'), { method: 'POST', body: new URLSearchParams(new FormData(passkeyForm)) })
        .then(function (response) { return response.json(); })
        .then(function (data) {
          if (!data.options) { throw { shown: data.error || 'The server refused.' }; }
          var o = data.options;
          o.challenge = toBytes(o.challenge);
          o.user.id = toBytes(o.user.id);
          (o.excludeCredentials || []).forEach(function (c) { c.id = toBytes(c.id); });
          say('Confirm on your device …', 'ok');
          return navigator.credentials.create({ publicKey: o });
        })
        .then(function (credential) {
          var response = credential.response;
          var fields = passkeyForm.elements;
          fields.clientDataJSON.value = toText(response.clientDataJSON);
          fields.attestationObject.value = toText(response.attestationObject);
          fields.transports.value = (response.getTransports ? response.getTransports() : []).join(',');
          fields.password.value = '';
          fields.step.value = 'register';
          passkeyForm.submit(); // not through this listener
        })
        .catch(function (error) {
          say(passkeyError(error, 'make the passkey'), 'error');
          button.disabled = false;
          passkeyForm.elements.password.value = '';
        });
    });
  }

  // <form id="passkey-login"> on the login page: asks for a challenge, lets the device sign it, sends the answer
  var passkeyLogin = document.getElementById('passkey-login');
  if (passkeyLogin) {
    passkeyLogin.addEventListener('submit', function (event) {
      event.preventDefault();
      var message = document.getElementById('passkey-login-message');
      var say = function (text, kind) {
        message.textContent = text;
        message.className = 'notice ' + kind;
        message.hidden = !text;
      };
      if (!(window.PublicKeyCredential && navigator.credentials && navigator.credentials.get)) {
        say('This browser cannot log in with a passkey.', 'error');
        return;
      }
      var button = passkeyLogin.querySelector('button');
      button.disabled = true;
      say('Confirm on your device …', 'ok');
      passkeyLogin.elements.step.value = 'options';
      window.fetch(passkeyLogin.getAttribute('action'), { method: 'POST', body: new URLSearchParams(new FormData(passkeyLogin)) })
        .then(function (response) { return response.json(); })
        .then(function (data) {
          if (!data.options) { throw { shown: data.error || 'The server refused.' }; }
          data.options.challenge = toBytes(data.options.challenge);
          return navigator.credentials.get({ publicKey: data.options });
        })
        .then(function (credential) {
          var response = credential.response;
          var fields = passkeyLogin.elements;
          fields.namedItem('id').value = toText(credential.rawId);
          fields.clientDataJSON.value = toText(response.clientDataJSON);
          fields.authenticatorData.value = toText(response.authenticatorData);
          fields.signature.value = toText(response.signature);
          fields.userHandle.value = response.userHandle ? toText(response.userHandle) : '';
          fields.step.value = 'login';
          passkeyLogin.submit(); // not through this listener
        })
        .catch(function (error) {
          say(passkeyError(error, 'use the passkey'), 'error');
          button.disabled = false;
        });
    });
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
