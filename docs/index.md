# Documentation — blackcube/proxy-middleware

PSR-15 middleware that resolves the client IP and the request URI (scheme, host, port) of a request that went through
one or more reverse proxies.

## What this package gives you

One class, `Blackcube\ProxyMiddleware\TrustedHostsNetworkResolver`. It is a copy of
`Yiisoft\ProxyMiddleware\TrustedHostsNetworkResolver` (yiisoft/proxy-middleware) with two differences:

| Topic | yiisoft/proxy-middleware | This package |
|---|---|---|
| `withTrustedIps()` | plain IPs only | plain IPs and CIDR ranges (`10.0.0.0/8`, `2001:db8::/32`) |
| Protocol resolved, port not resolved | the URI keeps the port of the internal server (`https://example.com:80/`) | the URI gets the standard port of the protocol (443 for `https`, 80 for `http`) |

The rest of the behaviour, the configuration methods and the exceptions are those of yiisoft/proxy-middleware. The
class is a copy and not a subclass because the state of the upstream class is `private`.

For each request, the middleware:

- reads `REMOTE_ADDR` and the forwarded headers (`Forwarded`, `X-Forwarded-*`);
- walks the proxy chain from the server towards the client, as long as the hops are trusted;
- sets the client IP as the request attribute `requestClientIp`;
- rewrites the scheme, host and port of the request URI from the forwarded values;
- removes the forwarded headers that were not used.

```php
use Blackcube\ProxyMiddleware\TrustedHostsNetworkResolver;

$middleware = (new TrustedHostsNetworkResolver())
    ->withTrustedIps([
        '10.0.0.0/8',
        '192.168.1.0/24',
        '2001:db8::/32',
        '203.0.113.42',
    ]);
```

## Contents

| File | Topic |
|---|---|
| [installation.md](installation.md) | Composer install, requirements, the class to import |
| [integration.md](integration.md) | Yii3 wiring: DI definition, trusted IPs from the environment, middleware order, reading the client IP |
| [resolver.md](resolver.md) | Configuration methods, how a request is resolved, worked examples, errors |
| [extension.md](extension.md) | `reverseObfuscateIpIdentifier()`, the only extension point |

## Conventions

- **Immutable configuration.** Every `with*()` method validates its input and returns a new instance.
- **Header names are lower-cased.** Names given to `withForwardedHeaderGroups()` and `withTypicalForwardedHeaders()` are
  stored in lower case.
- **Protocols are `http` and `https`**, compared case-sensitively.
- **No config-plugin.** The package ships no Yii configuration and reads no params: the application defines the trusted
  IPs and places the middleware in its stack.
