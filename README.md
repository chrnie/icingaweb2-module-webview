# Icinga Web 2 Module: webview

An Icinga Web 2 module that embeds external web applications and dashboards inside the Icinga Web 2 interface by proxying their content server-side, bypassing the TLS/iframe restrictions that prevent direct embedding.

## Problem

Embedding external web applications via `<iframe>` inside Icinga Web 2 fails in practice for several reasons:

- **X-Frame-Options**: Many applications send `X-Frame-Options: DENY` or `SAMEORIGIN`, which browsers enforce to block embedding.
- **Content-Security-Policy (CSP)**: Modern apps use `frame-ancestors` directives to control which origins may embed them.
- **Mixed content**: If a target app runs on plain HTTP while Icinga Web 2 runs on HTTPS, browsers block the mixed-content request outright.
- **Same-origin policy**: JavaScript within the iframe cannot communicate across origins, breaking some app behaviours.

## Solution

Instead of pointing an `<iframe>` directly at the target URL, the module fetches the target content **server-side** (PHP/curl) and rewrites it before delivering it to the browser. From the browser's perspective it is talking to the same origin as Icinga Web 2, so all iframe restrictions are avoided.

## Architecture

```
Browser  ──iframe──►  Icinga Web 2 Controller  ──HTTP(S)──►  Target App
                        (rewrites URLs, strips
                         security headers)
```

### Components

#### 1. Module Configuration (`config.ini`)

Administrators define one or more named **views** in the module configuration. Each view specifies:

| Key | Description |
|-----|-------------|
| `url` | Base URL of the target application |
| `label` | Human-readable label shown in the navigation |
| `auth` | Optional: HTTP Basic Auth credentials (`user:password`) |
| `verify_ssl` | Whether to verify the target's TLS certificate (default: `true`) |
| `rewrite` | Whether to rewrite asset/link URLs (default: `true`) |

Example `config.ini`:

```ini
[grafana]
url        = "https://grafana.internal:3000"
label      = "Grafana"
verify_ssl = "1"

[kibana]
url        = "https://kibana.internal:5601"
label      = "Kibana"
verify_ssl = "1"
```

#### 2. Proxy Controller (`ProxyController.php`)

The core of the module. For every incoming request it:

1. Looks up the named view in the configuration.
2. Constructs the target URL by appending the requested path and query string.
3. Fetches the target URL using PHP's cURL extension (or `file_get_contents` with a stream context).
4. **Rewrites** absolute and relative URLs in the response body so that subsequent requests (assets, API calls, navigation) are routed back through the proxy controller instead of going directly to the target.
5. **Strips** or overrides response headers that would break embedding (`X-Frame-Options`, `Content-Security-Policy`, `Location` on redirects).
6. Forwards the (possibly rewritten) response body and appropriate content-type header to the browser.

URL rewriting covers:

- `href`, `src`, `action` attributes in HTML
- `url()` values in inline CSS
- `Location` headers for HTTP redirects

#### 3. Navigation Integration

The module registers itself with Icinga Web 2's navigation system. Each configured view appears as a menu entry (or dashboard pane) directly inside the Icinga Web 2 sidebar, making the external app feel like a native part of the interface.

Navigation entries are generated dynamically from `config.ini` so no code change is needed when adding or removing views.

#### 4. Icinga Web 2 Frame Layout

The proxied content is rendered inside a full-height `<iframe>` whose `src` points to the proxy controller URL. Using an iframe (rather than injecting raw HTML into the Icinga Web 2 DOM) keeps the external app's JavaScript and CSS isolated from the host page.

The iframe source origin is `https://icingaweb2.example.com/webview/proxy/<view-name>/...`, which is the same origin as Icinga Web 2, so the browser applies no cross-origin restrictions.

## Security Considerations

- **Access control**: Views are protected by Icinga Web 2's role/permission system. A dedicated permission (`webview/view/<name>`) can be used to restrict which users may open a particular view.
- **SSRF prevention**: The allowed target URLs are defined exclusively by administrators in `config.ini`; end users cannot supply arbitrary URLs to the proxy.
- **TLS verification**: Disabling `verify_ssl` should only be done in isolated lab environments; the default is to verify certificates.
- **Credential storage**: HTTP Basic Auth credentials in `config.ini` must be protected by appropriate file system permissions (readable only by the web-server user).
- **Header forwarding**: Sensitive request headers (e.g. `Authorization` from the Icinga Web 2 session) must not be forwarded to the target unless explicitly intended.

## Module Structure

```
icingaweb2-module-webview/
├── application/
│   ├── controllers/
│   │   └── ProxyController.php      # Proxy & view controller
│   └── views/
│       └── scripts/
│           └── proxy/
│               └── index.phtml      # Full-height iframe template
├── public/
│   └── css/
│       └── module.less              # Full-height iframe styles
├── configuration.php                # Navigation & menu registration
├── module.info                      # Module metadata
└── README.md
```

## Installation

1. Clone or symlink this repository into your Icinga Web 2 module path as `webview`:
   ```bash
   ln -s /path/to/icingaweb2-module-webview /usr/share/icingaweb2/modules/webview
   ```
2. Enable the module in the IW2 web UI or via CLI:
   ```bash
   icingacli module enable webview
   ```
3. Create `/etc/icingaweb2/modules/webview/config.ini` and define your views (see Configuration above).
4. Grant the permission `webview/view` to the appropriate Icinga Web 2 roles.

## Known Limitations

- **WebSocket connections** are not proxied; apps that rely on WebSockets (e.g. live Grafana panels) may degrade gracefully but real-time updates will not work.
- **JavaScript dynamic imports** (`import('/path')`) bypass the fetch/XHR shim and will not be proxied.
- **Single-page apps** with complex client-side routing may occasionally navigate outside the proxy scope.

## Requirements

- Icinga Web 2 >= 2.9
- PHP >= 7.4 with the `curl` extension enabled
- Network connectivity from the Icinga Web 2 server to the target applications
