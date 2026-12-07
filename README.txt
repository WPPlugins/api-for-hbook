=== API for HBook ===
Contributors: gertc
Requires at least: 7.0
Tested up to: 7.1
Stable tag: 0.8.0
Requires PHP: 8.0
License: GPL v2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

MCP server and REST API for the HBook booking plugin — availability, pricing, quotes and quote-committed reservation creation.


== Description ==
If you are already using the HBook plugin from Maestrel, this plugin will add a REST API and an MCP server to your website. Having this allows you - or others - to check availability, get a price quote or even book your accommodation automatically. Having an API is a first step towards an AI-agent friendly booking system.

The plugin tries to be as light as possible, all the information about your accommodation, prices and availability is provided by HBook itself.

If you don\'t specify a language, the plugin will return information in the default language of your website. If you do, the plugin will try to use the Polylang plugin to retrieve information in the requested language. The supported languages are listed by `GET /hbook-ai/v1/languages`.

== MCP ==

Besides the REST API, the plugin exposes the same functionality as an MCP server (Model Context Protocol, revision 2026-07-28) at `POST /hbook-ai/v1/mcp`, so AI agents can use the booking tools directly. It uses the same API keys, scopes and rate limits as the REST API. The site\'s agentic resources are advertised at `/.well-known/ard.json` (Agentic Resource Discovery), which needs pretty permalinks; the same manifest is available at `GET /hbook-ai/v1/ard.json`.
This MCP server uses the latest spec, 2026-07-28. It is NOT compatible with legacy spec.

== Authentication ==

The catalog (`GET /accommodations`, `GET /accommodations/{id}`,
`GET /languages`, `GET /customer-fields`) is public — no credential
required. Everything else takes Bearer API keys
(`Authorization: Bearer hai_...`), issued and revoked via
WP-CLI (`wp hbook-ai-key create|revoke`). Every key carries one or more
scopes:

| Scope   | Grants                                                            |
|---------|-------------------------------------------------------------------|
| `read`  | availability, price, coupons, reservation read-back               |
| `quote` | `POST /quotes`, `GET /quotes/{id}`                                |
| `book`  | `POST /reservations`                                              |

A **client label** groups several keys under one identity: quotes and
idempotency keys bind to the client, not to individual keys.

Every 401 answers with a `WWW-Authenticate: Bearer resource_metadata=...`
challenge pointing at the RFC 9728 protected-resource metadata
(`GET /hbook-ai/v1/oauth-protected-resource.json`; with pretty permalinks
also `/.well-known/oauth-protected-resource[/wp-json/hbook-ai/v1[/mcp]]`).
That document is where OAuth clients will find the authorization servers
for this API — none are configured yet, since API keys are the credential
today.

== REST API ==

Full documentation in the included openapi file
  GET /hbook-ai/v1/accommodations
  GET /hbook-ai/v1/accommodations/{id}
  POST /hbook-ai/v1/availability
  POST /hbook-ai/v1/price
  POST /hbook-ai/v1/coupons/validate
  GET /hbook-ai/v1/languages
  POST /hbook-ai/v1/quotes
  GET /hbook-ai/v1/quotes/{id}
  POST /hbook-ai/v1/reservations
  GET /hbook-ai/v1/reservations/{reference}
  GET /hbook-ai/v1/customer-fields
  GET /hbook-ai/v1/ard.json
  GET /hbook-ai/v1/openapi.json

== Notes ==

The maintainer of this plugin is in no way associated with Maestrel.
The plugin has been tested with HBook 2.2.1

== Installation ==
First make sure you have installed and activated the HBook plugin.
Then import the plugin in your WordPress site and activate it. On activation
it will check if a compatible version of the HBook plugin exists.

Without any more effort a couple of publicly available endpoints are already
available on the REST API - e.g. list which accommodations you have.

If you also want to allow other systems to create quotes or create reservations,
you have to go to the command line and generate a key for this other system.

Open a command line and type:
wp hbook-ai-key create --scope=quote,book,read --client=agent-1
This will create a key that provides complete access to all endpoints.

Note, an MCP server will always need a key, even if it only wants to access 
public endpoints.
== Changelog ==
0.8:
   - Remarks from WordPress team
   - Public catalog endpoints (accommodations, languages, customer-fields) — no key required
   - OAuth discovery: RFC 9728 protected-resource metadata and WWW-Authenticate challenges on 401s

0.7:
   - Add an MCP server endpoint for AI agents (MCP 2026-07-28, streamable HTTP)
   - Add agentic discovery: /.well-known/ard.json (ARD) and the OpenAPI JSON endpoint

0.6:
   - Fix all errors reported by WP check plugin

0.5:
   - Add support for multi-language sites with Polylang
   - fix: don't store too much info
   - add swagger file

0.4:
   - option/choice-id discovery on GET /accommodations/{id}
   - fix: uninstall should remove tables
   - fix: unknown accommodation ids are 404, not 500

0.3:
   - self-documenting argument schemas in the REST index
   - security enhancements

0.2: 
  - Add POST quotes, POST reservations

0.1: 
  - Initial version, only some GET operations
  
