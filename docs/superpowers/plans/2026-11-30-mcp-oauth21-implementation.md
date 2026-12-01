<!--
SPDX-FileCopyrightText: 2026 Thomas Vincent
SPDX-License-Identifier: GPL-2.0-or-later
-->

# MCP OAuth 2.1 and connected apps implementation plan

## Authentication boundary

The authorization flow uses Cacti's normal browser authentication and session.
The authorization page loads Cacti's `include/auth.php`, so the configured
authentication method controls how the user signs in. On Cacti's `develop`
line, this includes the configured OpenID Connect login provider. The plugin
does not call that provider directly, duplicate its OIDC flow, or treat an
OIDC access token as an MCP token.

After sign-in, the MCP authorization server presents its own consent page and
issues an authorization code. Its token endpoint exchanges that code for
MCP-scoped access and refresh tokens. MCP API calls continue to use only those
tokens (or existing personal tokens), never Cacti's browser cookie. This also
works on Cacti 1.2.31 using whichever interactive authentication method that
installation has configured.

## Implementation sequence

Keep each stage reviewable and testable. Use the current `develop` head, keep
the PHP plugin free of runtime Composer dependencies, and preserve personal
token behavior throughout the rollout.

1. **OAuth storage and primitives.** Add client, authorization-code, and grant
   storage with prepared statements. Store only hashes of authorization codes,
   access tokens, and refresh tokens. Enforce short code lifetime, one-time
   use, exact redirect URI matching, PKCE S256, fixed `abilities:read` scope,
   canonical resource audience, refresh rotation, and family revocation after
   replay. Make migrations idempotent and revoke grants on uninstall.
2. **Metadata and client registration.** Serve authorization-server and
   protected-resource metadata from plugin-local routes, usable when Cacti is
   installed below a URL path. Implement Client ID Metadata Documents and
   Dynamic Client Registration only after validating exact redirect URIs.
   Metadata fetches must reject non-HTTPS URLs, credentials, private or
   loopback destinations, DNS rebinding, redirects, and oversized or slow
   responses. Do not derive the public issuer or resource URL from request
   headers.
3. **Authorization and consent.** Add a browser authorization page using
   `include/auth.php`. Require the API realm, validate `response_type`,
   `client_id`, `redirect_uri`, `state`, `code_challenge_method=S256`, the
   challenge, and the `resource` before rendering. Display the client name,
   client host, redirect host, resource, and scope. Require a Cacti-CSRF
   protected POST to grant or deny. Return `iss` and `state` on redirects.
4. **Token exchange and API authentication.** Add a public token endpoint
   using the token-only request bootstrap, without loading a browser session.
   Exchange valid codes once and rotate refresh tokens atomically. Extend
   bearer authentication to distinguish personal and OAuth access token
   prefixes, but return the same principal shape and recheck the Cacti account,
   enabled status, realm, audience, expiry, and revocation on every API call.
5. **Connected apps.** Add a self-service page under the API realm so users
   can inspect and revoke their grants. Add grant revocation to the existing
   admin page. Use POST-only actions and Cacti's CSRF validation. Revocation
   must take effect on the next MCP request.
6. **End-to-end validation.** Exercise discovery, registration, sign-in,
   consent, code exchange, MCP discovery and tool calls, refresh rotation,
   connected-app revocation, and denial through the actual PHP endpoints on
   both a Cacti 1.2.31 fixture and current `develop`. For `develop`, include a
   user signed in by the configured OpenID Connect login provider. Also verify
   that an OIDC token or browser cookie alone cannot call the MCP API.

## Required regression coverage

- Valid local login and configured OIDC login both establish a Cacti session
  that can reach the consent page; the user identity and realm are read from
  that session.
- Missing session, disabled user, missing API realm, cancelled consent, and
  invalid CSRF submission issue no authorization code.
- Reject redirect mismatch, missing state, non-S256 PKCE, wrong resource,
  unknown client, expired or reused code, and wrong verifier without issuing
  usable tokens.
- A code is single-use under concurrent exchange. Refresh rotates once; replay
  revokes that token family. Expiry, account disablement, realm removal, and
  user revocation stop access immediately.
- Browser cookies and OIDC provider tokens are not accepted by either the MCP
  endpoint or token endpoint as bearer credentials.
- CIMD resolution rejects redirects, DNS rebinding, private and loopback IPs,
  and oversized responses; explicitly configured client host policy is tested.
- Hosted-client flow is checked with the MCP Inspector and a real browser
  session. Record any hosting rewrite required for root-level well-known
  discovery; direct plugin-local metadata routes remain authoritative.

## Completion criteria

OAuth is production-ready only when all six stages are implemented, local and
hosted checks pass, endpoint-level integration tests pass on both Cacti lines,
and the sign-in/control behavior above is verified. Until then, the README and
setup page must continue to describe personal tokens as the supported remote
authentication method.
