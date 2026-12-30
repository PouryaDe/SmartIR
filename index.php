<?php

// Load configuration (including API_DOMAIN and APP_DEBUG)
if (!file_exists(__DIR__ . '/config.php')) {
    die("Configuration file missing. Please reinstall or create config.php");
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/Route.php';

// Error reporting based on debug mode set in config.php
$debugMode = defined('APP_DEBUG') && APP_DEBUG;
ini_set('display_errors', $debugMode ? '1' : '0');
ini_set('display_startup_errors', $debugMode ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/error.log');
error_reporting(E_ALL);

// Ensure full UTF-8 encoding across all string and I/O operations
ini_set('default_charset', 'UTF-8');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}
if (function_exists('mb_http_output')) {
    mb_http_output('UTF-8');
}

date_default_timezone_set('Asia/Tehran');

// Reject non-GET requests immediately
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    if (defined('PHPUNIT_RUNNING')) {
        return;
    }
    exit;
}

// ==========================================
// 1. Core Logic Functions
// ==========================================

/**
 * Safely resolves the client's real IP address.
 * Prioritizes Cloudflare connecting IP and public socket address (REMOTE_ADDR)
 * to prevent client-side IP spoofing via X-Forwarded-For.
 *
 * @return string Validated IP address, or empty string if undetermined.
 */
function getClientIp(): string
{
    // If request passed through Cloudflare reverse proxy
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $cfIp = trim(explode(',', (string) $_SERVER['HTTP_CF_CONNECTING_IP'])[0]);
        if (filter_var($cfIp, FILTER_VALIDATE_IP)) {
            return $cfIp;
        }
    }

    $remoteAddr = str_replace(["\r", "\n"], '', $_SERVER['REMOTE_ADDR'] ?? '');
    if ($remoteAddr !== '') {
        // If REMOTE_ADDR is a public IP, prioritize it over client-supplied headers
        if (filter_var($remoteAddr, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return $remoteAddr;
        }

        // Server is behind an internal reverse proxy / local gateway (e.g. Docker, HAProxy)
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $forwardedIps = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
            foreach ($forwardedIps as $candidateIp) {
                $candidateIp = trim($candidateIp);
                if (filter_var($candidateIp, FILTER_VALIDATE_IP)) {
                    return $candidateIp;
                }
            }
        }

        // Fallback to REMOTE_ADDR (even if private) if no forwarded IP was found
        if (filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            return $remoteAddr;
        }
    }

    return '';
}

/**
 * Determines whether a given User-Agent belongs to a known VPN client/app.
 *
 * @param string $userAgent Raw User-Agent string.
 * @return bool True if recognized as a VPN client.
 */
function isVpnClient(string $userAgent): bool
{
    $ua = strtolower($userAgent);
    $clients = [
        'happ', 'streisand', 'v2ray', 'clash', 'mihomo', 'sing-box',
        'singbox', 'hiddify', 'shadowrocket', 'karing', 'foxray',
        'nekobox', 'nekoray', 'v2box', 'stash', 'loon', 'quantumult', 'surge'
    ];

    foreach ($clients as $client) {
        if (str_contains($ua, $client)) {
            return true;
        }
    }

    return false;
}

/**
 * Determines whether the incoming request originates from a standard web browser.
 *
 * @param string $userAgent    Client User-Agent header.
 * @param string $acceptHeader Client Accept header.
 * @return bool True if the client is a genuine web browser.
 */
function isWebBrowser(string $userAgent, string $acceptHeader): bool
{
    if (isVpnClient($userAgent)) {
        return false;
    }

    $ua     = strtolower($userAgent);
    $accept = strtolower($acceptHeader);

    return str_contains($accept, 'text/html') ||
        (str_contains($ua, 'mozilla') && !str_contains($accept, 'application/json'));
}

/**
 * Normalizes a configured proxy URL so SOCKS5 proxies always resolve DNS
 * remotely (`socks5h://`). Modern libcurl lets an explicit `socks5://` scheme
 * in `CURLOPT_PROXY` override `CURLPROXY_SOCKS5_HOSTNAME`, causing local DNS
 * resolution on the Iranian edge server.
 *
 * @param string $proxyUrl Raw proxy URL from config.php.
 * @return string Normalized proxy URL, or empty string when unset.
 */
function normalizeProxyUrl(string $proxyUrl): string
{
    $proxyUrl = str_replace(["\r", "\n", "\0"], '', trim($proxyUrl));
    if ($proxyUrl === '') {
        return '';
    }

    return preg_replace('/^socks5h?:\/\//i', 'socks5h://', $proxyUrl) ?? $proxyUrl;
}

/**
 * Builds the ordered list of cURL connection attempts based on whether a proxy is configured.
 *
 * When a SOCKS5 hostname proxy (`socks5h://`) is configured, a second proxied attempt using
 * local IPv4 resolution (`socks5://` / `CURLPROXY_SOCKS5`) is included so dual-stack upstream
 * proxies whose IPv6 exit is blocked (e.g. HTTP 403) fall back cleanly to their IPv4 exit.
 *
 * @param string $proxyUrl Normalized proxy URL, or empty string when unset.
 * @return array<int, array{use_proxy: bool, proxy_ipv4_resolve?: bool, ip_resolve: int, connect_timeout: int, timeout: int}>
 */
function buildConnectionAttempts(string $proxyUrl): array
{
    if ($proxyUrl !== '') {
        $attempts = [
            [
                'use_proxy'          => true,
                'proxy_ipv4_resolve' => false,
                'ip_resolve'         => CURL_IPRESOLVE_V4,
                'connect_timeout'    => 4,
                'timeout'            => 8,
            ],
        ];

        if (str_starts_with($proxyUrl, 'socks5h://')) {
            $attempts[] = [
                'use_proxy'          => true,
                'proxy_ipv4_resolve' => true,
                'ip_resolve'         => CURL_IPRESOLVE_V4,
                'connect_timeout'    => 3,
                'timeout'            => 7,
            ];
        }

        $attempts[] = [
            'use_proxy'       => false,
            'ip_resolve'      => CURL_IPRESOLVE_V4,
            'connect_timeout' => 3,
            'timeout'         => 6,
        ];
        $attempts[] = [
            'use_proxy'       => false,
            'ip_resolve'      => CURL_IPRESOLVE_V6,
            'connect_timeout' => 3,
            'timeout'         => 6,
        ];

        return $attempts;
    }

    return [
        [
            'use_proxy'       => false,
            'ip_resolve'      => CURL_IPRESOLVE_V4,
            'connect_timeout' => 4,
            'timeout'         => 7,
        ],
        [
            'use_proxy'       => false,
            'ip_resolve'      => CURL_IPRESOLVE_V6,
            'connect_timeout' => 4,
            'timeout'         => 7,
        ],
    ];
}

/**
 * Writes a cache file atomically (temp file + chmod + rename) so concurrent
 * readers never observe truncated/empty JSON payloads.
 *
 * @param string $targetPath Destination cache file path.
 * @param string $contents   Serialized payload to write.
 * @return bool True on success, false on failure.
 */
function writeCacheFileAtomic(string $targetPath, string $contents): bool
{
    $dir = dirname($targetPath);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return false;
    }

    $tmpPath = @tempnam($dir, '.smartlink_');
    if ($tmpPath === false) {
        return false;
    }

    if (@file_put_contents($tmpPath, $contents) === false) {
        @unlink($tmpPath);
        return false;
    }

    @chmod($tmpPath, 0644);
    if (!@rename($tmpPath, $targetPath)) {
        @unlink($tmpPath);
        return false;
    }

    return true;
}

/**
 * Strips leading UTF-8 BOM and blank/YAML-comment lines to inspect payload structure.
 *
 * @param string $text Raw or decoded config text.
 * @return string Trimmed text starting at the first substantive line.
 */
function stripConfigPreamble(string $text): string
{
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);
    }

    $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
    $startIndex = 0;
    $count = count($lines);
    while ($startIndex < $count) {
        $line = ltrim($lines[$startIndex]);
        if ($line === '' || str_starts_with($line, '#')) {
            $startIndex++;
            continue;
        }
        break;
    }

    return ltrim(implode("\n", array_slice($lines, $startIndex)));
}

/**
 * Detects whether text looks like a Clash/Mihomo YAML configuration.
 *
 * @param string $trimmedSubstantive Text already passed through stripConfigPreamble().
 * @return bool True when common top-level Clash YAML keys are present.
 */
function looksLikeClashYaml(string $trimmedSubstantive): bool
{
    return (bool) preg_match(
        '/^(?:proxies|proxy-groups|rule-providers|rules|port|mixed-port|socks-port|redir-port|tproxy-port|allow-lan|mode|external-controller|dns|log-level|ipv6|secret|bind-address)\s*:/i',
        $trimmedSubstantive
    );
}

/**
 * Detects whether text contains at least one known proxy protocol URI line.
 *
 * @param string $text Raw or decoded config text.
 * @return bool True when a line starts with a recognized VPN URI scheme.
 */
function containsProxyUriScheme(string $text): bool
{
    return (bool) preg_match(
        '/^(?:vless|vmess|trojan|ss|ssr|hysteria2?|hy2|tuic|wireguard|wg|socks5?|snell|anytls|juicity|naive\+(?:https|quic)):\/\//im',
        $text
    );
}

/**
 * Detects the subscription payload format so cross-User-Agent fallback cache
 * never serves an incompatible format (e.g. Clash YAML to a URI-list client).
 *
 * @param string $configs Raw subscription config string (plaintext or base64).
 * @return string One of 'uri', 'clash', 'singbox', 'other', or '' when empty.
 */
function detectConfigFormat(string $configs): string
{
    $configs = trim($configs);
    if (str_starts_with($configs, "\xEF\xBB\xBF")) {
        $configs = ltrim(substr($configs, 3));
    }
    if ($configs === '') {
        return '';
    }

    if (!containsProxyUriScheme($configs) && !looksLikeClashYaml(stripConfigPreamble($configs)) && !str_starts_with($configs, '{')) {
        if (preg_match('/^[A-Za-z0-9+\/=\r\n]+$/', $configs)) {
            $decoded = base64_decode($configs, true);
            if ($decoded !== false) {
                $decodedSubstantive = stripConfigPreamble($decoded);
                if (
                    containsProxyUriScheme($decoded) ||
                    str_starts_with($decodedSubstantive, '{') ||
                    looksLikeClashYaml($decodedSubstantive)
                ) {
                    $configs = $decoded;
                }
            }
        }
    }

    $substantive = stripConfigPreamble($configs);
    if (str_starts_with($substantive, '{')) {
        return 'singbox';
    }
    if (looksLikeClashYaml($substantive)) {
        return 'clash';
    }
    if (containsProxyUriScheme($substantive)) {
        return 'uri';
    }

    return 'other';
}

/**
 * Determines the expected subscription payload format for a non-browser client User-Agent.
 *
 * @param string $userAgent Client User-Agent header.
 * @return string One of 'uri', 'clash', or 'singbox'.
 */
function detectRequestedConfigFormat(string $userAgent): string
{
    $ua = strtolower($userAgent);
    if (str_contains($ua, 'clash') || str_contains($ua, 'mihomo') || str_contains($ua, 'stash')) {
        return 'clash';
    }
    if (str_contains($ua, 'sing-box') || str_contains($ua, 'singbox')) {
        return 'singbox';
    }

    return 'uri';
}

/**
 * Checks whether an upstream HTTP response is a definitive JSON 404/410
 * (e.g. {"error":"Config not found"}) rather than a proxy/CDN error page.
 *
 * @param int    $httpCode    HTTP status code returned by upstream.
 * @param string $response    Raw response body.
 * @param string $contentType Optional Content-Type response header value.
 * @return bool True when retries should stop immediately as not found.
 */
function isDefinitiveNotFoundResponse(int $httpCode, string $response, string $contentType = ''): bool
{
    if ($httpCode !== 404 && $httpCode !== 410) {
        return false;
    }

    if ($contentType !== '' && stripos($contentType, 'json') === false) {
        return false;
    }

    $clean = trim($response);
    if (str_starts_with($clean, "\xEF\xBB\xBF")) {
        $clean = ltrim(substr($clean, 3));
    }
    if ($clean === '') {
        return false;
    }

    $decoded = json_decode($clean, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return false;
    }

    foreach (['error', 'message', 'detail'] as $field) {
        if (isset($decoded[$field]) && is_string($decoded[$field]) && trim($decoded[$field]) !== '') {
            return true;
        }
    }

    return array_key_exists('is_valid', $decoded) && $decoded['is_valid'] === false;
}

/**
 * Returns a short, credential-free label for a connection attempt.
 *
 * @param array{use_proxy: bool, proxy_ipv4_resolve?: bool, ip_resolve: int} $attempt
 * @return string Label such as 'proxy_h', 'proxy_v4', 'direct_v4', or 'direct_v6'.
 */
function getAttemptLabel(array $attempt): string
{
    if (!empty($attempt['use_proxy'])) {
        return !empty($attempt['proxy_ipv4_resolve']) ? 'proxy_v4' : 'proxy_h';
    }

    return ($attempt['ip_resolve'] ?? CURL_IPRESOLVE_V4) === CURL_IPRESOLVE_V6 ? 'direct_v6' : 'direct_v4';
}

/**
 * Formats a concise single-line diagnostic log entry for failed upstream fetches.
 * Masks subscription identifier segments, strips query strings, redacts embedded
 * URL credentials, and removes control characters.
 *
 * @param string             $apiUrl         Upstream API URL.
 * @param array<int, string> $attemptResults Per-attempt outcomes (e.g. 'proxy_h:http403').
 * @param string             $outcome        Final outcome ('error', 'stale_hit', 'fallback_hit').
 * @return string Safe single-line log message.
 */
function formatUpstreamFailureLog(string $apiUrl, array $attemptResults, string $outcome = 'error'): string
{
    $path = parse_url($apiUrl, PHP_URL_PATH);
    $rawPath = is_string($path) && $path !== '' ? $path : '/';
    $rawPath = str_replace(["\r", "\n", "\0"], '', $rawPath);

    // Hash identifier segment after /api/ so active bearer subscription IDs never leak into logs
    $maskedPath = preg_replace_callback('/(\/api\/)([^\/]+)/i', function (array $m): string {
        return $m[1] . substr(hash('sha256', $m[2]), 0, 8);
    }, $rawPath) ?? '/';

    $summary = str_replace(["\r", "\n", "\0"], '', implode(',', $attemptResults));
    $summary = preg_replace('/:\/\/[^@\s\/]+@/', '://***@', $summary) ?? $summary;
    $safeOutcome = preg_replace('/[^a-z0-9_]/i', '', $outcome) ?: 'error';

    return "[SmartLink] upstream_failed path={$maskedPath} outcome={$safeOutcome} attempts={$summary}";
}

/**
 * Fetches JSON data from a given API URL with a 5-minute file-based cache,
 * optional 24-hour stale fallback (UA-specific first, then format-safe cross-UA),
 * and a 5-minute negative cache for definitive upstream 404/410 responses.
 *
 * @param string     $apiUrl              The full URL of the API endpoint.
 * @param bool       $allowStaleOnFailure If true, returns stale cached data (up to 24h old) on network/server failures.
 * @param array|null $meta                Optional output metadata ('status', 'http_code').
 * @return array|null Returns decoded array on success, or null on failure / not found.
 */
function fetchJsonFromUrl(string $apiUrl, bool $allowStaleOnFailure = false, ?array &$meta = null): ?array
{
    $meta                  = ['status' => 'error', 'http_code' => 0];
    $userAgent             = str_replace(["\r", "\n"], '', $_SERVER['HTTP_USER_AGENT'] ?? 'PHP-API-Client');
    $acceptHeader          = str_replace(["\r", "\n"], '', $_SERVER['HTTP_ACCEPT'] ?? 'application/json');
    $cacheDir              = __DIR__ . '/cache/';
    $cacheFile             = $cacheDir . hash('sha256', $apiUrl . '_' . $userAgent) . '_v2.json';
    $notFoundCacheFile     = $cacheDir . hash('sha256', $apiUrl) . '_notfound.json';
    $cacheLifetime         = 300;   // 5 minutes fresh cache
    $negativeCacheLifetime = 300;   // 5 minutes negative cache for definitive 404/410
    $staleLifetime         = 86400; // 24 hours fallback retention for network disruptions
    $isBrowserClient       = isWebBrowser($userAgent, $acceptHeader);
    $requestedFormat       = $isBrowserClient ? '' : detectRequestedConfigFormat($userAgent);
    $fallbackCacheFile     = $requestedFormat !== ''
        ? $cacheDir . hash('sha256', $apiUrl) . '_fallback_' . $requestedFormat . '.json'
        : '';

    // Garbage Collection: Clean up expired cache files (5% probability to avoid performance issues)
    if (random_int(1, 20) === 1 && is_dir($cacheDir)) {
        $files = glob($cacheDir . '*.json');
        if ($files) {
            $now = time();
            $deleted = 0;
            foreach ($files as $file) {
                if (!is_file($file)) {
                    continue;
                }
                $mtime = @filemtime($file);
                if ($mtime === false) {
                    continue;
                }
                $ttl = str_ends_with($file, '_notfound.json') ? $negativeCacheLifetime : $staleLifetime;
                if (($now - $mtime) >= $ttl) {
                    @unlink($file);
                    if (++$deleted >= 50) {
                        break;
                    }
                }
            }
        }
    }

    $staleCached = null;
    $cacheMtime  = @filemtime($cacheFile);
    if ($cacheMtime !== false) {
        $fileAge = time() - $cacheMtime;
        $rawCached = @file_get_contents($cacheFile);
        if ($rawCached !== false) {
            $cached = json_decode($rawCached, true);
            if (json_last_error() === JSON_ERROR_NONE && isset($cached['headers'], $cached['body'])) {
                if ($fileAge < $cacheLifetime) {
                    $meta = ['status' => 'cache_hit', 'http_code' => 200];
                    return $cached;
                }
                if ($fileAge < $staleLifetime) {
                    $staleCached = $cached;
                }
            }
        }
    }

    // Check short-lived negative cache for definitive upstream 404/410 responses
    $nfMtime = @filemtime($notFoundCacheFile);
    if ($nfMtime !== false) {
        $nfAge = time() - $nfMtime;
        if ($nfAge < $negativeCacheLifetime) {
            $rawNf  = @file_get_contents($notFoundCacheFile);
            $nfData = $rawNf !== false ? json_decode($rawNf, true) : null;
            $nfCode = (is_array($nfData) && (($nfData['http_code'] ?? 404) === 410)) ? 410 : 404;
            $meta   = ['status' => 'not_found', 'http_code' => $nfCode];
            return null;
        }
        @unlink($notFoundCacheFile);
    }

    $proxyUrl = defined('PROXY_URL') ? normalizeProxyUrl((string) PROXY_URL) : '';
    $clientIp = getClientIp();

    $headersToSend = [
        'Accept: ' . $acceptHeader,
        'Accept-Charset: utf-8',
        'User-Agent: ' . $userAgent,
    ];
    if ($clientIp !== '') {
        $headersToSend[] = 'X-Forwarded-For: ' . $clientIp;
        $headersToSend[] = 'X-Real-IP: ' . $clientIp;
    }

    $attempts       = buildConnectionAttempts($proxyUrl);
    $attemptResults = [];
    $lastHttpCode   = 0;

    foreach ($attempts as $attempt) {
        $ch = curl_init();
        if ($ch === false) {
            $attemptResults[] = getAttemptLabel($attempt) . ':init_fail';
            continue;
        }

        $responseHeaders = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($curl, $header) use (&$responseHeaders) {
            $len = strlen($header);
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $name = strtolower(trim($parts[0]));
                $val  = trim($parts[1]);
                // Ensure header value is clean UTF-8
                if (!mb_check_encoding($val, 'UTF-8')) {
                    $val = mb_convert_encoding($val, 'UTF-8', 'ISO-8859-1');
                }
                $responseHeaders[$name][] = $val;
            }
            return $len;
        });

        curl_setopt($ch, CURLOPT_URL, $apiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $attempt['timeout']);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $attempt['connect_timeout']);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_IPRESOLVE, $attempt['ip_resolve']);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headersToSend);

        if ($attempt['use_proxy'] && $proxyUrl !== '') {
            if (!empty($attempt['proxy_ipv4_resolve']) && str_starts_with($proxyUrl, 'socks5h://')) {
                $localDnsProxyUrl = 'socks5://' . substr($proxyUrl, strlen('socks5h://'));
                curl_setopt($ch, CURLOPT_PROXY, $localDnsProxyUrl);
                curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5);
            } else {
                curl_setopt($ch, CURLOPT_PROXY, $proxyUrl);
                if (str_starts_with($proxyUrl, 'socks5h://')) {
                    curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5_HOSTNAME);
                } elseif (stripos($proxyUrl, 'http://') === 0 || stripos($proxyUrl, 'https://') === 0) {
                    curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_HTTP);
                }
            }
        }

        $response    = curl_exec($ch);
        $errno       = curl_errno($ch);
        $httpCode    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $curlError   = $errno ? curl_error($ch) : '';
        curl_close($ch);

        if ($httpCode > 0) {
            $lastHttpCode = $httpCode;
        }

        if (!$errno && $httpCode === 200 && $response) {
            // Strip UTF-8 BOM if present
            if (str_starts_with($response, "\xEF\xBB\xBF")) {
                $response = substr($response, 3);
            }
            if (!mb_check_encoding($response, 'UTF-8')) {
                $response = mb_convert_encoding($response, 'UTF-8', 'auto');
            }

            $data = json_decode($response, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
                $result = [
                    'headers' => $responseHeaders,
                    'body'    => $data
                ];
                $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($encoded !== false) {
                    writeCacheFileAtomic($cacheFile, $encoded);

                    // Write format-scoped cross-UA fallback cache for valid subscriptions
                    if (!empty($data['is_valid']) && is_string($data['configs'] ?? null)) {
                        $configFormat = detectConfigFormat($data['configs']);
                        if (in_array($configFormat, ['uri', 'clash', 'singbox'], true)) {
                            $sharedFallbackFile = $cacheDir . hash('sha256', $apiUrl) . '_fallback_' . $configFormat . '.json';
                            writeCacheFileAtomic($sharedFallbackFile, $encoded);
                        }
                    }
                }
                if (file_exists($notFoundCacheFile)) {
                    @unlink($notFoundCacheFile);
                }
                $meta = ['status' => 'live_ok', 'http_code' => 200];
                return $result;
            }
            $attemptResults[] = getAttemptLabel($attempt) . ':bad_json';
            continue;
        }

        // Stop retrying immediately when upstream returns a definitive JSON 404/410
        if (!$errno && is_string($response) && isDefinitiveNotFoundResponse($httpCode, $response, $contentType)) {
            $nfPayload = json_encode(['http_code' => $httpCode]);
            if ($nfPayload !== false) {
                writeCacheFileAtomic($notFoundCacheFile, $nfPayload);
            }
            $meta = ['status' => 'not_found', 'http_code' => $httpCode];
            return null;
        }

        if ($errno) {
            $shortErr = str_replace(["\r", "\n", "\0", ','], ' ', $curlError);
            $shortErr = preg_replace('/:\/\/[^@\s\/]+@/', '://***@', $shortErr) ?? $shortErr;
            $shortErr = substr($shortErr, 0, 60);
            $attemptResults[] = getAttemptLabel($attempt) . ":errno{$errno}" . ($shortErr !== '' ? "({$shortErr})" : '');
        } else {
            $attemptResults[] = getAttemptLabel($attempt) . ":http{$httpCode}";
        }
    }

    // All upstream attempts failed: fall back to stale cache if requested
    if ($allowStaleOnFailure) {
        if ($staleCached !== null) {
            if (!defined('PHPUNIT_RUNNING') && !empty($attemptResults)) {
                error_log(formatUpstreamFailureLog($apiUrl, $attemptResults, 'stale_hit'));
            }
            $meta = ['status' => 'stale_hit', 'http_code' => $lastHttpCode];
            return $staleCached;
        }

        // Cross-UA format-safe fallback cache for non-browser VPN clients
        if ($fallbackCacheFile !== '') {
            $fbMtime = @filemtime($fallbackCacheFile);
            if ($fbMtime !== false && (time() - $fbMtime) < $staleLifetime) {
                $rawFb = @file_get_contents($fallbackCacheFile);
                if ($rawFb !== false) {
                    $fbCached = json_decode($rawFb, true);
                    if (
                        json_last_error() === JSON_ERROR_NONE
                        && isset($fbCached['headers'], $fbCached['body'])
                        && !empty($fbCached['body']['is_valid'])
                    ) {
                        if (!defined('PHPUNIT_RUNNING') && !empty($attemptResults)) {
                            error_log(formatUpstreamFailureLog($apiUrl, $attemptResults, 'fallback_hit'));
                        }
                        $meta = ['status' => 'fallback_hit', 'http_code' => $lastHttpCode];
                        return $fbCached;
                    }
                }
            }
        }
    }

    if (!defined('PHPUNIT_RUNNING') && !empty($attemptResults)) {
        error_log(formatUpstreamFailureLog($apiUrl, $attemptResults, 'error'));
    }

    $meta = ['status' => 'error', 'http_code' => $lastHttpCode];
    return null;
}

/**
 * Formats subscription header values to ensure Persian and Unicode characters
 * are never corrupted to '??????' across any VPN client or HTTP library.
 *
 * @param string $headerName Lowercase header name.
 * @param string $headerValue Raw header value.
 * @return array<string, string> Associative array of header_name => header_value.
 */
function formatSubscriptionHeader(string $headerName, string $headerValue): array
{
    // Sanitize header value against CRLF injection / HTTP response splitting
    $headerValue = str_replace(["\r", "\n"], '', trim($headerValue));
    if ($headerValue === '') {
        return [];
    }

    $headerName = strtolower(trim($headerName));
    $headers = [];

    if ($headerName === 'profile-title' || $headerName === 'announce') {
        if (str_starts_with($headerValue, 'base64:')) {
            // Already standard base64: format
            $headers[$headerName] = $headerValue;
            $rawText = base64_decode(substr($headerValue, 7), true);
            if ($rawText !== false && $rawText !== '') {
                $headers[$headerName . '*'] = "UTF-8''" . rawurlencode($rawText);
            }
        } elseif (preg_match('/[^\x20-\x7E]/', $headerValue)) {
            // Contains non-ASCII (Persian / Unicode). Encode to base64: and RFC 8187
            $headers[$headerName] = 'base64:' . base64_encode($headerValue);
            $headers[$headerName . '*'] = "UTF-8''" . rawurlencode($headerValue);
        } elseif (strpos($headerValue, '%') !== false && ($decoded = rawurldecode($headerValue)) !== $headerValue && preg_match('/[^\x20-\x7E]/', $decoded)) {
            // Was percent-encoded Persian/Unicode text
            $headers[$headerName] = 'base64:' . base64_encode($decoded);
            $headers[$headerName . '*'] = "UTF-8''" . rawurlencode($decoded);
        } else {
            // Standard ASCII text
            $headers[$headerName] = $headerValue;
        }
    } elseif ($headerName === 'support-url' || $headerName === 'profile-web-page-url') {
        // Encode non-ASCII characters in URLs to prevent HTTP header corruption
        if (preg_match('/[^\x20-\x7E]/', $headerValue)) {
            $headerValue = preg_replace_callback('/[^\x20-\x7E]+/', function ($matches) {
                return rawurlencode($matches[0]);
            }, $headerValue);
        }
        $headers[$headerName] = $headerValue;
    } else {
        $headers[$headerName] = $headerValue;
    }

    return $headers;
}

/**
 * Normalizes subscription configs to ensure Persian/Unicode remarks (#...)
 * in protocol links (vless, vmess, trojan, ss, etc.) are safe for Java/Android
 * and all client URI parsers without turning into '??????'.
 *
 * @param string $configs Raw subscription configs (plaintext or base64).
 * @return string Normalized configs (base64 encoded for VPN client compatibility).
 */
function normalizeConfigs(string $configs): string
{
    $configs = trim($configs);
    if ($configs === '') {
        return '';
    }

    $isBase64 = false;
    // Check if configs is already base64 encoded
    if (strpos($configs, '://') === false && preg_match('/^[A-Za-z0-9+\/=\r\n]+$/', $configs)) {
        $decoded = base64_decode($configs, true);
        if ($decoded !== false && (strpos($decoded, '://') !== false || strpos($decoded, "\n") !== false)) {
            $configs = $decoded;
            $isBase64 = true;
        }
    }

    // Preserve Clash YAML or Sing-box JSON intact
    $trimmed = ltrim($configs);
    if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, 'proxies:') || str_starts_with($trimmed, 'port:')) {
        return $isBase64 ? base64_encode($configs) : $configs;
    }

    $lines = preg_split('/\r\n|\r|\n/', $configs);
    $normalizedLines = [];

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }

        // Check if this line is a URI with a fragment (#remark)
        if (strpos($line, '://') !== false && strpos($line, '#') !== false) {
            $parts = explode('#', $line, 2);
            $uriPart = $parts[0];
            $remark = $parts[1] ?? '';

            // If remark contains raw non-ASCII characters (e.g. Persian/Arabic/Unicode)
            if ($remark !== '' && preg_match('/[^\x20-\x7E]/', $remark)) {
                $decoded = rawurldecode($remark);
                $remark = rawurlencode($decoded);
            }
            $line = $uriPart . '#' . $remark;
        }

        $normalizedLines[] = $line;
    }

    $result = implode("\n", $normalizedLines);

    // If it contains protocol URIs or was originally base64, return base64
    if ($isBase64 || strpos($result, '://') !== false) {
        return base64_encode($result);
    }

    return $result;
}

/**
 * Renders the HTML redirect page for browser/non-API clients.
 *
 * @param string $url         The redirect destination URL.
 * @param string $finalConfig The subscription config text to output (for API clients).
 */
function renderHtmlRedirect(string $url, string $finalConfig): void
{
    header('Content-Type: text/html; charset=UTF-8');

    $jsUrl   = json_encode($url, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    $htmlUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

    echo <<<HTML
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>در حال انتقال...</title>
    <meta http-equiv="refresh" content="0;url={$htmlUrl}">
    <style>
        html, body { display: none; visibility: hidden; }
    </style>
</head>
<body>
    <script type="text/javascript">
        window.location.replace({$jsUrl});
    </script>
</body>
</html>
HTML;

    if ($finalConfig !== '') {
        echo "\n<!--\n" . normalizeConfigs($finalConfig) . "\n-->\n";
    }
}

/**
 * Main subscription processing orchestrator.
 *
 * @param string $url    The redirect destination URL.
 * @param string $apiUrl The API endpoint to fetch subscription data from.
 */
function processSubscription(string $url, string $apiUrl): void
{
    // Enable allowStaleOnFailure so temporary network hiccups or filtering spikes don't drop configs
    $fetchMeta = null;
    $apiResult = fetchJsonFromUrl($apiUrl, true, $fetchMeta);

    if ($apiResult !== null && !empty($apiResult['body']['is_valid'])) {
        // Valid VPN client: send specific allowed headers from API
        $allowedHeaders = [
            'subscription-userinfo', 'profile-title', 'profile-update-interval', 
            'announce', 'support-url', 'profile-web-page-url'
        ];
        header('Content-Type: text/plain; charset=UTF-8');
        foreach ($allowedHeaders as $h) {
            if (!empty($apiResult['headers'][$h])) {
                foreach ($apiResult['headers'][$h] as $val) {
                    $formattedHeaders = formatSubscriptionHeader($h, $val);
                    foreach ($formattedHeaders as $headerKey => $headerVal) {
                        header("{$headerKey}: {$headerVal}", false);
                    }
                }
            }
        }
        
        // Output configs (properly normalized and Base64 encoded for VPN clients)
        $configs = (string) ($apiResult['body']['configs'] ?? '');
        echo normalizeConfigs($configs);
        return;
    }

    // If API fetch returned nothing (no cache hit and live fetch failed or confirmed not found):
    if ($apiResult === null) {
        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $accept    = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');

        if (!isWebBrowser($userAgent, $accept)) {
            if (($fetchMeta['status'] ?? '') === 'not_found') {
                $statusCode = (($fetchMeta['http_code'] ?? 404) === 410) ? 410 : 404;
                http_response_code($statusCode);
                header('Content-Type: text/plain; charset=UTF-8');
                echo "Error {$statusCode}: Subscription not found.";
                return;
            }

            // Return 502 to VPN clients and API consumers so apps DO NOT delete existing configs
            http_response_code(502);
            header('Content-Type: text/plain; charset=UTF-8');
            echo "Error 502: Upstream subscription service temporarily unavailable. Please try again shortly.";
            return;
        }
    }

    // Browser or unknown client: render HTML redirect page
    $fallbackConfigs = (string) ($apiResult['body']['configs'] ?? '');
    renderHtmlRedirect($url, $fallbackConfigs);
}

// ==========================================
// 2. Route Definitions
// ==========================================

/**
 * Normalizes the current request query string into a leading-'?' suffix or empty string.
 */
function buildNormalizedQuerySuffix(): string
{
    $queryString = str_replace(["\r", "\n"], '', $_SERVER['QUERY_STRING'] ?? '');
    if ($queryString !== '') {
        $queryString = (string) preg_replace_callback('/[^\x21-\x7E]+/', function ($matches) {
            return rawurlencode($matches[0]);
        }, $queryString);
    }

    return $queryString !== '' ? '?' . $queryString : '';
}

Route::add('/profile/([\d\w\-]+)', function ($smartlink_id) {
    $url = 'https://' . API_DOMAIN . "/profile/{$smartlink_id}" . buildNormalizedQuerySuffix();
    renderHtmlRedirect($url, '');
});

Route::add('/profile/([\d\w\-]+)/([\d\w\-]+)', function ($uuid, $server) {
    $url = 'https://' . API_DOMAIN . "/profile/{$uuid}/{$server}" . buildNormalizedQuerySuffix();
    renderHtmlRedirect($url, '');
});

Route::add('/([\d\w\-]+)', function ($smartlink_id) {
    $query  = buildNormalizedQuerySuffix();
    $url    = 'https://' . API_DOMAIN . "/{$smartlink_id}/" . $query;
    $apiUrl = 'https://' . API_DOMAIN . "/api/{$smartlink_id}/" . $query;
    processSubscription($url, $apiUrl);
});

Route::add('/', function () {
    http_response_code(204); // No Content
});

Route::pathNotFound(function () {
    http_response_code(404);
});

Route::methodNotAllowed(function () {
    http_response_code(405);
    header('Allow: GET');
});

// Run the router if not in CLI or if explicitly requested
if (php_sapi_name() !== 'cli' || defined('RUN_ROUTER')) {
    Route::run('/');
}
