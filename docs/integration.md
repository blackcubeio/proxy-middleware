# Yii3 integration

The package registers nothing. The application does three things:

1. define the middleware in the container, with its trusted IPs;
2. place it in the middleware stack;
3. read the client IP and the URI where it needs them.

## Defining the middleware

The constructor takes no argument, so the container can build the class without a definition. Built that way, the
middleware has no trusted IP: the client IP is always `REMOTE_ADDR`. A definition adds the trusted proxies.

`config/web/di/proxy.php`:

```php
use Blackcube\ProxyMiddleware\TrustedHostsNetworkResolver;

return [
    TrustedHostsNetworkResolver::class => [
        'withTrustedIps()' => [['10.0.0.0/8', '172.16.0.0/12']],
    ],
];
```

`withTrustedIps()` receives one argument, the list, hence the nested array. The Yii container keeps the instance
returned by the method, so the immutable `with*()` methods can be used in a definition.

### Trusted IPs from the environment

The proxy addresses usually depend on the deployment. The Blackcube Yii starter (`starter`) reads them from the environment
variable `APP_TRUSTED_HOSTS`, a comma-separated list, through its `App\AppEnvironment::getTrustedHosts()` method (application
code, not part of this package), in `config/web/di/proxy.php`:

```php
use App\AppEnvironment;
use Blackcube\ProxyMiddleware\TrustedHostsNetworkResolver;

$appEnvironment = AppEnvironment::create();
$trustedHosts = $appEnvironment->getTrustedHosts();

$config = [];
if (empty($trustedHosts) === false) {
    $config = [
        TrustedHostsNetworkResolver::class => [
            'withTrustedIps()' => [$trustedHosts],
        ],
    ];
}

return $config;
```

```bash
APP_TRUSTED_HOSTS=10.0.0.0/8,2001:db8::/32
```

An empty list given to `withTrustedIps()` is accepted and gives the same result as no definition. An invalid entry
throws `InvalidArgumentException` when the container builds the middleware.

### Other settings

When the configuration needs more than trusted IPs, for example a custom header group with a callable, a closure
definition keeps it in plain PHP:

```php
use Blackcube\ProxyMiddleware\TrustedHostsNetworkResolver;

return [
    TrustedHostsNetworkResolver::class => static fn (): TrustedHostsNetworkResolver =>
        (new TrustedHostsNetworkResolver())
            ->withTrustedIps(['10.0.0.0/8'])
            ->withForwardedHeaderGroups([
                [
                    'ip' => 'x-forwarded-for',
                    'protocol' => ['front-end-https', ['on' => 'https', 'off' => 'http']],
                    'host' => 'x-forwarded-host',
                    'port' => 'x-forwarded-port',
                ],
            ])
            ->withConnectionChainItemsAttribute('proxyChain'),
];
```

The methods are described in [resolver.md](resolver.md).

## Place in the middleware stack

`config/web/di/application.php`, in the `MiddlewareDispatcher` definition:

```php
use Blackcube\ProxyMiddleware\TrustedHostsNetworkResolver;
use Yiisoft\ErrorHandler\Middleware\ErrorCatcher;
use Yiisoft\Router\Middleware\Router;
use Yiisoft\Session\SessionMiddleware;

'withMiddlewares()' => [
    [
        ErrorCatcher::class,
        TrustedHostsNetworkResolver::class,
        SessionMiddleware::class,
        // body parsing, content negotiation, ...
        Router::class,
    ],
],
```

The order follows from what the middleware does:

- **After `ErrorCatcher`.** An invalid forwarded header (bad IP, protocol, host or port, unparsable `Forwarded` value)
  makes the middleware throw. The middleware does not catch these exceptions; placed after `ErrorCatcher`, they become
  an error response.
- **Before everything that reads the client IP or the URI.** Middlewares placed before it see `REMOTE_ADDR`, the URI of
  the internal server and all the forwarded headers. Middlewares and handlers placed after it see the attribute
  `requestClientIp`, the rewritten URI and only the forwarded headers that were used.

## Reading the client IP

```php
use Blackcube\ProxyMiddleware\TrustedHostsNetworkResolver;

$clientIp = $request->getAttribute(TrustedHostsNetworkResolver::ATTRIBUTE_REQUEST_CLIENT_IP);
```

The attribute name is `requestClientIp`. Its value is a string, or `null` when the request has no `REMOTE_ADDR` or an
empty one.

## Reading the URI

After the middleware, `$request->getUri()` carries the resolved scheme, host and port; path and query are unchanged.
Only the parts the forwarded values provide are replaced, the port following the rule described in
[resolver.md](resolver.md#uri). A URL built from this URI carries the public scheme and host instead of those of the
internal server.

## Reading the proxy chain

When `withConnectionChainItemsAttribute('proxyChain')` is configured, the request also carries the list of validated
chain items:

```php
/** @var list<array{ip: string, protocol: ?string, host: ?string, port: int|string|null, ipIdentifier: ?string}>|null $chain */
$chain = $request->getAttribute('proxyChain');
```

The content of this list is described in [resolver.md](resolver.md#attributes); `port` is a string only for an item
resolved by `reverseObfuscateIpIdentifier()`.
