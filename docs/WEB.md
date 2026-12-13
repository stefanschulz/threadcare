# The web interface

Installation: [INSTALL.md](../INSTALL.md). Code: `public/index.php`, `src/Web/`, `src/Auth/`.

## Pages

Addresses are relative (`?page=...`), so no rewriting and no fixed directory is needed. There is no script.

| Page | Content |
|---|---|
| overview | per site: state, pending updates, system, PHP, last read; below it the cron address and its last call |
| `?page=site&id=…` | facts, pending and installed components, *Read now*, remove |
| `?page=add` | name and pairing string |
| `?page=mail` | mail settings, test mail, the error of the last attempt to send |

## What the states mean

| State | Meaning |
|---|---|
| fresh | read within the last 36 hours; only such a site can be "up to date" |
| stale | the last reading is older |
| unreachable | no answer, or a server error |
| refused | the site answered something else: not paired, connector off, clocks more than 120 s apart |
| never read | added, not read yet |

"(old)" after the pending updates means that the list is not current; "(update check incomplete)" that the site could not ask all its update sources.

## Access

- One administrator, `admin`. The password is stored as a hash (Argon2id, else bcrypt).
- The second factor (TOTP, ten recovery codes) is mandatory: with the password alone, nothing else is open.
- A session ends after 2 hours without a request, after 12 hours in any case. Its cookie is `HttpOnly`, `SameSite=Strict`, and `Secure` over HTTPS.
- Every change is a POST that needs the token of the session and must come from a page of ThreadCare.
- Wrong setup keys, passwords and codes are slowed down (up to 5 minutes between attempts) and noted in `data/auth.log`. The limit is per installation, not per address: somebody who keeps guessing also delays you.
- Behind a proxy that ends HTTPS, PHP does not see HTTPS: the cookie is then not marked `Secure`, and the pages warn.

## Files in `data/`

| Path | Content |
|---|---|
| `account.json`, `two-factor.json` | the login |
| `sessions/` | logins |
| `sites/`, `readings/` | the sites with their connector secrets, and what was read |
| `cron-secret.php`, `cron.lock` | the cron address |
| `mail.json`, `mail-state.json` | mail settings (with the SMTP password), what was mailed |
| `setup-key.php` | only until the password is set |
| `attempts-*`, `auth.log` | the slowing down of wrong attempts |
