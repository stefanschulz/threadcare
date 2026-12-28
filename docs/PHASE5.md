# Stage 5: login with a passkey

Status: built (2026-12-20). Package 7: with 0.1.0-rc.10 the owner updated the real host and logged in with the computer's own passkey; a phone and a password manager were not tried there. The decisions of section 6 are taken.

The password and the code from the app stay as they are. A passkey is a second way in: it is bound to the host name of the installation, so a copied login page cannot use it, and there is nothing to type.

## 1. Done when

- A passkey can be added, renamed and removed under *System > Security* (called *Sign-in* since 1.8.2; the plan keeps the old name).
- The login page offers it; one confirmation on the device (with its PIN, finger or face) logs in, without password or code.
- The password with the code works as before, with and without passkeys.
- `bin/threadcare admin passkey` lists and removes passkeys when the web interface cannot be reached.
- A real browser with a virtual authenticator has done the whole way in the Docker stack, and the owner has tried it on the real host.

| In | Out |
|---|---|
| passkey as a login of its own, counting as two factors | a passkey instead of the code after the password |
| up to 10 passkeys, names, what the device said about syncing | passkeys without a password set up (the setup stays password and code) |
| ES256, EdDSA (with `ext-sodium`), RS256 | checking the attestation of a device |
| the command line as the way back | a login offered inside the password field (conditional UI) |

A passkey does not help against someone who holds the unlocked device or a session cookie. A synced passkey is as safe as the account that syncs it.

## 2. What is taken from ThreadSafe

ThreadSafe has this since 1.2.0 and hardened it in 1.6.1 and 1.6.2 (its `docs/PHASE14.md`). The code is **copied from the current release**, with these changes included, as docs/CONCEPT.md 12.2 says for shared parts: copy first, make a library when both have settled. ThreadSafe itself is not changed.

| From ThreadSafe | To ThreadCare |
|---|---|
| `src/Auth/`: `Cbor`, `CoseKey`, `AuthenticatorData`, `ClientData`, `Base64Url`, `Passkeys`, `PasskeyStore`, `PasskeyCredential`, `StoredPasskey`, the three exceptions | `src/Auth/` |
| `src/Admin/PasskeyHost`, `src/Admin/LoginChallenge` | `src/Web/` |
| the passkey section of `public/app.js` | `public/app.js` |
| its unit tests, the software authenticator, the test vectors (made with a virtual authenticator, no real data) | `tests/` |
| `tests/stack/passkey-browser.mjs`, `passkeys.sh` | `tests/stack/`, adapted |

About 1400 lines of security code then exist in both projects. **A security fix in one of them must be looked at in the other**; AGENTS.md gets a line that says so.

## 3. Design

### 3.1 Where passkeys work

Only over https (or on `localhost`), only with a host name, never with an IP address. The name is taken from the request; `X-Forwarded-*` is not read. The name is fixed when a passkey is added: after a move to another host name the passkeys are dead, and the password with the code is the way in. The address of the page (scheme, name and port) is written down with the passkeys, and a login from another one is refused. The page says why when passkeys cannot be used.

A PHP with neither `ext-openssl` nor `ext-sodium` cannot check a passkey: the page says so and none can be added. Neither is added to the requirements of an installation.

### 3.2 Login

The login page gets a button *Log in with a passkey*. Asking for it stores nothing on the server: the challenge travels in a signed cookie (`LoginChallenge`), valid for 5 minutes. A challenge that has logged somebody in is kept until it would have run out, so that it does so once. A failed login is written to `data/auth.log`, as is a signature counter that goes backwards (a copied key), which is refused.

A passkey login gives the session both factors (`factor`), with a new session token, as the code does today. The device must have checked the user (`userVerification: required`).

### 3.3 Managing

A new tab *System > Security*: the passkeys with name, date added, last use and whether the device syncs them; add, rename, remove. Adding and removing ask for the password again (throttled as the login is) and end all other sessions.

### 3.4 Files and the way back

`data/passkeys.json` (with its lock file, mode 0600), and the key and the used challenges of `LoginChallenge`. No migration and no new data format: an older release ignores the files, so going back a release opens nothing and locks nobody out.

- `admin passkey list | remove NAME | remove-all`; a removal ends all sessions
- `admin password` and `admin two-factor off` leave the passkeys; INSTALL.md says to run `remove-all` as well when someone else may have been in.
- The setup of a new account removes a `passkeys.json` that is there. Deleting `account.json` to start over must not leave the old passkeys as a way in.

## 4. Tests

Unit: the copied tests, plus the login and the page in ThreadCare's own classes (challenge used twice, another origin, another host name, no user verification, a removed passkey, the setup over an old file, a session that only asked is no login). Stack: Chrome with a virtual authenticator adds a passkey, logs out, logs in with it, removes it.

Not provable here: real devices. That is package 7.

## 5. Work packages

One commit each, `Phase 5, work package N: ...`.

| N | Content |
|---|---|
| 1 | the checks of a registration and a login, copied with their tests |
| 2 | store, host name, `admin passkey`, the setup removing old passkeys |
| 3 | *System > Security*: add, rename, remove, and the script |
| 4 | the login with a passkey |
| 5 | the browser proof in the Docker stack |
| 6 | documentation: WEB.md, INSTALL.md, AGENTS.md, CHANGELOG.md |
| 7 | the owner's try on the real host: a phone, a password manager, the computer's own passkey |

## 6. Decisions

The owner took the recommendations (2026-12-20).

| # | Question | Decided |
|---|---|---|
| 1 | Also offer a passkey instead of the code, after the password (ThreadSafe does)? | No. A passkey alone is already the stronger login; a third way adds code and little else. |
| 2 | A setting for the address, for a proxy that ends https (`web.passkeyOrigin` in ThreadSafe)? | Only if needed. If the login page of an installation warns that the connection is not encrypted although the browser shows https, package 2 adds it. The owner's host, behind nginx, shows no such warning (2026-12-20): not needed there, so not planned. |
| 3 | A new tab *Security*, or a section of an existing one? | A new tab. |
