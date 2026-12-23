# Extension

The configuration (trusted IPs, header groups, typical headers, chain attribute) goes through the `with*()` methods.
Subclassing is needed for one thing only: resolving obfuscated identifiers of the RFC 7239 `Forwarded` header.

## Obfuscated identifiers

RFC 7239 lets a proxy hide an address behind an identifier that starts with `_`:

```
Forwarded: for=_hidden;proto=https;host=example.com
```

The middleware recognises `unknown` and identifiers matching `_` followed by letters, digits, `_`, `.` or `-`. For such
an item it has no IP:

- `unknown` stops the walk;
- an `_identifier` is passed to `reverseObfuscateIpIdentifier()`. By default the method returns `null`, the item keeps
  no IP and the walk stops on the previous item.

## `reverseObfuscateIpIdentifier()`

```php
protected function reverseObfuscateIpIdentifier(
    string $ipIdentifier,
    array $validatedConnectionChainItems,
    array $remainingConnectionChainItems,
    RequestInterface $request,
): ?array
```

| Parameter | Content |
|---|---|
| `$ipIdentifier` | the identifier, for example `_hidden` |
| `$validatedConnectionChainItems` | the items validated so far, starting with `REMOTE_ADDR` (same shape as the chain attribute, see [resolver.md](resolver.md#attributes)) |
| `$remainingConnectionChainItems` | the items not walked yet, towards the client |
| `$request` | the request, after [header filtering](resolver.md#header-filtering) |

Return value:

- `null`: the identifier is not resolved; the walk stops on the previous item.
- `[ip, port]`: `ip` is a non-empty string holding a valid IP; `port` is `null` or a non-empty string holding a number
  between 1 and 65535. The IP and the port replace those of the item, then the walk goes on as for any other item:
  trust check, private range check. The protocol and host of the element are kept, and so is the identifier in the
  `ipIdentifier` key of the item.

The returned data is checked; invalid data throws `RuntimeException`:

| Returned | Message |
|---|---|
| `[]` | `Reverse-obfuscated IP data can't be empty.` |
| keys other than `0` and `1` | `Invalid array keys for reverse-obfuscated IP data. The allowed and required keys are: "0", "1".` |
| `ip` empty or not a string | `IP returned from reverse-obfuscated IP data must be non-empty string.` |
| `ip` not a valid IP | `IP returned from reverse-obfuscated IP data is not valid.` |
| `port` empty or not a string | `Port returned from reverse-obfuscated IP data must be non-empty string.` |
| `port` outside 1-65535 | `Port returned from reverse-obfuscated IP data is not valid.` |

## Example

A subclass that resolves identifiers from a table known to the application:

```php
namespace App\Proxy;

use Blackcube\ProxyMiddleware\TrustedHostsNetworkResolver;
use Psr\Http\Message\RequestInterface;

class IdentifierResolver extends TrustedHostsNetworkResolver
{
    /**
     * @param array<string, string> $identifiers Identifier (for example "_hidden") => IP.
     */
    public function __construct(private array $identifiers = [])
    {
        parent::__construct();
    }

    protected function reverseObfuscateIpIdentifier(
        string $ipIdentifier,
        array $validatedConnectionChainItems,
        array $remainingConnectionChainItems,
        RequestInterface $request,
    ): ?array {
        $ip = $this->identifiers[$ipIdentifier] ?? null;

        return $ip === null ? null : [$ip, null];
    }
}
```

The `with*()` methods clone the instance, so they return the subclass and keep its state:

```php
$resolver = (new IdentifierResolver(['_hidden' => '203.0.113.9']))
    ->withTrustedIps(['10.0.0.0/8']);
```

With `REMOTE_ADDR` `10.0.0.5` and `Forwarded: for=_hidden;proto=https;host=example.com`, the client IP is
`203.0.113.9` and the URI becomes `https://example.com/path`. Without the subclass, the client IP is `10.0.0.5` and the
URI is unchanged.

In a Yii3 application, the subclass replaces the class of the package in the container definition and in the
middleware stack:

```php
use App\Proxy\IdentifierResolver;

return [
    IdentifierResolver::class => [
        '__construct()' => [
            'identifiers' => ['_hidden' => '203.0.113.9'],
        ],
        'withTrustedIps()' => [['10.0.0.0/8']],
    ],
];
```

```php
'withMiddlewares()' => [
    [
        ErrorCatcher::class,
        IdentifierResolver::class,
        // ...
    ],
],
```

The attribute name stays `TrustedHostsNetworkResolver::ATTRIBUTE_REQUEST_CLIENT_IP`.

## What does not extend

| Element | Reason |
|---|---|
| Chain building, walk, private range rule, header filtering | `private` methods |
| URI rewrite | inside `process()`, which can only be overridden whole |
| Configuration state | `private` properties, set only through the `with*()` methods |
| Allowed protocols (`http`, `https`), RFC directives, port bounds, standard ports | `private` constants |
| `Yiisoft\ProxyMiddleware\TrustedHostsNetworkResolver` | not a parent class: this class is a copy of it |
