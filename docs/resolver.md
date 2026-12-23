# `TrustedHostsNetworkResolver`

```
namespace Blackcube\ProxyMiddleware;

class TrustedHostsNetworkResolver implements MiddlewareInterface
```

The middleware reads `REMOTE_ADDR` and the forwarded headers, walks the proxy chain while the hops are trusted, then
sets the client IP, rewrites the URI and removes the forwarded headers it did not use.

## Constants

| Constant | Value |
|---|---|
| `FORWARDED_HEADER_RFC` | `'forwarded'` |
| `FORWARDED_HEADER_GROUP_RFC` | `'forwarded'`, the RFC 7239 `Forwarded` header as a header group |
| `FORWARDED_HEADER_GROUP_X_PREFIX` | `['ip' => 'x-forwarded-for', 'protocol' => 'x-forwarded-proto', 'host' => 'x-forwarded-host', 'port' => 'x-forwarded-port']` |
| `DEFAULT_FORWARDED_HEADER_GROUPS` | `[FORWARDED_HEADER_GROUP_RFC, FORWARDED_HEADER_GROUP_X_PREFIX]` |
| `TYPICAL_FORWARDED_HEADERS` | `['forwarded', 'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'x-forwarded-port', 'front-end-https']` |
| `ATTRIBUTE_REQUEST_CLIENT_IP` | `'requestClientIp'` |

## Configuration

The constructor takes no argument. Each `with*()` method validates its input, throws `InvalidArgumentException` on
invalid input, and returns a new instance.

| Method | Default |
|---|---|
| `withTrustedIps(array $trustedIps)` | `[]`, no proxy is trusted |
| `withForwardedHeaderGroups(array $headerGroups)` | `DEFAULT_FORWARDED_HEADER_GROUPS` |
| `withTypicalForwardedHeaders(array $headerNames)` | `TYPICAL_FORWARDED_HEADERS` |
| `withConnectionChainItemsAttribute(?string $attribute)` | `null`, no chain attribute |

### `withTrustedIps(array $trustedIps): self`

The IPs of the proxies whose forwarded values are believed. Each entry is a plain IPv4 or IPv6 address, or a CIDR range.

```php
$resolver = (new TrustedHostsNetworkResolver())
    ->withTrustedIps([
        '10.0.0.0/8',
        '172.16.0.0/12',
        'fd00::/8',
        '203.0.113.42',
    ]);
```

| Entry | Result |
|---|---|
| `''` or a non-string | `Trusted IP must be non-empty string.` |
| contains `/` but is not a valid CIDR range (`10.0.0.0/33`, `10.0.0.0/abc`, `999.999.999.999/24`) | `"10.0.0.0/33" is not a valid CIDR range.` |
| no `/` and not an IP (`not-an-ip`) | `"not-an-ip" is not a valid IP.` |

The named ranges of `Yiisoft\NetworkUtilities\IpRanges` (`private`, `localhost`, ...) and negated entries
(`!10.0.0.0/8`) are rejected by the same rules.

### `withForwardedHeaderGroups(array $headerGroups): self`

The headers that carry the forwarded values, as an ordered list of groups. A group is either:

- `TrustedHostsNetworkResolver::FORWARDED_HEADER_GROUP_RFC`, the RFC 7239 `Forwarded` header;
- an array with exactly the keys `ip`, `protocol`, `host`, `port`, in this order, each one naming a header.

The `protocol` key takes one of three forms:

| Form | Example | The header value is |
|---|---|---|
| header name | `'x-forwarded-proto'` | used as is; must be `http` or `https` |
| `[headerName, mapping]` | `['front-end-https', ['on' => 'https', 'off' => 'http']]` | looked up in the mapping (exact, case-sensitive key) |
| `[headerName, callable]` | `['x-forwarded-proto', static fn (string $value): ?string => strtolower($value)]` | passed to the callable, which returns `http`, `https` or `null` |

The mapping values are checked when the method is called. The callable result is checked at request time.

```php
$resolver = (new TrustedHostsNetworkResolver())
    ->withTrustedIps(['10.0.0.0/8'])
    ->withForwardedHeaderGroups([
        TrustedHostsNetworkResolver::FORWARDED_HEADER_GROUP_RFC,
        [
            'ip' => 'x-forwarded-for',
            'protocol' => ['front-end-https', ['on' => 'https', 'off' => 'http']],
            'host' => 'x-forwarded-host',
            'port' => 'x-forwarded-port',
        ],
    ]);
```

Rejected input, for example:

- an empty list: `Forwarded header groups can't be empty.`;
- a string other than the RFC constant: `Forwarded header group must be either an associative array or
  TrustedHostsNetworkResolver::FORWARDED_HEADER_GROUP_RFC constant.`;
- missing, extra or reordered keys: `Invalid array keys for forwarded header group. The allowed and required keys are:
  "ip", "protocol", "host", "port".`;
- an empty header name: `Header name for "host" must be non-empty string.`;
- a mapping value other than `http` or `https`: `Value in mapping for protocol header must be a valid protocol. Allowed
  values are: "http", "https" (case-sensitive).`

### `withTypicalForwardedHeaders(array $headerNames): self`

The forwarded headers to remove from the request when they are not part of the group that was used (see
[Header filtering](#header-filtering)). An empty list throws `Typical forwarded headers can't be empty.`, an empty
name throws `Typical forwarded header must be non-empty string.`

### `withConnectionChainItemsAttribute(?string $attribute): self`

The name of a request attribute that receives the validated chain items (see [Attributes](#attributes)). `null`
disables it. An empty string throws `Attribute can't be empty.`

## Resolution

`process()` runs the following steps.

### No `REMOTE_ADDR`

When the server params have no `REMOTE_ADDR`, or an empty one, `requestClientIp` is set to `null`, the chain
attribute (if configured) to `null`, and the request is passed on otherwise unchanged: no header is removed, the URI is
not touched.

### Building the chain

The chain is a list of items, each with an IP, a protocol, a host and a port. The first item is `REMOTE_ADDR`, the
proxy the server talks to. The header groups are tried in their configured order; the first group whose IP header is
present and non-empty is used, the others are ignored.

With a group of separate headers (`X-Forwarded-*`):

- the IP header is split on commas and trimmed; the entries are reversed, so the chain goes from `REMOTE_ADDR` towards
  the client: `X-Forwarded-For: client, proxy1, proxy2` gives `REMOTE_ADDR`, `proxy2`, `proxy1`, `client`;
- the protocol, host and port headers are read as single values and copied into every item, `REMOTE_ADDR` included;
  a list such as `X-Forwarded-Proto: https, http` is not split and fails validation; an empty header or the value `0`
  counts as absent, except for a protocol header configured with a mapping or a callable, which receives `0`.

With the RFC `Forwarded` group:

- each value of the header is one element; its directives are `for` (required), `by`, `proto` and `host`, any other
  directive throws; the elements are reversed the same way;
- directive names and values are lower-cased by the parser (`Yiisoft\Http\HeaderValueHelper`), so `proto=HTTPS` is
  read as `https`;
- each element gives its own protocol and host; the port comes from the `host` directive (`host="example.com:8443"`),
  or, when that one has none, from the `for` directive (`for="203.0.113.9:4711"`);
- `for` may hold an IPv4, a bracketed IPv6 (`for="[2001:db8::1]"`), the identifier `unknown`, or an obfuscated
  identifier such as `_hidden` (see [extension.md](extension.md));
- the `REMOTE_ADDR` item has an IP only: no protocol, host or port;
- values containing `:` or `[` must be quoted, as RFC 7239 requires;
- a value holding several comma-separated elements cannot be parsed and throws `RfcProxyParseException`; several
  elements must reach the middleware as separate values of the header. Whether repeated `Forwarded` lines arrive as
  separate values depends on the server and on the PSR-7 factory.

Every item is validated while the chain is built, before any trust decision: an invalid IP, protocol, host or port
anywhere in the used headers throws (see [Errors](#errors)).

### Header filtering

The headers listed by `withTypicalForwardedHeaders()` that do not belong to the used group are removed from the
request. When no group was used, the last configured group counts as the used one: with the default groups, the
`X-Forwarded-*` headers are kept and `Forwarded` and `Front-End-Https` are removed.

### Walking the chain

The walk starts at `REMOTE_ADDR` and moves towards the client:

1. the current item becomes the result;
2. if its IP is trusted, the walk moves to the next item; otherwise it stops.

The walk also stops, keeping the previous item as the result, when the next item:

- has an IP in a private range (`10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `fd00::/8`), even if that IP is
  trusted;
- has no IP: the identifier `unknown`, or an obfuscated identifier that was not resolved.

The result is therefore the first untrusted hop, or the last item reached. Its IP is the client IP, and its protocol,
host and port are used for the URI.

Without trusted IPs, the walk stops on `REMOTE_ADDR`: the client IP is `REMOTE_ADDR`.

### URI

The parts of the resulting item that are not `null` replace those of the request URI:

- protocol: `withScheme()`;
- host: `withHost()`;
- port: `withPort()`. When the item has a protocol but no port, the standard port of the protocol is used (443 for
  `https`, 80 for `http`): the URI does not keep the port of the internal server. A port sent by the proxy takes
  precedence. Without a protocol, the port is left as it is.

With a group of separate headers, every item carries the protocol, host and port headers, so the URI follows these
headers whenever the IP header is present, including when `REMOTE_ADDR` is not trusted. With the RFC group, the
`REMOTE_ADDR` item has no protocol, host or port: the URI is rewritten only when the walk goes past `REMOTE_ADDR`.

### Attributes

- `requestClientIp` (`ATTRIBUTE_REQUEST_CLIENT_IP`): the IP of the resulting item.
- The chain attribute, when configured: the list of validated items, that is `REMOTE_ADDR` and every trusted item the
  walk went through. The resulting item is in the list only when it is `REMOTE_ADDR` or trusted. Each item is an array:

| Key | Type | Content |
|---|---|---|
| `ip` | `string` | IP of the hop |
| `protocol` | `?string` | `http`, `https` or `null` |
| `host` | `?string` | forwarded host |
| `port` | `?int` | forwarded port; for an item resolved by `reverseObfuscateIpIdentifier()`, the string it returned |
| `ipIdentifier` | `?string` | RFC 7239 identifier (`_hidden`) when the `for` directive held one, otherwise `null` |

## Examples

Trusted IPs: `10.0.0.0/8` unless stated. Request URI as received by the server: `http://internal:8080/path`. The
"Headers left" column lists the forwarded headers that remain on the request.

| `REMOTE_ADDR` | Forwarded headers | `requestClientIp` | URI | Headers left |
|---|---|---|---|---|
| none | `X-Forwarded-For: 203.0.113.9`, `X-Forwarded-Proto: https`, `X-Forwarded-Host: example.com` | `null` | `http://internal:8080/path` | all |
| `10.0.0.5`, no trusted IPs configured | same | `10.0.0.5` | `https://example.com/path` | `x-forwarded-*` |
| `10.0.0.5` | same | `203.0.113.9` | `https://example.com/path` | `x-forwarded-*` |
| `10.0.0.5` | same + `X-Forwarded-Port: 8443` | `203.0.113.9` | `https://example.com:8443/path` | `x-forwarded-*` |
| `198.51.100.7` (not trusted) | same as row 1 | `198.51.100.7` | `https://example.com/path` | `x-forwarded-*` |
| `10.0.0.5` | `X-Forwarded-For: 203.0.113.9, 10.0.0.6` | `10.0.0.5` (private hop) | `http://internal:8080/path` | `x-forwarded-for` |
| `10.0.0.5`, trusted `10.0.0.0/8` and `198.51.100.0/24` | `X-Forwarded-For: 203.0.113.9, 198.51.100.7` | `203.0.113.9` | `http://internal:8080/path` | `x-forwarded-for` |
| `10.0.0.5` | `Forwarded: for=203.0.113.9;proto=https;host=example.com`, `X-Forwarded-For: 192.0.2.1`, `Front-End-Https: on` | `203.0.113.9` | `https://example.com/path` | `forwarded` |
| `10.0.0.5`, no trusted IPs configured | `Forwarded: for=203.0.113.9;proto=https;host=example.com` | `10.0.0.5` | `http://internal:8080/path` | `forwarded` |
| `10.0.0.5` | `Forwarded: for="203.0.113.9:4711";proto=https` | `203.0.113.9` | `https://internal:4711/path` | `forwarded` |
| `10.0.0.5` | `Forwarded: for=unknown` | `10.0.0.5` | `http://internal:8080/path` | `forwarded` |
| `10.0.0.5` | `Front-End-Https: on` only | `10.0.0.5` | `http://internal:8080/path` | none |

With a custom group that maps `Front-End-Https` to the protocol:

```php
$resolver = (new TrustedHostsNetworkResolver())
    ->withTrustedIps(['10.0.0.0/8'])
    ->withForwardedHeaderGroups([
        [
            'ip' => 'x-forwarded-for',
            'protocol' => ['front-end-https', ['on' => 'https', 'off' => 'http']],
            'host' => 'x-forwarded-host',
            'port' => 'x-forwarded-port',
        ],
    ]);
```

| `REMOTE_ADDR` | Forwarded headers | `requestClientIp` | URI |
|---|---|---|---|
| `10.0.0.5` | `X-Forwarded-For: 203.0.113.9`, `Front-End-Https: on` | `203.0.113.9` | `https://internal/path` |
| `10.0.0.5` | `X-Forwarded-For: 203.0.113.9`, `Front-End-Https: yes` | `RuntimeException`: `Unable to resolve "yes" protocol via mapping.` | |

In the first row, the host is not forwarded and stays `internal`; the port becomes 443, the standard port of `https`,
and is therefore not shown.

## Errors

The exceptions thrown by `process()` are not caught by the middleware. Place it after an error catcher (see
[integration.md](integration.md#place-in-the-middleware-stack)).

| Exception | Cause | Message, for example |
|---|---|---|
| `Yiisoft\ProxyMiddleware\Exception\InvalidConnectionChainItemException` | invalid IP in the IP header or the `for` directive | `"not-an-ip" is not a valid IP.` |
| same | protocol header value other than `http` or `https` (case-sensitive) | `"HTTPS" protocol is not allowed. Allowed values are: "http", "https" (case-sensitive).` |
| same | invalid host | `"bad host" is not a valid host.` |
| same | port outside 1-65535 | `"70000" is not a valid port. Port must be a number between 1 and 65535.` |
| `Yiisoft\ProxyMiddleware\Exception\RfcProxyParseException` | invalid content of the `for` directive | `Contents of "for" directive is invalid.` |
| same | `Forwarded` value that cannot be parsed | `Unable to parse RFC header value: "...".` |
| same | `for` directive missing | `"for" directive is required.` |
| same | unknown directive | `"foo" is not a valid directive. Allowed values are: "by", "for", "proto", "host" (case-insensitive).` |
| same | bracketed value that is not an IPv6 | `Enclosing in square brackets assumes presence of valid IPv6, "..." given.` |
| `RuntimeException` | protocol header value absent from the mapping | `Unable to resolve "yes" protocol via mapping.` |
| same | protocol callable returns `null` | `Unable to resolve "..." protocol via callable.` |
| same | protocol callable returns a non-empty string other than `http` or `https` | `Value returned from callable for protocol header must be a valid protocol. ...` |
| same | invalid data returned by `reverseObfuscateIpIdentifier()` | see [extension.md](extension.md) |
| `InvalidArgumentException` | protocol callable returns `''` or a non-string | `Value returned from callable for protocol header must be non-empty string.` |

Both `Yiisoft\ProxyMiddleware\Exception` classes extend `Exception`.
