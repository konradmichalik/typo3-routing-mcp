<div align="center">

![Extension icon](Resources/Public/Icons/Extension.png)

# TYPO3 extension `typo3_routing_mcp`

[![Latest Stable Version](https://typo3-badges.dev/badge/typo3_routing_mcp/version/shields.svg)](https://extensions.typo3.org/extension/typo3_routing_mcp)
[![Supported TYPO3 versions](https://typo3-badges.dev/badge/typo3_routing_mcp/typo3/shields.svg)](https://extensions.typo3.org/extension/typo3_routing_mcp)
[![Supported PHP Versions](https://img.shields.io/packagist/dependency-v/konradmichalik/typo3-routing-mcp/php?logo=php)](https://packagist.org/packages/konradmichalik/typo3-routing-mcp)
[![Coverage](https://coveralls.io/repos/github/konradmichalik/typo3-routing-mcp/badge.svg?branch=main)](https://coveralls.io/github/konradmichalik/typo3-routing-mcp)
[![CGL](https://img.shields.io/github/actions/workflow/status/konradmichalik/typo3-routing-mcp/cgl.yml?label=cgl&logo=github)](https://github.com/konradmichalik/typo3-routing-mcp/actions/workflows/cgl.yml)
[![Tests](https://img.shields.io/github/actions/workflow/status/konradmichalik/typo3-routing-mcp/tests.yml?label=tests&logo=github)](https://github.com/konradmichalik/typo3-routing-mcp/actions/workflows/tests.yml)
[![License](https://poser.pugx.org/konradmichalik/typo3-routing-mcp/license)](LICENSE.md)

</div>

This extension exposes [`typo3-routing`](https://github.com/konradmichalik/typo3-routing) frontend routes as [MCP](https://modelcontextprotocol.io/) tools over a Streamable HTTP endpoint. Add the `#[McpTool]` PHP attribute to a routed controller method, and an AI agent can invoke your project's own domain endpoints directly, not just generic TYPO3 content operations.

Generic TYPO3 MCP servers can only talk about content: pages, records, files. Your project's own domain endpoints, course search, store locator, whatever your sitepackage needs, are invisible to them. This extension closes that gap: it turns routes you've already declared via `typo3-routing` into MCP tools an agent can call directly.

## ✨ Features

- **One attribute, one tool**: add `#[McpTool]` next to an existing `#[Route]`, flush caches, done
- **Streamable HTTP**: a single endpoint (`/_mcp` by default, configurable), bearer-token gated, usable on staging and production
- **Security by construction**: session-scoped authenticators (`FrontendUserAuthenticator`/`BackendUserAuthenticator`) and request-token-protected routes are never exposed, no matter the attribute

## 🔥 Installation

### Requirements

- TYPO3 13.4 LTS or 14.x
- PHP 8.2, 8.3, 8.4, 8.5, or 8.6
- <img src="https://github.com/konradmichalik/typo3-routing/blob/main/Resources/Public/Icons/Extension.png?raw=true" width="16" height="16" alt=""> [`konradmichalik/typo3-routing`](https://github.com/konradmichalik/typo3-routing) installed and configured

### Composer

[![Packagist](https://img.shields.io/packagist/v/konradmichalik/typo3-routing-mcp?label=version&logo=packagist)](https://packagist.org/packages/konradmichalik/typo3-routing-mcp)
[![Packagist Downloads](https://img.shields.io/packagist/dt/konradmichalik/typo3-routing-mcp?color=brightgreen)](https://packagist.org/packages/konradmichalik/typo3-routing-mcp)

```bash
composer require konradmichalik/typo3-routing-mcp
```

### TER

[![TER downloads](https://typo3-badges.dev/badge/typo3_routing_mcp/downloads/shields.svg)](https://extensions.typo3.org/extension/typo3_routing_mcp)

Download the zip file from [TYPO3 extension repository (TER)](https://extensions.typo3.org/extension/typo3_routing_mcp).

## 🚀 Quick start

Add `#[McpTool]` next to an existing `#[Route]`:

```php
use KonradMichalik\Typo3Routing\Attribute\Route;
use KonradMichalik\Typo3RoutingMcp\Attribute\McpTool;

#[Route(path: '/api/courses/{id}', name: 'course_show', description: 'Fetch a single course by its numeric ID.')]
#[McpTool]
public function show(int $id): ResponseInterface { /* … */ }
```

After a cache flush, `course_show` is an MCP tool on the endpoint (`/_mcp` by default) as soon as the bearer token variable is set. [Connect a client](#connect-a-client) shows the client side.

## ⚡ Usage

### `#[McpTool]` arguments

`#[McpTool]` takes these optional arguments:

| Argument | Type | Default | Description |
| --- | --- | --- | --- |
| `name` | `?string` | route name | Tool name shown to the client. |
| `description` | `?string` | route `description` | Tool description shown to the client. |
| `readOnly` | `bool` | `false` | Sets `readOnlyHint`. A read-only tool carries no `destructiveHint` or `idempotentHint`. |
| `destructive` | `?bool` | derived | Overrides `destructiveHint`, which is `true` for `DELETE` routes and `false` otherwise. |
| `idempotent` | `?bool` | derived | Overrides `idempotentHint`, which is `true` for `GET`, `PUT` and `DELETE` routes and `false` otherwise. |

### Output schema

A route with a [`#[Returns]`](https://github.com/konradmichalik/typo3-routing/blob/main/docs/operating/openapi.md#declaring-a-response-schema) DTO gets an `outputSchema` built from it. Every successful call whose body is a JSON object returns it as `structuredContent` next to the text content. The schema is only set when every declared 2xx response is the same single DTO. Collections get none, because MCP revisions before `2026-07-28` only accept an object schema. Nullable DTO properties also accept `null`.

> [!IMPORTANT]
> The `outputSchema` is a contract: the MCP SDK validates every successful `structuredContent` against it and turns a mismatching response into a tool error. So the schema is only emitted when every public property of the DTO, including nested DTOs, has a precisely mappable type: `int`, `float`, `bool`, `string`, `mixed`, a backed enum, or another DTO that qualifies itself. The tool gets no `outputSchema` (but still returns `structuredContent`) when a property is untyped, a union or intersection type, `array`, `iterable` or `object`, an Extbase domain object, or a class without public properties such as `DateTimeImmutable`, or when the DTO or a nested one implements `JsonSerializable`.

### Audit with `routing:mcp:tools`

List what is exposed, via the TYPO3 console:

```bash
vendor/bin/typo3 routing:mcp:tools
```

### Connect a client

Set the bearer token in the environment of the PHP process that serves TYPO3 (for example `.env` or the PHP-FPM pool; an `export` in your own shell does not reach it) and point an MCP client at the endpoint. Any client that speaks Streamable HTTP works the same way, just configure the URL and the `Authorization` header:

```bash
export ROUTING_MCP_BEARER_TOKEN=<a-long-random-secret>
```

```bash
claude mcp add --transport http my-project \
  https://your-project.example.org/_mcp \
  --header "Authorization: Bearer <a-long-random-secret>"
```

Or, for clients configured via an `mcp.json`-style file (Cursor, VS Code Copilot, and others):

```json
{
  "servers": {
    "my-project": {
      "type": "http",
      "url": "https://your-project.example.org/_mcp",
      "headers": {
        "Authorization": "Bearer <a-long-random-secret>"
      }
    }
  }
}
```

> [!NOTE]
> Without `ROUTING_MCP_BEARER_TOKEN` (or the env var name configured via the extension's `bearerTokenEnvName` setting) set, the endpoint is entirely inactive, not merely unauthenticated.

The `initialize` response also carries an `instructions` field describing how to use the exposed tools (read-only vs. mutating, RFC 9457 error content). Most MCP clients surface this to the connecting agent automatically.

## ⚙️ Configuration

Set these via the extension's TYPO3 Extension Configuration (Admin Tools > Settings > Extension Configuration > `typo3_routing_mcp`):

| Setting | Type | Default | Description |
| --- | --- | --- | --- |
| `bearerTokenEnvName` | string | `ROUTING_MCP_BEARER_TOKEN` | Name of the process environment variable holding the expected bearer token. |
| `endpointPath` | string | `/_mcp` | Request path the middleware listens on. Change this if `/_mcp` collides with something else in your project. |

## 🔒 Security

Read this before exposing routes that change data.

- **Token.** Use a random secret of at least 32 bytes, for example `openssl rand -hex 32`. The extension sets no minimum length. A wrong or missing token is answered with an empty `404`, so the endpoint does not reveal that it exists.
- **One token, all tools.** The token grants access to every exposed tool. There are no per-tool scopes, so expose only routes you are willing to hand to every holder of the token.
- **No rate limiting.** `RouteInvoker` skips a route's rate limit, and this extension adds none, neither per tool nor for failed token attempts. Limit requests to the endpoint path at the web server or proxy.
- **Routes with `BearerTokenAuthenticator`.** The route sees the `Authorization` header of the MCP request. It answers `401` unless its own token is identical to the MCP token, yet `routing:mcp:tools` still lists it as exposed. Routes guarded by a frontend or backend user session, or by a request token, are never exposed.
- **`outputSchema` and writes.** If a response does not match the route's `#[Returns]` DTO, the SDK reports a tool error although the route has already run. An agent may then retry a non-idempotent call. Keep the DTO in line with what the route returns, or do not declare `#[Returns]` on mutating routes.
- **Sessions are files.** They live in `typo3_routing_mcp/mcp-sessions` below the TYPO3 var path (`var/` in Composer mode) and expire after one hour. With several web nodes, use sticky sessions or share that directory.
- **Sites and languages.** A route restricted to certain sites or languages is listed on every site and answers `404` where it does not apply.

## 🧑‍💻 Contributing

Please have a look at [`CONTRIBUTING.md`](CONTRIBUTING.md).

## ⭐ License

This project is licensed under [GNU General Public License 2.0 (or later)](LICENSE.md).
