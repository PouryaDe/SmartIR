# IR SmartLink - Agent Guide & Operational Specifications

This document establishes the architecture, network behaviors, security guidelines, and development runbooks for AI agents working on the **IR SmartLink** project.

---

## 1. Project Overview & Role

**IR SmartLink** is a lightweight, ultra-high-performance subscription bridge and reverse proxy deployed on Iranian edge servers. It serves as a resilient intermediary between VPN clients inside Iran and upstream management panels (such as XPanel or Marzban) located on international servers.

### Primary Responsibilities:
1. **Network Resilience & Latency**: Bypass Iranian internet disruptions, packet filtering, and IPv6 blackholes.
2. **Rate Limiting Mitigation**: Forward authenticated real client IPs upstream (`X-Real-IP`, `X-Forwarded-For`) so that hundreds of simultaneous Iranian clients do not cause the SmartLink server IP to be rate-limited (HTTP 429).
3. **Client Configuration Protection**: Prevent VPN client apps (Happ, Streisand, v2rayNG, Sing-box, Clash, Hiddify, NekoBox, Shadowrocket, etc.) from accidentally wiping user proxies when temporary upstream outages or filtering spikes occur.
4. **Unicode & Persian remark safety**: Ensure Persian characters in subscription titles and node remarks do not get corrupted into `??????`.

---

## 2. Key Architecture & File Map

- **`index.php`**: Core engine handling routing, client IP resolution, upstream JSON fetching with stale-if-error caching, header formatting, config normalization, and HTML fallback redirects.
- **`Route.php`**: Fast, lightweight regex routing class without external framework bloat.
- **`config.php`**: Local configuration file defining `API_DOMAIN`, `APP_DEBUG`, and optional `PROXY_URL`.
- **`install.sh`**: One-click production installer for Ubuntu/Debian configuring Nginx, PHP 8.1 FPM, Let's Encrypt SSL, and Linux kernel sysctl network tunings.
- **`cache/`**: Ephemeral disk storage for hashed subscription JSON responses.
- **`tests/`**: PHPUnit test suite validating all core behaviors, edge cases, and regressions.

---

## 3. Core Behaviors & Critical Rules

### A. Network Connection Hierarchy
- **When `PROXY_URL` is configured in `config.php`**:
  - **Attempt 1: Proxy First over IPv4 (`socks5h://` remote DNS)** (`connect_timeout = 4s`, `timeout = 8s`, `CURL_IPRESOLVE_V4`):
    Bypasses Iranian international censorship, filtering spikes, and dead connection timeouts directly without latency penalty. Any `socks5://` proxy URL is automatically normalized to `socks5h://` (`CURLPROXY_SOCKS5_HOSTNAME`) so upstream hostnames are resolved remotely by the proxy rather than locally on the edge server.
  - **Attempt 2 (for `socks5h://` proxies): Proxy with Local IPv4 Resolution (`socks5://`)** (`connect_timeout = 3s`, `timeout = 7s`, `CURL_IPRESOLVE_V4`, `CURLPROXY_SOCKS5`):
    Handles dual-stack upstream SOCKS5 proxies whose remote DNS selects an IPv6 exit that is blocked (e.g., HTTP 403/WAF), forcing the proxy hop to use IPv4.
  - **Attempt 3: Direct IPv4 Fallback** (`connect_timeout = 3s`, `timeout = 6s`, `CURL_IPRESOLVE_V4`):
    Ensures connectivity if the upstream proxy server temporarily drops.
  - **Attempt 4: Direct IPv6 Fallback** (`connect_timeout = 3s`, `timeout = 6s`, `CURL_IPRESOLVE_V6`):
    Handles cases where both the proxy and direct IPv4 routes are blocked (e.g., HTTP 403/WAF) or unreachable while direct IPv6 succeeds.
- **When `PROXY_URL` is empty**:
  - **Attempt 1: Direct IPv4 First** (`connect_timeout = 4s`, `timeout = 7s`, `CURL_IPRESOLVE_V4`):
    Avoids 5-second IPv6 blackhole hanging in Iranian datacenters and ensures sub-200ms responses under normal conditions.
  - **Attempt 2: Direct IPv6 Fallback** (`connect_timeout = 4s`, `timeout = 7s`, `CURL_IPRESOLVE_V6`).

### B. Client IP Resolution & Anti-Spoofing
- **Cloudflare**: If `HTTP_CF_CONNECTING_IP` is present, it is trusted and extracted.
- **Direct Public Client**: If `REMOTE_ADDR` is a valid public IP, it represents the physical TCP connection from the user's mobile/home network and **MUST** take precedence over client-supplied headers (prevents IP spoofing via arbitrary `X-Forwarded-For`).
- **Internal / Docker Proxy**: If `REMOTE_ADDR` is private/loopback, the first valid IP from `HTTP_X_FORWARDED_FOR` is extracted.
- Extracted IP is forwarded to upstream in `X-Forwarded-For` and `X-Real-IP`.

### C. Stale-if-Error Cache Policy
- **Fresh Cache Lifetime**: 300 seconds (5 minutes). Within this window, responses are served directly from disk without outbound requests.
- **Stale Cache Retention**: 86400 seconds (24 hours). If upstream API requests fail due to filtering, timeouts, or server errors, UA-specific stale cache is served first, followed by a format-scoped cross-UA fallback cache (`_fallback_<format>.json` for `uri`, `clash`, or `singbox`) for non-browser VPN clients.
- **Negative Cache (404/410)**: Definitive JSON `404`/`410` responses stop retries immediately and are cached for 300 seconds (`_notfound.json`). All cache writes use atomic temp-file + rename replacement.
- **Garbage Collection**: Probabilistic (5% on requests), unlinks `_notfound.json` files older than 5 minutes and other cache files older than 24 hours.

### D. Upstream Outage & VPN App Protection
- When an upstream fetch fails completely and no cache exists:
  - **Definitive Not Found (JSON `404`/`410`)**: Return the upstream `404` or `410` status directly to non-browser clients (never retry across fallback routes or return `502`).
  - **VPN Clients & API Consumers (all other failures)**: **MUST return HTTP 502 Bad Gateway**. VPN apps treat 502 as a temporary network failure and preserve existing working proxies. Returning HTTP 200 with empty configs causes apps to delete all stored servers.
  - **Genuine Web Browsers**: Return HTML redirect with 0-second meta-refresh and JS redirect to the panel web URL.

### E. Multi-Domain Management & Proxy Configuration
- **SmartLink Domain Isolation**: Only Nginx vhosts with valid SmartLink document roots (containing `config.php` with `API_DOMAIN` or SmartLink `index.php`) are displayed or managed. Non-SmartLink sites (e.g. WordPress, panels, static sites) hosted on the same server are strictly isolated and protected from accidental modification or deletion.
- **Proxy Management**: Supports per-domain proxy inspection, individual proxy configuration, batch application across all SmartLink domains, batch proxy removal, and live proxy/upstream diagnostics via Option 12 ("Test Proxy Connection") or `install.sh --test-proxy`.
- **Bulk Source Updates**: Supports updating single sites or all SmartLink sites simultaneously. Downloads the GitHub release archive once into a temporary staging area to maximize speed, validates domains, safely replaces source files while strictly preserving existing `cache/` (preventing cache loss for active subscriptions) and restoring `config.php` (`API_DOMAIN`, `APP_DEBUG`, `PROXY_URL`), reloads PHP-FPM OPcache, and enforces standard directory/cache permissions (755 / 777).
- **Cache & Security Management**: Supports per-site and bulk cache clearing across all domains with live file count detection. Site creation includes HTTP/2 multiplexing, TLS session caching, and hardened security headers (`X-Content-Type-Options`, `X-Frame-Options`, `X-XSS-Protection`).

### F. SSL Certificate Lifecycle & Auto-Renewal
- **Automated Renewal**: Installs a dedicated system cron job (`/etc/cron.d/smartlink-certbot`) running twice daily (03:30 and 15:30) executing `certbot renew` with automated `--pre-hook "systemctl stop nginx"`, `--post-hook "systemctl start nginx"`, and `--deploy-hook "systemctl reload nginx"`, along with activating `certbot.timer`.
- **Update Auto-Renewal**: Whenever single or bulk source code updates are executed ("Update Source Code" / Option 5), the script automatically checks SSL certificate validity via OpenSSL. If a certificate is expired, expiring within 30 days, or missing, it automatically triggers renewal and reloads Nginx.
- **Dedicated SSL Management**: Option 8 ("Renew SSL Certificates") allows inspecting live certificate expiration status across all SmartLink domains, renewing expiring/expired certificates, force-renewing individual or all certificates, and verifying the auto-renewal cron daemon.
- **CLI Direct Execution**: Supports non-interactive invocation via `install.sh --renew-ssl` or `install.sh --update`.

### G. Service Management, Self-Healing Watchdog & Resource Optimization
- **Service Restart**: Option 9 ("Restart Services") provides safe restarts for Nginx, PHP-FPM, or the entire stack. Validates Nginx syntax (`nginx -t`) before issuing restarts to prevent downtime from broken configs.
- **Self-Healing Watchdog**: Option 10 ("Watchdog & Auto-Healing") installs an automated background watchdog daemon (`/usr/local/bin/smartlink-watchdog.sh`) triggered every minute via `/etc/cron.d/smartlink-watchdog`. Features concurrency locking (`/var/run/smartlink-watchdog.lock`), monitors Nginx and PHP-FPM process states, executes full-stack HTTPS probes against configured SmartLink domains (falling back to local HTTP) to detect deadlocks/502/504 errors and automatically recycles hung workers, monitors critical RAM depletion (< 5%) to drop caches and restart workers, and automatically rotates incident logs in `/var/log/smartlink-watchdog.log`.
- **Resource-Based Optimization**: Option 11 ("Optimize Server & Nginx Resources") calculates optimal sizing dynamically from hardware specs (CPU cores, total RAM). Sets system file descriptor limits to 65535 (`nofile`), tunes Linux kernel network parameters (`somaxconn`, `tcp_max_syn_backlog`, buffer sizes, `tcp_tw_reuse`, `tcp_fin_timeout`), sizes PHP-FPM workers (`pm.max_children`, `start_servers`, `min/max_spare`) with memory-leak recycling (`pm.max_requests = 1000`) and zombie execution termination (`request_terminate_timeout = 60s`), and configures high-traffic Nginx FastCGI buffer sizes and timeouts to prevent 502 Bad Gateway under burst traffic.
- **CLI Direct Execution**: Supports non-interactive invocation via `install.sh --restart`, `install.sh --watchdog`, or `install.sh --optimize`.

---

## 4. Verification & Testing Runbook

Before committing any changes, the agent must execute and verify:

```bash
# 1. Run PHPUnit test suite
./vendor/bin/phpunit

# 2. Verify PHP syntax on modified files
php -l index.php
php -l Route.php
```

All 100+ unit tests must pass cleanly.

