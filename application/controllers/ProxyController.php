<?php

namespace Icinga\Module\Webview\Controllers;

use Icinga\Application\Config;
use Icinga\Authentication\Auth;
use Icinga\Exception\NotFoundError;
use Icinga\Web\Controller;
use Icinga\Web\Url;

/**
 * Provides two actions:
 *
 *   index  – renders an IW2 page containing a full-height iframe
 *   fetch  – server-side reverse proxy; returns raw content with rewritten URLs
 */
class ProxyController extends Controller
{
    // -------------------------------------------------------------------------
    // Actions
    // -------------------------------------------------------------------------

    /**
     * Renders the iframe wrapper that embeds the configured external application.
     *
     * URL: /icingaweb2/webview/proxy/index?view=<name>
     */
    public function indexAction(): void
    {
        $this->assertPermission('webview/view');

        $viewName = $this->params->getRequired('view');
        $this->requireViewConfig($viewName);
        $this->assertGroupAccess($viewName);

        $cfg = Config::module('webview')->getSection($viewName);

        $this->view->viewName = $viewName;
        $this->view->label    = $cfg->get('label', $viewName);
        $this->view->fetchUrl = Url::fromPath('webview/proxy/fetch', [
            'view' => $viewName,
            'path' => '/',
        ]);

        $this->view->title = $this->view->label;
    }

    /**
     * Server-side reverse proxy.
     *
     * Fetches the target URL, rewrites embedded URLs so subsequent requests
     * (assets, navigation, API calls) are also routed through this action,
     * and strips response headers that would prevent browser embedding.
     *
     * URL: /icingaweb2/webview/proxy/fetch?view=<name>&path=<path>[&qs=<query>]
     */
    public function fetchAction(): void
    {
        $this->assertPermission('webview/view');

        // Disable IW2 layout – we return raw content
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        $viewName = $this->params->getRequired('view');
        $path     = $this->params->get('path', '/');
        $qs       = $this->params->get('qs', '');

        $this->requireViewConfig($viewName);
        $this->assertGroupAccess($viewName);

        $cfg = Config::module('webview')->getSection($viewName);

        $baseUrl   = rtrim((string) $cfg->get('url', ''), '/');
        $verifySsl = (bool) filter_var($cfg->get('verify_ssl', '1'), FILTER_VALIDATE_BOOLEAN);
        $auth      = $cfg->get('auth');

        // Build the target URL
        $targetUrl = $baseUrl . '/' . ltrim($path, '/');
        if ($qs !== '') {
            $targetUrl .= '?' . $qs;
        }

        [$statusCode, $contentType, $responseHeaders, $body, $effectiveUrl] = $this->curlFetch(
            $targetUrl,
            $verifySsl,
            $auth
        );

        // Derive the actual base URL from the effective URL (may differ from
        // $baseUrl when curl followed a redirect to a different host/path).
        $parsedEffective = parse_url($effectiveUrl ?: $targetUrl);
        $effectiveBase   = ($parsedEffective['scheme'] ?? 'https') . '://'
                         . ($parsedEffective['host'] ?? parse_url($baseUrl, PHP_URL_HOST));
        if (isset($parsedEffective['port'])) {
            $effectiveBase .= ':' . $parsedEffective['port'];
        }
        $effectivePath = $parsedEffective['path'] ?? '/';

        // Headers we must never forward to the browser
        $dropHeaders = [
            'x-frame-options',
            'content-security-policy',
            'content-security-policy-report-only',
            'transfer-encoding',   // handled by PHP/web-server
            'content-encoding',    // curl already decompressed the body
            'content-length',      // body size changed after URL rewriting
            'connection',
            'keep-alive',
        ];

        foreach ($responseHeaders as $name => $value) {
            $lname = strtolower($name);

            if (in_array($lname, $dropHeaders, true)) {
                continue;
            }

            if ($lname === 'location') {
                // Rewrite redirect target through the proxy (use effective base)
                $value = $this->rewriteUrl((string) $value, $viewName, $effectiveBase, '/');
            }

            if ($lname === 'set-cookie') {
                // Re-scope cookie so it is valid for the proxy origin
                $value = $this->rewriteSetCookie((string) $value);
            }

            header($name . ': ' . $value, false);
        }

        http_response_code($statusCode);

        $mime = strtolower(trim(strtok((string) $contentType, ';')));

        if ($mime === 'text/html') {
            header('Content-Type: text/html; charset=utf-8', true);
            echo $this->rewriteHtml($body, $viewName, $effectiveBase, $effectivePath);
        } elseif ($mime === 'text/css') {
            header('Content-Type: text/css; charset=utf-8', true);
            echo $this->rewriteCss($body, $viewName, $effectiveBase, $effectivePath);
        } else {
            if ($contentType !== '') {
                header('Content-Type: ' . $contentType, true);
            }
            echo $body;
        }

        exit;
    }

    // -------------------------------------------------------------------------
    // HTTP fetch
    // -------------------------------------------------------------------------

    /**
     * Fetches a URL via cURL, following redirects server-side.
     *
     * @return array{0:int, 1:string, 2:array<string,string>, 3:string, 4:string}
     *         [statusCode, contentType, headers, body, effectiveUrl]
     */
    private function curlFetch(string $url, bool $verifySsl, ?string $auth): array
    {
        $responseHeaders = [];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,    // follow redirects server-side
            CURLOPT_MAXREDIRS      => 10,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT      => 'IcingaWeb2-Webview/1.0',
            CURLOPT_ENCODING       => '',      // let curl handle gzip/deflate/br
        ]);

        // Reset accumulated headers on every new HTTP response so that headers
        // from intermediate redirect responses do not bleed into the final set.
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$responseHeaders): int {
            $trimmed = rtrim($line, "\r\n");
            if (strncmp($trimmed, 'HTTP/', 5) === 0) {
                $responseHeaders = [];
            } elseif (($colon = strpos($trimmed, ':')) !== false) {
                $name  = trim(substr($trimmed, 0, $colon));
                $value = trim(substr($trimmed, $colon + 1));
                $responseHeaders[$name] = $value;
            }
            return strlen($line);
        });

        if ($auth !== null) {
            curl_setopt($ch, CURLOPT_USERPWD, $auth);
        }

        // Forward the browser's cookies to the target
        $cookie = $this->getRequest()->getHeader('Cookie');
        if ($cookie) {
            curl_setopt($ch, CURLOPT_COOKIE, $cookie);
        }

        $body         = (string) curl_exec($ch);
        $statusCode   = (int)    curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effectiveUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $contentType  = (string) (curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: ($responseHeaders['Content-Type'] ?? ''));
        curl_close($ch);

        return [$statusCode, $contentType, $responseHeaders, $body, $effectiveUrl];
    }

    // -------------------------------------------------------------------------
    // URL rewriting
    // -------------------------------------------------------------------------

    /**
     * Rewrites all embeddable URLs in an HTML document so they route through
     * the proxy, and injects a small JavaScript shim that does the same for
     * runtime fetch() and XMLHttpRequest calls.
     */
    private function rewriteHtml(string $html, string $viewName, string $baseUrl, string $currentPath): string
    {
        // Rewrite href / src / action attributes
        $html = preg_replace_callback(
            '/\b(href|src|action)\s*=\s*(["\'])([^"\']*)\2/i',
            function (array $m) use ($viewName, $baseUrl, $currentPath): string {
                return $m[1] . '=' . $m[2]
                    . $this->rewriteUrl($m[3], $viewName, $baseUrl, $currentPath)
                    . $m[2];
            },
            $html
        ) ?? $html;

        // Rewrite inline style url() references
        $html = preg_replace_callback(
            '/\bstyle\s*=\s*(["\'])([^"\']*)\1/i',
            function (array $m) use ($viewName, $baseUrl, $currentPath): string {
                return 'style=' . $m[1]
                    . $this->rewriteCss($m[2], $viewName, $baseUrl, $currentPath)
                    . $m[1];
            },
            $html
        ) ?? $html;

        // Inject the JS shim right after the opening <head> tag so it runs
        // before any application script
        $injection = $this->buildJsInjection($viewName, $baseUrl);
        $rewritten = preg_replace('/<head(\s[^>]*)?\s*>/i', '$0' . $injection, $html, 1);
        if ($rewritten !== null) {
            $html = $rewritten;
        }

        return $html;
    }

    /**
     * Rewrites url() references in a CSS document.
     */
    private function rewriteCss(string $css, string $viewName, string $baseUrl, string $currentPath): string
    {
        return preg_replace_callback(
            '/\burl\(\s*(["\']?)([^"\')\s]+)\1\s*\)/i',
            function (array $m) use ($viewName, $baseUrl, $currentPath): string {
                return 'url(' . $m[1]
                    . $this->rewriteUrl($m[2], $viewName, $baseUrl, $currentPath)
                    . $m[1] . ')';
            },
            $css
        ) ?? $css;
    }

    /**
     * Resolves a single URL relative to the current page and rewrites it to
     * point at the proxy endpoint.
     *
     * Made public so it can be called from closures in PHP < 8.1.
     */
    public function rewriteUrl(string $url, string $viewName, string $baseUrl, string $currentPath): string
    {
        // Leave special schemes, anchors, and already-proxied URLs untouched
        if (preg_match('/^(data:|blob:|javascript:|mailto:|#)/i', $url)) {
            return $url;
        }
        if (strpos($url, 'webview/proxy/fetch') !== false) {
            return $url;
        }

        if (preg_match('/^https?:\/\//i', $url)) {
            // Fully-qualified URL – only proxy if it belongs to the configured target
            if (strpos($url, $baseUrl) !== 0) {
                return $url;
            }
            $relative = substr($url, strlen($baseUrl));
        } elseif (strpos($url, '//') === 0) {
            // Protocol-relative URL
            $targetHost = parse_url($baseUrl, PHP_URL_HOST);
            $urlHost    = parse_url('https:' . $url, PHP_URL_HOST);
            if ($targetHost !== $urlHost) {
                return $url;
            }
            $parsed   = parse_url('https:' . $url);
            $relative = ($parsed['path'] ?? '/') . (isset($parsed['query']) ? '?' . $parsed['query'] : '');
        } elseif (strpos($url, '/') === 0) {
            // Root-relative URL
            $relative = $url;
        } else {
            // Path-relative URL – resolve against the current path's directory
            $dir      = rtrim(dirname($currentPath), '/') . '/';
            $relative = $dir . $url;
        }

        // Split path and query string
        $qPos  = strpos($relative, '?');
        $path  = $qPos !== false ? substr($relative, 0, $qPos) : $relative;
        $qs    = $qPos !== false ? substr($relative, $qPos + 1) : '';

        $params = ['view' => $viewName, 'path' => $path];
        if ($qs !== '') {
            $params['qs'] = $qs;
        }

        return Url::fromPath('webview/proxy/fetch', $params)->getAbsoluteUrl();
    }

    // -------------------------------------------------------------------------
    // Cookie rewriting
    // -------------------------------------------------------------------------

    /**
     * Removes the Domain attribute and resets Path to "/" so the cookie is
     * valid for the proxy origin rather than the target origin.
     */
    private function rewriteSetCookie(string $header): string
    {
        $header = preg_replace('/;\s*Domain=[^;,]*/i', '', $header) ?? $header;
        $header = preg_replace('/;\s*Path=[^;,]*/i',   '', $header) ?? $header;
        return $header . '; Path=/';
    }

    // -------------------------------------------------------------------------
    // JavaScript injection
    // -------------------------------------------------------------------------

    /**
     * Returns a <script> block that overrides window.fetch and
     * XMLHttpRequest.prototype.open so runtime HTTP calls are routed through
     * the proxy, just like statically rewritten HTML attributes.
     */
    private function buildJsInjection(string $viewName, string $baseUrl): string
    {
        $proxyBase = json_encode(
            Url::fromPath('webview/proxy/fetch')->getAbsoluteUrl()
        );
        $viewJs  = json_encode($viewName);
        $targetJs = json_encode(rtrim($baseUrl, '/'));

        return <<<HTML

<script>
(function () {
    var PROXY  = {$proxyBase};
    var VIEW   = {$viewJs};
    var TARGET = {$targetJs};

    function proxyUrl(url) {
        if (!url || typeof url !== 'string') { return url; }
        if (/^(data:|blob:|javascript:|mailto:|#)/i.test(url)) { return url; }
        if (url.indexOf('webview/proxy/fetch') !== -1) { return url; }

        var rel;
        if (/^https?:\/\//i.test(url)) {
            if (url.indexOf(TARGET) !== 0) { return url; }
            rel = url.slice(TARGET.length);
        } else if (url.indexOf('//') === 0) {
            var idx = url.indexOf('/', 2);
            rel = idx >= 0 ? url.slice(idx) : '/';
        } else {
            rel = url;
        }

        var q    = rel.indexOf('?');
        var path = q >= 0 ? rel.slice(0, q) : rel;
        var qs   = q >= 0 ? rel.slice(q + 1) : '';
        var out  = PROXY + '?view=' + encodeURIComponent(VIEW)
                         + '&path=' + encodeURIComponent(path || '/');
        if (qs) { out += '&qs=' + encodeURIComponent(qs); }
        return out;
    }

    /* Override fetch() */
    var _fetch = window.fetch;
    window.fetch = function (resource, init) {
        if (typeof resource === 'string') {
            resource = proxyUrl(resource);
        } else if (resource && resource.url) {
            resource = new Request(proxyUrl(resource.url), resource);
        }
        return _fetch.call(this, resource, init);
    };

    /* Override XMLHttpRequest */
    var _open = XMLHttpRequest.prototype.open;
    XMLHttpRequest.prototype.open = function (method, url) {
        var rest = Array.prototype.slice.call(arguments, 2);
        return _open.apply(this, [method, proxyUrl(String(url))].concat(rest));
    };
})();
</script>
HTML;
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function requireViewConfig(string $viewName): void
    {
        if (! Config::module('webview')->hasSection($viewName)) {
            throw new NotFoundError('WebView "%s" is not configured', $viewName);
        }
    }

    /**
     * Throws NotFoundError when the current user is not in any of the
     * groups configured for the given view.  Uses 404 rather than 403
     * to avoid revealing that the view exists at all.
     */
    private function assertGroupAccess(string $viewName): void
    {
        $groups = trim((string) Config::module('webview')->getSection($viewName)->get('groups', ''));

        if ($groups === '') {
            return; // No restriction configured
        }

        $allowed = array_filter(array_map('trim', explode(',', strtolower($groups))));
        if (empty($allowed)) {
            return;
        }

        try {
            $userGroups = array_map('strtolower', (array) Auth::getInstance()->getUser()->getGroups());
        } catch (\Exception $e) {
            $userGroups = [];
        }

        foreach ($allowed as $group) {
            if (in_array($group, $userGroups, true)) {
                return; // User is member of at least one allowed group
            }
        }

        throw new NotFoundError('Not found');
    }
}
