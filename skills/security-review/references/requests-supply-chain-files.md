### Server-Side Request Forgery (SSRF) (issue #169)
Walk every code path the diff adds or modifies that issues an outbound request whose destination is influenced by user input — a request parameter, a webhook payload field, a header, an uploaded file's contents, or a column originally populated from any of those — against `@rules/security/backend.md` *Server-Side Request Forgery (SSRF)* (and the frontend / mobile mirrors for client surfaces).

**Grep for the sinks first, then trace the URL back to its source:**
- **Laravel HTTP client** — `Http::get(`, `Http::post(`, `Http::put(`, `Http::patch(`, `Http::delete(`, `Http::head(`, `Http::send(`, `->baseUrl(`, `Http::pool(`
- **Guzzle** — `->request(`, `->sendAsync(`, `new Client(`, `'base_uri' =>`
- **cURL** — `curl_init(`, `CURLOPT_URL`
- **Stream wrappers that are outbound requests in disguise** — `file_get_contents(`, `fopen(`, `copy(`, `readfile(`, `getimagesize(`, `simplexml_load_file(`, `DOMDocument::load`
- **Feature shapes** — webhook-callback registration, avatar / favicon / OG-preview fetchers, "import from URL", any SDK endpoint configurable from input

Raise a finding when the traced path reaches the sink without **all** of: a scheme allow-list rejecting `file://` / `gopher://` / `dict://` / `php://` / `data://`; a host **allow**-list (never a deny-list); rejection of loopback / link-local (`169.254.169.254`) / RFC-1918 / ULA / internal suffixes **after resolution**, not on the string; redirects disabled or **every hop** re-validated (both Laravel and Guzzle follow redirects by default, so a validated first hop proves nothing); and an explicit timeout plus response-size cap.

State the **reachable entry point** in the finding, per the attack-surface rule above — an unauthenticated endpoint that returns the fetched body is a different finding from a queued job whose output nobody sees. Severity: **Critical** when the sink is reachable unauthenticated or by a low-privilege caller, when the response is observable, or when cloud metadata / an internal admin surface is reachable; **High** otherwise, including blind SSRF. The **Suggested Fix** routes the URL through one central validator (a validation rule, a Data Validator, or a `SafeUrl` value object) rather than repeating the checks per call site, and pairs it with `withoutRedirecting()` and a timeout.

A DNS-rebinding gap left open (host validated, then re-resolved by the client) is a finding. An author who accepts the trade-off states it, with the reason, in the PR description — never in a code comment. That statement is context for the reviewer, not a waiver: there is no "note" tier, so the gap stays a finding at its severity until the sink closes it. Scope boundary — disabled TLS on the same request belongs to *Malicious Code & Supply-Chain Indicators (issue #549)* below, and a user-supplied browser redirect target is an open redirect; raise one finding per violation, never two for the same line.

### Malicious Code & Supply-Chain Indicators (issue #549)
Walk every line the diff adds or modifies in application code, shell / deploy / CI scripts, `composer.json` / `package.json` script hooks, and installer hooks against `@rules/security/backend.md` *Malicious Code & Supply-Chain Indicators* (and the frontend / mobile mirrors for client surfaces). Raise a finding on each indicator:
- **Silent remote fetch** — `curl -s` / `wget -q` fetching a payload, especially piped to an interpreter (`| sh`, `| bash`, `| php`).
- **Disabled TLS validation** — `curl -k` / `--insecure`, `CURLOPT_SSL_VERIFYPEER => false`, Guzzle `'verify' => false`, `NODE_TLS_REJECT_UNAUTHORIZED=0`, trust-all certificate managers.
- **Suppressed error output** — `2>/dev/null` / `&>/dev/null` on a security-relevant command, `@`-suppressed calls, `error_reporting(0)`, empty `catch {}`.
- **Hidden file + detached background process** — writes to `/tmp` / hidden dot-files combined with `&` / `nohup` / `setsid` / `disown` / detached `proc_open`.

Severity: **Critical** when the indicator maps to active RCE / MITM / persistence (silent fetch piped to a shell, TLS off on a credential request, both halves of the dropper pattern); **High** otherwise. Provide the four reproducer fields per the Critical / High requirement.

### File Handling

**TYPE / TRANSPORT layer** (this section owns the accept decision):
- unsafe uploads (extension, MIME, signature) — extension allow-list, declared-vs-actual MIME mismatch, magic-byte / signature check, double extension (`evil.php.jpg`), path traversal in filename, executability in webroot
- path traversal
- execution risk (files in webroot)

> **Scope boundary:** This section owns the TYPE / TRANSPORT surface (accept decision). The file CONTENT / RENDER surface (active content executed when the file's bytes, name, or metadata are later rendered or served) is owned by `@rules/security/backend.md` *Malicious File Upload Content (issue #680)* — **raise one finding per violation, never both**. A single upload sink that fails both surfaces produces the type/transport finding for the accept decision and the content/render finding for the output decision, on distinct lines; never two findings for the same line.

**CONTENT / RENDER layer** (cross-check `@rules/security/backend.md` *Malicious File Upload Content (issue #680)*):
- stored XSS from file content rendered as HTML
- SVG with `<script>` / `on*` handlers served inline
- CSV / Excel formula injection (leading `=`, `+`, `-`, `@`, `\t`, `\r`)
- HTML / JS in filenames or metadata rendered into DOM without escaping
- polyglot files served from application origin without `nosniff` / CSP
- missing `Content-Disposition: attachment` or `X-Content-Type-Options: nosniff` on upload-serving endpoints
