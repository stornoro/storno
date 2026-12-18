# Storno ANAF Agent

Local mTLS proxy for ANAF SPV declarations — supports hardware USB tokens (SafeNet eToken, Feitian, certSIGN, Bit4id).

## Why?

ANAF SPV API requires mTLS (mutual TLS) authentication. Romanian digital certificates are typically stored on hardware USB tokens where private keys are **non-exportable** — the server cannot use them. This agent runs on your local machine and proxies mTLS requests using `curl`, which natively accesses OS certificate stores and PKCS#11 hardware tokens.

## Installation

```bash
# From the project root
cd agent
npm install
npm run build
```

## Usage

```bash
# Start the agent
npx storno-agent start

# Check if running
npx storno-agent status

# List certificates from your OS/hardware token
npx storno-agent certificates

# Configure PKCS#11 module (Linux/macOS; known vendor modules are auto-detected)
npx storno-agent config --pkcs11-module /usr/lib/libeTPkcs11.so

# Change port (default: 17394)
npx storno-agent config --port 17394

# Add a trusted timestamp to documents signed here ("none" switches it off)
npx storno-agent config --timestamp-url http://timestamp.example.com

# Show current configuration
npx storno-agent config --show

# Sign PDF files on this computer (see "Signing documents on this computer")
npx storno-agent sign contract.pdf ~/Documents/de-semnat
```

## API Endpoints

The agent listens on `http://127.0.0.1:17394` (localhost only).

### `GET /health`

```json
{ "status": "ok", "version": "1.0.0", "platform": "darwin" }
```

### `GET /certificates`

Lists certificates from the OS certificate store or hardware token.

```json
{
  "certificates": [
    {
      "id": "ABC123...",
      "subject": "CN=POPESCU ION",
      "issuer": "certSIGN",
      "notAfter": "2027-01-15T00:00:00.000Z",
      "source": "keychain"
    }
  ]
}
```

### `POST /proxy`

Proxy an mTLS request to ANAF. Requires `X-Storno-Agent: 1` header.

**Request:**
```json
{
  "url": "https://webserviced.anaf.ro/SPVWS2/rest/cerere?tip=D394&cui=12345678",
  "method": "POST",
  "headers": {
    "Authorization": "Bearer eyJ...",
    "Content-Type": "application/xml"
  },
  "body": "<?xml version=\"1.0\"?>...",
  "certificateId": "ABC123..."
}
```

**Response:**
```json
{
  "statusCode": 200,
  "headers": { "content-type": "application/json" },
  "body": "{\"id_solicitare\": \"5000012345\"}"
}
```

## Remembered PIN (1.7.8+)

`POST /pin {certificateId, pin}` checks the PIN on the token (PKCS#11: one `pkcs11-tool --login`; Keychain/Windows certificates are accepted as given) and stores it in the OS secure store under `pin:cert:<id>` (see `monitor/secrets.ts`). `GET /pin/:certificateId` → `{stored, store}`, `DELETE /pin/:certificateId` forgets it (and the in-memory copy). `GET /certificates` adds `pinStored` per certificate and `secretStore`.

Every certificate route (`/proxy`, `/batch`, `/sign`, `/sign-and-submit`, `/batch-sign-and-submit`, `/spv-web-request`) and monitor enrollment fill a missing `pin` from the store (`pin-store.ts: withStoredPin`); a monitor enrollment's own `pin:<companyId>` counts for its certificate too. Without a PIN from either source the proxy still answers `PIN_REQUIRED` — nothing goes to ANAF unauthenticated.

## Automatic SPV monitoring (1.7.0+)

The agent can poll the ANAF SPV inbox on a schedule while the web app is closed. Enrollment happens from the web app (Company → ANAF → *Monitorizare SPV automată*), which posts the company, certificate id, PIN and a scoped Storno API key (`declaration.view`, `declaration.submit`) to the agent.

- Secrets go to the OS secure store: macOS Keychain (`security`), Windows DPAPI (PowerShell `ConvertFrom-SecureString`), Linux `secret-tool`, or `~/.storno-agent/secrets.json` (mode 0600) as a fallback. Only the schedule lives in `~/.storno-agent/monitor.json`.
- Scheduler: first tick 90 s after start, then every 15 min it runs any entry whose interval (1–24 h) has elapsed. A tick that arrives much later than scheduled means the machine slept: the run waits 60 s for the USB token to re-enumerate. "Token not ready" errors (`pkcs11 engine::object not found`, `CKR_TOKEN_NOT_PRESENT`, …) are retried after 20/40/90 s before counting as a failure (`isTransientTokenError`). Failures back off (interval × (1 + failures), capped at 24 h). One company syncs at a time.
- One cycle = `POST /api/v1/spv/sync-prepare` → `listaMesaje` with the certificate → `POST /api/v1/spv/sync-agent-result` → `descarcare` for each pending PDF → `POST /api/v1/spv/documents/{id}/agent-document`.
- Declaration queue (1.9.0+): every tick, for every enabled company and independent of the sync interval, the agent files what the backend queued before it syncs. `GET /api/v1/declarations/agent-queue` → for each item `GET /declarations/{id}/prepare?operation=submit` → sign and upload with the certificate and PIN of the enrollment (same code as `/sign-and-submit`, `signing/submit-declaration.ts`) → `POST /declarations/{id}/agent-result` with `{statusCode, body}`, or `{error}` when ANAF could not be reached (PIN redacted). The backend decides whether to retry. One declaration at a time; a failure on one does not stop the rest. A 409 `C168_IN_PROCESSING` from prepare leaves the declaration queued. A PIN the token refuses stops the queue for that company until the stored PIN changes, so the token is not locked. Cloud certificates that need approval per signature are skipped (logged once). The outcome is in `monitor.json` as `lastQueueRunAt` and `lastQueueResult {filed, failed, skipped}`; older files without these fields load as before.
- Endpoints: `GET /monitor`, `POST /monitor`, `DELETE /monitor/:companyId`, `POST /monitor/:companyId/run` (all require `X-Storno-Agent: 1`; CORS restricted to app.storno.ro). `apiBase` must be a storno.ro host.

## Signing documents on this computer

The agent signs PDF files with the certificate on your token, without the Storno site. The
original is never changed: the signed copy is written next to it as `<name>-semnat.pdf`. A file
that already has a signed copy is skipped, so a stopped batch can be run again.

Three ways in, all using the same code and the same saved preference:

| Where | What it does |
|---|---|
| Menu bar icon (macOS) | Shown while the agent runs. "Semnează documente…" picks files or folders and signs them, "Alege poziția semnăturii…" opens the placement panel. |
| Finder, right-click on PDF files (macOS) | "Semnează cu Storno", at the bottom of the menu. A system service of the menu bar helper app, registered when the agent starts. Nothing to enable. |
| Windows and Linux tray icon | The same menu as on macOS. Windows: a Windows PowerShell script (`~/.storno-agent/tray.ps1`, Windows Forms `NotifyIcon`). Linux: `~/.storno-agent/tray.py`, which needs `python3` with the GTK 3 and AppIndicator (Ayatana) bindings and a desktop that shows indicators; without them there is no icon and the rest works. `src/integration/tray.ts`. |
| Windows Explorer, right-click on PDF files | "Semnează cu Storno". A registry entry under `HKCU\Software\Classes\SystemFileAssociations\.pdf\shell`, written when the agent starts. |
| Linux file managers, PDF files | "Semnează cu Storno" directly in the right-click menu in KDE Dolphin and under Scripts in GNOME Files. Written when the agent starts. No "Open With" entry, so the agent can never become the default PDF opener. |
| Command line (all systems) | `storno-agent sign <files or folders>` |

One click signs only when nothing is left to ask: a saved position, a saved certificate and a
remembered PIN. Otherwise the placement panel opens in the browser at
`https://agent.storno.ro:17394/ui/sign/<session>`. There you place the box by clicking or dragging
on the page, or with a quick position, type the PIN and sign the whole batch. "Ține minte poziția
și certificatul" saves the choice for next time. A wrong PIN stops the batch at once, so the token
is not locked by repeated attempts.

Explorer and some Linux file managers start one process per selected file. The agent gathers the
calls that arrive within a moment of each other into one batch, so a selection of twenty files is
one signing run with one notification, or one panel, and files that arrive while a run is in
progress are added to it. The Windows entry runs `sign --quick --agent-only`: with the agent stopped it
says so and signs nothing, instead of one process per file each trying the PIN. The Windows and Linux entries were written from the platform rules and
are not yet tried on those systems, and neither is the tray icon. `STORNO_AGENT_NO_MENUBAR=1`
switches the icon off on every system.

### `storno-agent sign`

```
storno-agent sign <file.pdf | folder>... [options]

  --position <p>     bottom-right | bottom-center | bottom-left | top-right | top-center | top-left
  --page <n>         first | last | page number (default: last)
  --box x,y,w,h      exact box, as fractions of the page from its top-left corner
  --invisible        sign without a visible box
  --cert <id>        certificate to use (see: storno-agent certificates)
  --out-dir <dir>    write the signed copies into one folder
  --suffix <text>    ending of the signed copy's name (default: -semnat)
  --overwrite        replace existing signed copies instead of skipping
  --pin-stdin        read the PIN from standard input (first line)
  --save             remember certificate, position, suffix and folder as the preference
  --panel            open the placement panel for these files (the agent must be running)
  --quick            what the right-click action runs: sign with the saved preference and show
                     a notification, or open the panel when a choice is missing
  --dry-run          list what would be signed and where, sign nothing
  --show-preferences print the saved preference and exit
```

The PIN is taken, in this order, from `--pin-stdin`, the `STORNO_AGENT_PIN` environment variable,
the remembered PIN, or a hidden prompt in the terminal. It is never accepted as an argument.
Progress goes to stderr (done over total, ETA, signed / skipped / failed). Exit code 0 means every
file was signed or skipped, 1 means at least one failed or the batch stopped, 2 means the command
line was wrong.

Limits: 40 MB per file, 500 files per panel session. Encrypted or password-protected PDFs are
refused. Signatures already in a document stay valid, the new one is added as an incremental
update. The signature is `adbe.pkcs7.detached`.

### Trusted timestamp (optional)

By default the signing time in a document is the clock of the computer. With a time-stamping
authority configured, each signature also carries an RFC 3161 token from that authority, as the
`signatureTimeStampToken` attribute:

```bash
storno-agent config --timestamp-url http://timestamp.example.com   # switch on
storno-agent config --timestamp-url none                            # switch off
```

Use the address given by the provider of the certificate, or any RFC 3161 service. Only the
SHA-256 hash of the signature value is sent, never the document. The token is best effort: when
the authority does not answer within 15 seconds or refuses, the document is still signed and the
result says "Semnat fără marcă temporală" with the reason. An authority that asks for a user and
password is not supported.

The agent checks that the token answers its own request (same hash, same nonce). Whether the
authority is trusted is decided by whoever validates the document. Certificates signed through
the macOS Keychain may produce a CMS encoding the agent does not patch; those documents are
signed without the timestamp and say so.

### Signing from another device (1.11.0+)

With remote signing switched on, a PDF can be signed from the Storno mobile app or from a
browser on another computer, while the token stays plugged into this one. Paid Storno plans.

It is switched on, off and unlocked only from the Storno web app open on this computer
(Settings, "Semnare de la distanță"), through these local routes. Every `POST` needs the header
`X-Storno-Agent: 1`, and a page served over plain `http` is refused. The settings page shows a
short code (the fingerprint of this agent's public key); the phone shows the same code the
first time it signs with this computer, to be compared by eye.

| Route | What it does |
|---|---|
| `GET /remote` | State: `enabled`, `locked`, `wrongPins`, `lastSeenAt`, `lastError`, `lastSignedAt`, `publicKey`, `name`, `platform` |
| `POST /remote/prepare` | Creates the agent's Curve25519 key pair if it has none, returns the public key |
| `POST /remote` | Switches on with `{agentId, apiBase, apiKey, apiTokenId, companyId, organizationId}` from the account |
| `POST /remote/unlock` | Lifts the lock set after wrong PINs |
| `POST /remote/disable` | Switches off and deletes both keys |

The agent opens no port for this. While switched on it asks the Storno server every 3 seconds
whether a request waits (every 30 seconds while locked), which also tells the account that the
computer is on and the token is plugged in.

What the agent enforces, whatever the server sends:

- The PIN comes only from the sealed message (NaCl box for this agent's key). The PIN remembered
  on this computer is never used for a remote request.
- The sealed message names the request, the SHA-256 of each document, the certificate, and
  whether and where the signature is drawn. All of these are taken from under the seal; what the
  server relays next to it is ignored. A downloaded file with another hash is not signed, and a
  PIN sealed for another request is refused.
- A request past its deadline is refused (3 minutes from the moment it was sent), also between
  two documents of the same request. A request id seen before is not signed a second time.
- A failed attempt ends the request after one try. Two failed attempts in a row with the same
  certificate lock remote signing until `POST /remote/unlock` is called from this computer.
  Any signer failure counts, not only one worded as a wrong PIN. Only a signature made with that
  certificate clears its count. Switching remote signing off and on does not clear it.
- Only certificates whose PIN the agent itself hands to the key are offered: PKCS#11 tokens on
  macOS and Linux, smart card keys (CNG) on Windows. Keychain identities on macOS and
  certificates that need no PIN are refused.
- The PIN must be 4 to 64 printable ASCII characters without spaces.
- Documents over 20 MB are refused, measured on what arrives.
- The server must be a `storno.ro` host over `https`, the same rule as for SPV monitoring
  (`localhost` is accepted for development). A self-hosted Storno on another domain cannot use
  remote signing yet.

On macOS the menu bar menu shows a line while remote signing is on ("Semnare de la distanță:
activă" or "blocată după PIN greșit") with a shortcut to the settings page.

A macOS or Windows notification says each time a document was signed remotely or a request
failed. If the account disconnects this computer, or the plan no longer includes the feature,
the agent switches remote signing off by itself. It does so only on the backend's own refusal;
a 403 or 404 from a proxy or a maintenance page is retried.

### Files and settings

| Path | Content |
|---|---|
| `~/.storno-agent/signing.json` | Saved preference: certificate, position, suffix, output folder. No PIN. |
| `~/.storno-agent/ipc-token` | Random token, mode 0600, replaced at every agent start. Proves a request comes from a program of this user. |
| `~/.storno-agent/remote.json` | Remote signing state: on or off, the account's agent id, the wrong-PIN count, the lock. No PIN and no key. The private key and the API key are in the OS secure store. |
| `STORNO_AGENT_NO_MENUBAR=1` | Start the agent without the menu bar icon. |

### Building

`npm run build` and `npm run bundle` copy the panel (`src/ui/sign.*`) and pdf.js into `dist/ui`
and `build/ui` (`npm run ui:copy -- <folder>`). `scripts/build-menubar.sh [arm64|x64] [output.app]`
builds the menu bar helper from `src/menubar/main.swift` as a small app, `Storno Agent Menu.app`,
and needs the Xcode command line tools; `scripts/create-macos-app.sh` calls it and places the
helper in `Contents/Helpers` of the app bundle. Without the helper the agent runs as before, with
no icon and no right-click entry.

The helper is an app of its own because the right-click entry is a system service (`NSServices`
in its `Info.plist`), and macOS hands a service call only to the app that declares it. The agent
registers the helper with `lsregister` at start, since apps outside `/Applications` are not
scanned for services. Called while no agent runs, the helper signs through the agent binary next
to it and quits. Its log is `~/.storno-agent/menu.log`. A development build left in
`build/Storno Agent Menu.app` has the same bundle id and can take over the service from an
installed app: unregister it with `lsregister -u` and delete it when done.

#### Developer ID signing and notarization

`scripts/create-macos-app.sh` signs in one of two ways:

| Environment | Result |
|---|---|
| nothing set | Ad hoc seal. macOS shows the "unidentified developer" flow on first open. |
| `MACOS_SIGN_IDENTITY` | Signed with that "Developer ID Application" identity, hardened runtime (`scripts/entitlements.plist`), Apple's timestamp. |
| plus `MACOS_NOTARY_KEY_PATH`, `MACOS_NOTARY_KEY_ID`, `MACOS_NOTARY_ISSUER` | Also notarized with that App Store Connect API key and stapled. Opens without a Gatekeeper warning. |

The release workflow does the same when the repository has the secrets `MACOS_CERT_P12_BASE64`
(the certificate with its private key, base64 of a `.p12`), `MACOS_CERT_PASSWORD`,
`MACOS_NOTARY_KEY_BASE64` (base64 of the `.p8`), `MACOS_NOTARY_KEY_ID` and `MACOS_NOTARY_ISSUER`.
Without them it falls back to the ad hoc seal.

Check a build without running it: `spctl --assess --type execute --verbose=2 "Storno Agent.app"`
answers `source=Notarized Developer ID`. Do not start a build to see whether it works: the agent
treats any unknown argument as `start` and replaces the agent already running on that computer.

#### Self-update on macOS

Inside an app bundle the update replaces the whole app with `storno-agent-macos-<arch>.zip` from
the release, after checking the published SHA-256, the version inside, the code signature, and,
when the running app is signed by an Apple team, that the new one is signed by the same team. A
bare binary outside a bundle is replaced on its own, as on Windows and Linux.

Agents up to 1.10.0 update the old way, binary only, and re-seal ad hoc. For them:

The self-update replaces only the agent binary, so an agent that updated itself has no helper, or
an old one. At start the agent compares the helper's version with its own and, when they differ,
downloads `storno-agent-menu-macos-<arch>.zip` from its own release, checks it against the
published SHA-256 and installs it (`src/integration/menubar-install.ts`). A bare binary outside an
app bundle keeps the helper in `~/.storno-agent/Helpers`.

Notifications go through the helper too, so they carry the Storno icon. On the Mac this was
built on, macOS listed "Storno Agent" under System Settings, Notifications with notifications
switched off and never asked, so the request was refused ("Notifications are not allowed for
this application"). Until the user switches them on there, notifications fall back to `osascript`
and show the Script Editor icon.

The packaged binary carries the panel and the icons as pkg assets, listed in `pkg.config.json`
and passed with `--config` by every `package*` script. Without that file pkg includes none of
them and the panel answers 404.

The menu bar icon is the Storno mark in one colour, a vector in `src/icons/menubar.pdf` (the same
shape as `menubar.svg`), drawn as a template image so macOS colours it like the system icons. On a Mac with a
notch and a full menu bar, macOS would place a new icon under the notch, so the helper stores a
first position near the right edge (`NSStatusItem Preferred Position StornoAgent` in the
`ro.storno.agent` defaults). Cmd-drag moves it, and the new place is kept.

## Platform Support

| Platform | Certificate Access | How |
|----------|-------------------|-----|
| macOS | Keychain + USB tokens | `security find-identity` / SecureTransport curl for tokens with a CryptoTokenKit driver; `pkcs11-tool` + Homebrew `curl --engine pkcs11` for vendor PKCS#11 middleware (see below) |
| Windows | Windows Certificate Store | PowerShell `Get-ChildItem Cert:\` / SChannel curl |
| Linux | PKCS#11 hardware tokens | `pkcs11-tool` / `curl --engine pkcs11` |

## Security

- Binds to `127.0.0.1` only — never exposed to the network
- CORS restricted to Storno origins (`https://app.storno.ro`, `http://localhost:3000`)
- URL allowlist: only `webserviced.anaf.ro` and `epatrim.anaf.ro`
- Custom header `X-Storno-Agent: 1` required on proxy requests
- XML piped via stdin to curl, never passed as CLI arguments
- 120s timeout to accommodate hardware token PIN dialogs
- Remote signing: off by default, switched on only from this computer, PIN sealed end to end,
  document hashes checked before signing, locked after two wrong PINs. See "Signing from
  another device".
- Local signing: a signing session names a fixed list of files and can be opened only with the
  token in `~/.storno-agent/ipc-token`, and never by a request that carries an `Origin` header,
  so no website can start one. The panel's routes answer only to the agent's own origin, under a
  strict Content-Security-Policy, and read or write nothing outside the session's file list.

## Supported Hardware Tokens

- SafeNet eToken (Thales)
- Longmai mToken CryptoID (CertDigital) — see macOS note below
- Feitian ePass
- Bit4id miniLector
- certSIGN
- Any PKCS#11-compatible token (configure module path)

### macOS tokens without a Keychain driver (e.g. Longmai mToken CryptoID)

Some middleware installs only a PKCS#11 library and no CryptoTokenKit
extension, so the certificate never appears in Keychain and Apple's curl
cannot use it. The agent then goes through OpenSSL's `pkcs11` engine, which
needs a Homebrew toolchain of the **same CPU architecture as the module**:

```bash
# Recommended: self-contained toolchain in ~/.storno-agent/toolchain-<arch>
# (no sudo, no Homebrew, nothing else on the machine is touched; delete the
# folder to uninstall). Pass the architecture of the module, which
# `storno-agent certificates` prints. Takes a few minutes.
./scripts/build-pkcs11-toolchain.sh x86_64   # Longmai standard driver on Apple Silicon
./scripts/build-pkcs11-toolchain.sh arm64    # arm64 / universal modules

# Alternative: Homebrew of the matching architecture
brew install curl libp11 opensc                                   # arm64 module
arch -x86_64 /usr/local/bin/brew install curl libp11 opensc       # x86_64 module, needs Intel Homebrew
```

`storno-agent certificates` prints the detected module, its architecture and
anything still missing. On such tokens the certificates are private objects,
so the list shows a single placeholder until the PIN is entered in the app.

## Configuration

Stored in `~/.storno-agent/config.json`:

```json
{
  "port": 17394,
  "allowedOrigins": ["https://app.storno.ro", "http://localhost:3000"],
  "pkcs11Module": null,
  "curlPath": "curl",
  "opensslPath": null,
  "pkcs11ToolPath": null,
  "timestampUrl": null
}
```

## Troubleshooting

### No certificates found
- Ensure your hardware token is plugged in
- On macOS: check Keychain Access for your certificate
- On Linux: configure the PKCS#11 module path with `storno-agent config --pkcs11-module`
- On Windows: ensure the certificate is in your Personal certificate store

### Port already in use
- Another agent instance may be running. Check with `storno-agent status`
- Change the port with `storno-agent config --port <number>`

### The site says "Agentul de semnare nu ruleaza" while the agent is running

The browser refuses the agent when the `agent.storno.ro` certificate has expired, and the site cannot tell that apart from a stopped agent. Look at the `TLS:` line in the log: `EXPIRED` means the agent is waiting for a new certificate from `get.storno.ro/agent/tls.json`. It checks 5 seconds after start and every 12 hours, so restarting the agent picks up a published renewal at once.

### Where is the log?
- The app runs with no terminal; every console line is also appended to `~/.storno-agent/agent.log` (rotated at 5 MB, `agent.log.1` kept). The PIN is redacted.
- The SPV monitor retries "token not ready" errors (20/40/90 s) and transient network errors such as `Connection reset by peer` or a timeout (5/15/45 s) before a run counts as failed.

### curl errors
- Ensure `curl` is installed and supports your platform's TLS backend
- On macOS: the built-in curl uses SecureTransport (supports Keychain)
- On Linux: curl must be compiled with `--with-engine` for PKCS#11 support

## Maintainers: the agent.storno.ro certificate

The agent serves HTTPS on `agent.storno.ro` (DNS A record to 127.0.0.1) with a Let's Encrypt certificate that lives 90 days. One copy is embedded in the binary (`src/certs.ts`), and every installed agent downloads the current one from `https://get.storno.ro/agent/tls.json`. If that file holds an expired certificate, the agent is unreachable from the browser for every user.

```bash
scripts/renew-tls.sh                  # issue a new certificate now, publish tls.json, rewrite src/certs.ts
scripts/renew-tls.sh --if-due         # renew only under 30 days left; otherwise check Cloudflare and ssh
scripts/renew-tls.sh --publish-only   # do not touch src/certs.ts (what the scheduled run uses)
scripts/renew-tls.sh --embed-only     # rewrite src/certs.ts from the current certificate, nothing else
scripts/install-renew-schedule.sh     # install the weekly LaunchAgent (--uninstall removes it)
```

Setup on the Mac that renews: `~/.acme.sh` with the account for `agent.storno.ro`, Cloudflare credentials in `~/.acme.sh/account.conf` (`SAVED_CF_Key` + `SAVED_CF_Email`, or `CF_Token` scoped to Zone:DNS:Edit on storno.ro), and the ssh alias `server` with write access to `/storage/www/storno/deploy/download/tls.json`.

Schedule:

- Mac: LaunchAgent `ro.carcabot.storno-renew-tls`, Mondays 04:15, runs `~/.storno-agent/bin/renew-tls.sh --if-due --publish-only` and appends to `~/.storno-agent/renew-tls.log`. It runs a copy because launchd and cron may not read a checkout under `~/Desktop` ("Operation not permitted"). Run `install-renew-schedule.sh` again after every change to `renew-tls.sh`.
- Production host: `/usr/local/bin/storno-agent-tls-watch.sh` (source: `scripts/tls-expiry-watch.sh`), daily at 08:30 from root's crontab. It sends a Telegram message when the published certificate has under 20 days left, has expired, or cannot be read.

Recovery when the certificate has expired: run `scripts/renew-tls.sh` by hand, confirm `published: <date>` at the end, then restart the local agent. Installed agents recover within 12 hours, or at once when the user restarts the agent. Before cutting an agent release, run `scripts/renew-tls.sh --embed-only` and commit `src/certs.ts` so a fresh install starts with a valid certificate.
