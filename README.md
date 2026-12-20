<!--
SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
SPDX-License-Identifier: MIT
-->

# koh/sylius-poppy

The [Personal Agent Protocol](https://personalagentprotocol.org/docs/1.0/spec)
(Poppy 1.0) for a Sylius shop. A customer's own AI agent finds the shop
through `/.well-known/poppy.json`, identifies itself and a pseudonymous
customer on every request with a Session JWT, browses and uses the Shop API in
that Session, and — when a task needs the customer's account — asks the
customer to sign in and approve on the shop's own page.

Built on [koh/poppy](https://github.com/ohartwig/poppy) 2, which does the
protocol; this bundle provides the Sylius side: routes, the customer pages,
the security integration, storage in the shop database, and an admin list of
agent feedback. Part of
[koh/sylius-agent-ready](https://github.com/ohartwig/sylius-agent-ready).

## What a shop gets

| Poppy 1.0 | Here |
|---|---|
| Discovery (3) | `/.well-known/poppy.json` with the shop's own scopes and hints, `/.well-known/oauth-protected-resource` naming the issuer (and the same for each locale root at its RFC 9728 path, e.g. `/.well-known/oauth-protected-resource/de_DE/`), issuer metadata at `/.well-known/oauth-authorization-server/poppy` |
| OAuth (4) | `POST /poppy/token` and `/poppy/revoke`; Direct Sign-In at `/poppy/authorize` (the shop's login, then a consent page that lists every requested scope); Device Sign-In at `/poppy/device` |
| Sessions (5) | the `Poppy-Session` header verified on the Shop API, browser join, tasks and feedback; *Connected agents* in the customer account signs an agent out |
| Web browsing (6) | `GET`/`POST /poppy/browser-session` and `POST /poppy/browser-session/authorize`: the agent's browser joins its Session with a one-time code |
| APIs (7) | the Shop API (`/api/v2/shop`), opt-in |
| Task coverage (9) | `GET /poppy/tasks` with excluded tasks and `POST /poppy/feedback`, listed in the admin under *Agent feedback* |

Mediated Sign-In (the agent sends the customer's password), conversations
with a Company Agent and Pushed Authorization Requests are not offered, and
therefore not declared.

**Each channel is its own Company by default**: issuer
`https://{channel hostname}/poppy`, `protected_resources` that one host.
Channels that share one customer base can be one Company — set `issuer` and
`domains`.

**What a Personal Agent can do, and as whom.** Signed out, it is a guest: it
browses, fills a guest cart and checks out like any visitor. Signed in, it is
the customer, within what the customer approved. The scopes are the shop's
own: by default `account:read` to see orders, addresses and account data and
`account:write` to order and change things; configure others under `scopes`
and name the ones the Shop API and the website check under
`shop_api.read_scope` and `write_scope`. `poppy:browser-sign-in` is added
when browser join and sign-in are on: the website applies the same read and
write scopes, so it adds nothing beyond them — unless `web.unscoped` says the
website gives the account's full access. The customer sees every connected
agent in their account and can disconnect it; its access ends on the next
request, on the website too.

## Install

```bash
composer require koh/sylius-poppy
bin/console doctrine:migrations:migrate
```

`config/bundles.php`:

```php
Koh\SyliusPoppy\KohSyliusPoppyBundle::class => ['all' => true],
```

`config/routes/koh_agent.yaml` (before `api_platform.yaml`):

```yaml
koh_poppy:
    resource: '@KohSyliusPoppyBundle/config/routes.php'
```

With koh/sylius-mcp-oauth installed, import these routes **before** its
routes. Its `/.well-known/oauth-protected-resource/{resource}` route matches
any suffix and answers 404 for all but its own (`/_mcp`), so behind it the
locale roots would never reach this bundle. The other way round nothing is
lost: the locale-root route has a condition that admits only the channel's
locales, so `/_mcp` and every other suffix fall through to the MCP route.

A shop whose home page redirects to `/{locale}/` needs this: a client that
checks the page for protected resource metadata inserts the page's path
after the well-known prefix (RFC 9728 §3.1) and does not fall back to the
bare document. The locale-root document carries the page URL as `resource`
(§3.3) and otherwise the domain's metadata.

## Security configuration — installing is not enough

Three changes in `config/packages/security.yaml`. Without them the endpoints
answer, but start sessions and set cookies (the first) or do not see
Personal Agents at all (the other two).

**1. The machine endpoints keep no session.** Above the Sylius firewalls:

```yaml
security:
    firewalls:
        koh_poppy_endpoints:
            pattern: '^/poppy/(token|revoke|device_authorization|tasks|feedback|browser-session(/authorize)?)$'
            security: false
```

`/.well-known/poppy.json` is already covered by the agent-ready firewall
(`^/(\.well-known/(?!oauth)…`). The issuer metadata under
`/.well-known/oauth-authorization-server/poppy` and
`/.well-known/oauth-protected-resource` are public through `access_control`
like the MCP OAuth metadata.

**2. The agent's browser, on the shop firewall:**

```yaml
        shop:
            # … the existing configuration
            custom_authenticators:
                - Koh\SyliusPoppy\Security\BrowserSessionAuthenticator
```

**3. Poppy requests on the Shop API**, if `shop_api.enabled` is on:

```yaml
        api_shop:
            # … the existing configuration
            custom_authenticators:
                - Koh\SyliusPoppy\Security\ShopApiAuthenticator
```

This authenticator only looks at requests with a `Poppy-Session` header; the
JWT login keeps working for everything else.

## Purge

Expired Sessions, tokens, browser-join codes and one-time ids are removed by

```bash
bin/console koh:poppy:purge
```

Run it daily. Nothing depends on it for correctness; without it the tables
only grow.

## Configuration

```yaml
# config/packages/koh_poppy.yaml — the defaults
koh_poppy:
    enabled: true             # serve poppy.json at all
    server: true              # false: declare the website alone (web: {})
    organization_name: ~      # default: the channel name
    issuer: ~                 # default: https://{channel hostname}/poppy, one per channel
    domains: []               # with a fixed issuer: every domain that selects it
    scopes: {}                # empty: account:read and account:write, see below
    sign_in:
        direct: true
        device: true
        device_scopes: ['account:read']   # what the cross-device flow may grant
    web:
        browser_session: true
        disabled: false       # ask agents to use the Shop API instead (needs shop_api)
        unscoped: false       # the website gives a joined browser full account access
    feedback: true
    excluded_tasks: {}        # 'Pay by invoice': 'Only by phone, +49 …'
    shop_api:
        enabled: false
        prefix: /api/v2/shop
        openapi_path: /api/v2/docs.jsonopenapi
        read_scope: account:read
        write_scope: account:write
    access_token_ttl: 3600
    session_lifetime: 86400
    refresh_token_ttl: 7776000  # 0: until the customer disconnects
    clients:
        allow: []             # non-empty: only these agents (client_id URL or host)
        block: []
    dpop_nonces: false
    rate_limits:              # per client_id; device_page per client address
        token: { limit: 60, interval: '1 minute' }
        revoke: { limit: 30, interval: '1 minute' }
        device: { limit: 10, interval: '1 minute' }
        feedback: { limit: 20, interval: '1 hour' }
        device_page: { limit: 10, interval: '10 minutes' }
    table_prefix: koh_poppy_
```

The shop's own scopes, each with a description a customer and a model
understand and, optionally, hints (both or neither):

```yaml
koh_poppy:
    scopes:
        'orders:read': { description: 'See your orders. Needed to track one', changes: none, personal_data: true }
        'orders:write': { description: 'Change and cancel orders', changes: irreversible, personal_data: true }
    sign_in: { device_scopes: ['orders:read'] }
    shop_api: { read_scope: 'orders:read', write_scope: 'orders:write' }
```

Never change an issuer that agents already use: their User IDs and refresh
tokens are bound to it.

## Upgrading from 1.x (Poppy 0.2)

Run `bin/console doctrine:migrations:migrate`: the migration adds the
access-token and browser-join tables and the new Session columns, and drops
nothing. Rename `session_token_ttl` to `access_token_ttl` and
`account_token_ttl` to `refresh_token_ttl`, move `browser_session` under
`web`, replace the scope lists under `sign_in` with `direct`/`device`
switches, and add `tasks` and `browser-session/authorize` to the endpoint
firewall pattern. Agents that spoke 0.2 have to move to 1.0; refresh tokens
they hold keep working.

## Templates and translations

The pages extend `@SyliusShop/shared/layout/base.html.twig` through
`@KohSyliusPoppy/shop/_layout.html.twig`; override that one file at
`templates/bundles/KohSyliusPoppyBundle/shop/_layout.html.twig` to match a
theme. Translations ship in German and English under `koh_poppy.*`.

## Security notes

- Consent pages cannot be framed and are never cached; every decision is a
  POST with a CSRF token. Opening a device link approves nothing.
- The agent's name and logo on the consent page are the agent's own claims;
  the page always shows the host its metadata is published on next to them.
- The authorization request is kept server-side while the customer signs in.
  The redirect URI never travels through the customer's browser.
- Agent metadata is fetched over HTTPS only, without redirects and with short
  timeouts. Fetched directly, it goes through Symfony's
  `NoPrivateNetworkHttpClient`, which checks the address actually connected
  to. Fetched through a proxy, that check cannot apply — the address connected
  to is the proxy's — so the proxy has to keep private destinations out; the
  pre-flight check of the name still runs.
- The fetch uses the proxy in `KOH_POPPY_PROXY` if set, else the one in
  `HTTPS_PROXY`, and ignores `NO_PROXY`. The own setting is for an egress
  proxy that admits only listed hosts: an agent's domain is whatever the
  agent says it is and cannot be on a list, so such a setup gives this fetch
  a proxy port of its own. A value that is not an `http://` or `https://` URL
  is refused.
- Browser join takes a one-time code that only the browser that loaded the
  page can submit (a `__Host-` cookie, `SameSite=Strict`) and only the agent
  can authorize, with its Session header; the access token never reaches the
  browser. The shop's own cookie, `__Host-koh_poppy_browser`, carries the join
  id with an HMAC under the kernel secret, is `Secure`, `HttpOnly`,
  `SameSite=Lax`, and expires with the Session. A signed-out join leaves the
  browser's own login alone.

## Licence

MIT. See [LICENSE](LICENSE).
