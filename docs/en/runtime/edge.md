---
id: runtime/edge
section: runtime
slug: edge
title: Serving on the Internet, and Behind Cloudflare
summary: The edge (Caddy in front of the app, turned on by EDGE_DOMAINS) takes ports 80 and 443 and gets the certificates. Behind Cloudflare's proxy, EDGE_TRUST=cloudflare finds the real client, and EDGE_TRUST=cloudflare-aop also proves the request came through your own zone. Also covered: what TRUSTED_PROXIES must say behind a proxy of your own, and the Cloudflare settings that break a live page.
order: 105
locale: en
status: canonical
verified_against: 2026.12.09.0110
keywords:
  - EDGE_DOMAINS
  - EDGE_ISSUER
  - EDGE_TRUST
  - EDGE_TRUSTED_PROXIES
  - TRUSTED_PROXIES
  - docker-compose.edge.yml
  - Cloudflare
  - CF-Connecting-IP
  - Authenticated Origin Pulls
  - cloudflare-aop
  - X-Forwarded-For
  - reverse proxy
---

# Serving on the Internet, and Behind Cloudflare

The app answers plain HTTP on `SWOOLE_PORT`. A project served on the internet puts **the edge** in front of it: a Caddy container that ships in every project (`docker-compose.edge.yml`, `docker/edge/`). It holds ports 80 and 443, gets a certificate for each domain, keeps development tools off the internet, and passes requests to the app.

This page covers three things:
- how to turn the edge on;
- how to run it behind Cloudflare;
- what to set when a proxy of your own stands in front of the app instead.

## Turning the edge on

`bin/semitexa server:start` loads `docker-compose.edge.yml` when `.env` sets `EDGE_DOMAINS`. A dev machine never sets it.

```dotenv
EDGE_DOMAINS="example.com www.example.com"
```

| Setting | Default | Meaning |
|---|---|---|
| `EDGE_DOMAINS` | (unset: no edge) | The domains served, space-separated. Each gets a certificate. |
| `EDGE_ISSUER` | `letsencrypt` | `letsencrypt`, `letsencrypt-http01` (no TLS-ALPN challenge), or `internal` (a local CA, for a rehearsal). |
| `EDGE_TRUST` | `none` | Whose client-address header to believe: `none`, `cloudflare` or `cloudflare-aop`. |
| `EDGE_TRUSTED_PROXIES` | the edge's address | What the app's `TRUSTED_PROXIES` is while the edge runs. |

What the edge does on every request, in this order:

1. It answers `404` to `/__*` and `/metrics` (except the framework's public `/__semitexa*` routes), whatever the app would say.
2. It refuses a body over 32 MB, the same limit as Swoole's `SWOOLE_PACKAGE_MAX_LENGTH`.
3. It drops `X-Tenant-ID` (or `TENANCY_HEADER_NAME`) and `X-Environment` from the request. The app believes those headers from its proxy, so only the edge may set them.
4. It runs the project's own rules from `docker/edge/routes/*.caddy`.
5. It passes the request to the app. `X-Forwarded-For` is set to the client the edge resolved, not appended to.

Two kinds of files belong to the project:
- site-wide rules go in `docker/edge/routes/*.caddy`;
- site blocks of its own (a `www` redirect, for example) go in `docker/edge/sites/*.caddy`.

The README in each folder shows the shape. Everything else under `docker/edge/` is a framework file, which `bin/semitexa update` replaces.

The app trusts the edge's address alone. `docker-compose.edge.yml` sets the app's `TRUSTED_PROXIES` to it (`10.254.253.2` unless `EDGE_ADDRESS` moves it), so `TRUSTED_PROXIES` in `.env` has no effect while the edge runs.

During a staged start, the old proxy keeps serving until the swap. Name it too:

```dotenv
EDGE_TRUSTED_PROXIES="10.254.253.2,172.18.0.1"
```

## Behind Cloudflare

With Cloudflare's proxy on (the orange cloud), every request reaches the edge from a Cloudflare address. Set:

```dotenv
EDGE_TRUST=cloudflare
```

The edge then believes `CF-Connecting-IP`, but only from Cloudflare's published ranges (`docker/edge/trust/cloudflare.caddy`, read from cloudflare.com/ips on 2026-12-03 and kept current by `bin/semitexa update`). Any other peer sending that header is ignored. `X-Forwarded-For` is not read, because the client writes its leftmost entry, through Cloudflare too.

Rate limits, sign-in limits and the SSE per-address cap then count the real visitor, as long as only your zone reaches the edge.

Cloudflare's ranges say that a request came through Cloudflare, not that it came through your zone: every Cloudflare customer shares them. A Worker in another account can call your origin directly, by its address, and set `CF-Connecting-IP` to any value. Under `EDGE_TRUST=cloudflare` the edge believes it, and the limits then count an address the sender chose, either to escape a limit or to use up someone else's. `EDGE_TRUST=cloudflare-aop` closes that.

### Proving the request came through your zone

With [Authenticated Origin Pulls](https://developers.cloudflare.com/ssl/origin-configuration/authenticated-origin-pull/) (AOP), Cloudflare presents a client certificate on every connection it opens to your origin. With a certificate of your own, uploaded to your zone, only your zone can present it. Cloudflare's shared AOP certificate proves nothing here, because any account can turn it on and present the same one.

```dotenv
EDGE_TRUST=cloudflare-aop
```

The edge believes `CF-Connecting-IP` from the same ranges as under `cloudflare`, and in addition:
- **The handshake requires the certificate.** A TLS connection that shows no certificate signed by `docker/edge/origin-pull/ca.pem` ends in the handshake ("certificate required"); one signed by another CA ends with "unknown ca". This holds for `EDGE_DOMAINS`, for a site in `sites/*.caddy` that imports `semitexa_tls`, and for the shadow catch-all.
- **The guard covers the rest.** A request on a connection that showed no certificate is dropped before it reaches the app. That covers a site whose own `tls` block leaves the certificate out, and plain HTTP on port 80, where there is no handshake. The redirect from HTTP to HTTPS still answers there. The guard checks that a certificate was shown, not who signed it: a site in `sites/*.caddy` with a `client_auth` of its own must trust only `ca.pem` (import `semitexa_trust_tls`), or it lets in whatever that block accepts.
- **One site's handshake cannot reach another.** With client certificates asked for, Caddy answers 421 to a request whose `Host` is not the name the handshake asked for.
- **The edge does not start without `ca.pem`.** Caddy refuses to load the configuration. A stopped edge is noticed at once, which an edge that believes anyone is not.

To turn it on, in this order:
1. **Make a CA and a client certificate**, off the server. The commands are in `docker/edge/origin-pull/.gitignore`. The client certificate needs `extendedKeyUsage=clientAuth`. Keep the CA's key off the server and out of git.
2. **Upload the client certificate and its key to your zone** as its own AOP certificate (zone-level or per-hostname), and turn AOP on, as Cloudflare's AOP documentation describes. This is safe while the edge still runs `cloudflare`: that mode asks for no certificate.
   - **Check every hostname the edge serves for a per-hostname AOP certificate.** Cloudflare presents a hostname's own certificate in place of the zone-level one, so a per-hostname certificate signed by another CA fails that hostname's handshake once the edge switches. Replace it with one signed by your CA, or remove it ([per-hostname AOP](https://developers.cloudflare.com/ssl/origin-configuration/authenticated-origin-pull/set-up/per-hostname/)).
3. **Put `ca.pem` in `docker/edge/origin-pull/`** on the server.
4. **Set `EDGE_TRUST=cloudflare-aop`** and start the edge again.
5. **Check it from outside.** A request straight to the origin, with no certificate, must fail in the handshake, and the site through Cloudflare must still answer:

   ```bash
   curl -k --resolve example.com:443:<origin-ip> https://example.com/
   ```

Once it is on, a DNS-only (grey-cloud) record that points at the edge stops working: its visitors have no certificate to show. Turn AOP on before switching the edge, or Cloudflare itself is refused and your visitors see Cloudflare's error page.

The `cloudflare` mode stays as it was, so an update never stops a running edge that has no `ca.pem`. Its trust files (`docker/edge/trust/cloudflare.caddy`, `cloudflare.site.caddy`) say why it is not enough.

**Without `EDGE_TRUST=cloudflare`, every visitor is Cloudflare.** A handful of Cloudflare addresses share one counter, so one visitor's failed sign-ins lock out everyone who arrives through the same Cloudflare node.

### Cloudflare settings that matter

- **SSL/TLS mode: Full (strict).**
  - The edge redirects plain HTTP to HTTPS. Under *Flexible*, Cloudflare talks HTTP to the edge, is redirected, and asks again: a redirect loop.
  - *Full (strict)* also makes Cloudflare check the edge's certificate.
- **Certificates through the proxy.** Cloudflare answers TLS itself, so Let's Encrypt's TLS-ALPN challenge never reaches the edge, and the edge gets its certificate over HTTP-01 on port 80.
  - With `EDGE_ISSUER` set to `letsencrypt`, the edge tries both challenges and gets there.
  - `letsencrypt-http01` skips the TLS-ALPN challenge that cannot succeed. Every failed validation counts toward Let's Encrypt's limits.
- **Live pages work through the proxy.**
  - Cloudflare cuts a response that sends nothing for 125 seconds, its default Proxy Read Timeout (error 524). Only Enterprise plans can raise it.
  - An SSE stream sends a heartbeat comment every 20 seconds (`SseTransportModePolicy::HEARTBEAT_INTERVAL_SECONDS`), so it stays open. A live stream measured through Cloudflare on semitexa.com on 2026-12-09 ran past 140 seconds, longer than the timeout, with a heartbeat at every 20th second, unbuffered.
  - Keep the heartbeat under 125 seconds, and keep any proxy timeout between Cloudflare and the app above it.
- **Web Analytics injects a script.** With Cloudflare Web Analytics (RUM) on, Cloudflare adds a `static.cloudflareinsights.com/beacon.min.js` script tag to every proxied HTML page. The app did not write that tag: a page served through Cloudflare differs from the same page fetched from the origin by that one line.
  - A page with a `Content-Security-Policy` may block it, and the browser then reports a violation on every page. What the policy must allow is in Cloudflare's [Web Analytics FAQ](https://developers.cloudflare.com/web-analytics/faq/).
  - If you do not use Web Analytics, turn RUM off.
- **HTML is not cached.** Cloudflare caches by file extension: images, CSS and JavaScript, not HTML (`cf-cache-status: DYNAMIC`). Keep it that way. A "Cache Everything" rule would serve one visitor's page, with their session's content, to the next one.

## A proxy of your own instead of the edge

When nginx, a load balancer or another proxy stands in front of the app and the edge is off, the app reads the client from `X-Forwarded-For` only when the connecting peer is trusted. A peer is trusted when it is on loopback or listed in `TRUSTED_PROXIES` (IPs and CIDR blocks, comma-separated). See [the client address behind a proxy](../routing/rate-limiting.md#the-client-address-behind-a-proxy).

```dotenv
# The proxy reaches the app from the Docker gateway:
TRUSTED_PROXIES=172.18.0.1
```

Behind Cloudflare, let your proxy resolve the client. nginx does it with `set_real_ip_from` for each of Cloudflare's ranges and `real_ip_header CF-Connecting-IP`; the proxy then passes the client on in `X-Forwarded-For`, and `TRUSTED_PROXIES` names only your proxy. On your zone's requests Cloudflare sets `CF-Connecting-IP` to the visitor, which is why the edge reads that header and not `X-Forwarded-For`. The caveat above holds here too: another account's Worker that calls your origin directly sets that header itself.

Do not let Cloudflare reach the app directly with its ranges in `TRUSTED_PROXIES`. The app reads `X-Forwarded-For`, not `CF-Connecting-IP`, and walks it from the right past every trusted hop. Cloudflare's ranges are shared by every Cloudflare customer: a request that passes through Cloudflare from another account's Worker arrives from an address in them too, so a hop the client wrote could be taken for the visitor. Put the edge or a proxy of your own in front.

When `X-Forwarded-For` arrives from a private address that `TRUSTED_PROXIES` does not list, each worker logs a warning once (channel `http`) that names the peer to trust.
