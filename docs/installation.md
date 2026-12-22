# Installation

## Composer

```bash
composer require blackcube/proxy-middleware
```

## Requirements

- PHP 8.2+
- `psr/http-message ^2.0`
- `psr/http-server-handler ^1.0`
- `psr/http-server-middleware ^1.0`
- `yiisoft/http ^1.4`
- `yiisoft/proxy-middleware ^1.0`

`yiisoft/proxy-middleware` provides the exception classes thrown at request time
(`Yiisoft\ProxyMiddleware\Exception\InvalidConnectionChainItemException`,
`Yiisoft\ProxyMiddleware\Exception\RfcProxyParseException`). It also brings `yiisoft/network-utilities`, whose
`IpHelper` and `IpRanges` validate and match the IPs.

The package does not provide a PSR-7 implementation: the application supplies one, as any PSR-15 application does.

## The class to import

Both packages are installed side by side, and both define a class named `TrustedHostsNetworkResolver`. Import the one
from this package:

```php
use Blackcube\ProxyMiddleware\TrustedHostsNetworkResolver;
```

The upstream class `Yiisoft\ProxyMiddleware\TrustedHostsNetworkResolver` rejects CIDR ranges in `withTrustedIps()`.

## Configuration

The package ships no config-plugin and no params. Nothing is registered in the container until the application does
it. See [integration.md](integration.md) for the Yii3 wiring.

## Verifying the installation

```php
use Blackcube\ProxyMiddleware\TrustedHostsNetworkResolver;

$middleware = (new TrustedHostsNetworkResolver())->withTrustedIps(['10.0.0.0/8']);
```

The call returns a new instance. With the upstream class, the same call throws `InvalidArgumentException`
(`"10.0.0.0/8" is not a valid IP.`).
