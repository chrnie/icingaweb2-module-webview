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

Views can be managed through the **web UI** under *Configuration → Modules → webview → Web Views*, or by editing the INI file directly.

Each view supports the following keys:

| Key | Description |
|-----|-------------|
| `url` | Base URL of the target application |
| `label` | Human-readable label shown in the navigation |
| `auth` | Optional: HTTP Basic Auth credentials (`user:password`) |
| `verify_ssl` | Whether to verify the target's TLS certificate (default: `1`) |
| `groups` | Optional: comma-separated IW2 group names — only members of these groups can see and open this view |

Example `config.ini`:

```ini
[grafana]
url        = "https://grafana.internal:3000"
label      = "Grafana"
verify_ssl = "1"
groups     = "admins, monitoring-team"

[kibana]
url        = "https://kibana.internal:5601"
label      = "Kibana"
verify_ssl = "1"
```

#### 2. Proxy Controller (`ProxyController.php`)

The core of the module. For every incoming request it:

1. Looks up the named view in the configuration and checks group access.
2. Constructs the target URL by appending the requested path and query string.
3. Fetches the target URL using PHP's cURL extension, following redirects server-side.
4. **Rewrites** absolute and relative URLs in the response body so that subsequent requests (assets, API calls, navigation) are routed back through the proxy controller instead of going directly to the target.
5. **Strips** response headers that would break embedding (`X-Frame-Options`, `Content-Security-Policy`, `Location` on redirects).
6. Injects a small JavaScript shim that intercepts `fetch()` and `XMLHttpRequest` calls so that SPA API requests are also proxied.
7. Forwards the rewritten response body to the browser.

URL rewriting covers:

- `href`, `src`, `action` attributes in HTML
- `url()` values in CSS (inline and external)
- `Location` headers for HTTP redirects
- Runtime XHR / fetch calls (via injected JS shim)

#### 3. Web UI Configuration (`ConfigController.php`)

Administrators can manage views directly in the Icinga Web 2 UI under *Configuration → Modules → webview → Web Views* without touching the INI file.

Available actions:

- **Add** a new view with name, label, URL, SSL, auth and group fields
- **Edit** an existing view (credentials are preserved when the auth field is left blank)
- **Remove** a view with a confirmation step

#### 4. Group-based Access Control

When a view has `groups` set, only members of at least one of the listed groups can:

- See the view in the sidebar navigation
- Open the `proxy/index` page
- Trigger any proxied fetch request

Users not in the allowed groups receive a 404 (to avoid revealing the view's existence).

#### 5. Navigation Integration

The module registers itself with Icinga Web 2's navigation system. Each view the current user is allowed to access appears as a menu entry in the sidebar automatically — no code change is needed when adding or removing views.

#### 6. Icinga Web 2 Frame Layout

The proxied content is rendered inside a full-height `<iframe>` whose `src` points to the proxy controller URL. The iframe height is calculated dynamically via JavaScript (`window.innerHeight - iframe.getBoundingClientRect().top`) so it fills the available space regardless of IW2 theme or version.

## Security Considerations

- **Access control**: All proxy routes require the `webview/view` permission. Managing views requires `config/modules`.
- **Group restriction**: Per-view group lists are enforced both in the sidebar menu and in the controller — group membership is checked on every request.
- **SSRF prevention**: The allowed target URLs are defined exclusively by administrators; end users cannot supply arbitrary URLs to the proxy.
- **TLS verification**: Disabling `verify_ssl` should only be done in isolated lab environments; the default is to verify certificates.
- **Credential storage**: HTTP Basic Auth credentials in `config.ini` must be protected by appropriate file system permissions (readable only by the web-server user).
- **Header forwarding**: Sensitive request headers (e.g. `Authorization` from the IW2 session) are not forwarded to the target.

## Module Structure

```
icingaweb2-module-webview/
├── application/
│   ├── controllers/
│   │   ├── ConfigController.php     # Web UI: list, add, edit, remove views
│   │   └── ProxyController.php      # Reverse proxy & iframe wrapper
│   └── views/scripts/
│       ├── config/
│       │   ├── index.phtml          # View list table
│       │   ├── edit.phtml           # Add/edit form
│       │   └── remove.phtml         # Remove confirmation
│       └── proxy/
│           └── index.phtml          # Full-height iframe template
├── library/
│   └── Webview/
│       └── Forms/Config/
│           ├── WebviewForm.php      # Add/edit form class
│           └── ConfirmRemoveForm.php # Remove confirmation form
├── public/css/
│   └── module.less                  # Full-height iframe styles
├── configuration.php                # Navigation, permissions, config tab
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
3. Grant the permission `webview/view` to the appropriate IW2 roles.
4. Open *Configuration → Modules → webview → Web Views* and add your first view.

## Requirements

- Icinga Web 2 >= 2.9
- PHP >= 7.4 with the `curl` extension enabled
- Network connectivity from the Icinga Web 2 server to the target applications

## Known Limitations

- **WebSocket connections** are not proxied; apps that rely on WebSockets (e.g. live Grafana panels) may degrade gracefully but real-time updates will not work.
- **JavaScript dynamic imports** (`import('/path')`) bypass the fetch/XHR shim and will not be proxied.
- **Single-page apps** with complex client-side routing may occasionally navigate outside the proxy scope.
