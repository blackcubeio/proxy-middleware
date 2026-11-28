<?php

declare(strict_types=1);

/**
 * @copyright 2010-2026 Blackcube - Philippe Gaultier
 * @license https://www.blackcube.io/license
 * @link https://www.blackcube.io
 */

namespace Blackcube\ProxyMiddleware;

use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Yiisoft\Http\HeaderValueHelper;
use Yiisoft\NetworkUtilities\IpHelper;
use Yiisoft\NetworkUtilities\IpRanges;
use Yiisoft\ProxyMiddleware\Exception\InvalidConnectionChainItemException;
use Yiisoft\ProxyMiddleware\Exception\RfcProxyParseException;

use function count;
use function in_array;
use function is_array;
use function is_callable;
use function is_string;

/**
 * Copy of {@see \Yiisoft\ProxyMiddleware\TrustedHostsNetworkResolver} with CIDR
 * support added to {@see self::withTrustedIps()}.
 *
 * The upstream class rejects any entry that is not a plain IP, even though
 * its matching logic (based on {@see IpRanges}) already supports CIDR ranges.
 * Since every piece of state in the upstream class is private, we cannot
 * extend it cleanly; the class is duplicated here. The code follows the
 * Blackcube coding standard; the logic is the upstream one, with two
 * behavioural changes:
 *  - the validation in `withTrustedIps()` also accepts entries like
 *    "10.0.0.0/8";
 *  - a resolved protocol without a resolved port sets the standard port of
 *    that protocol (443 for https, 80 for http) on the request URI, instead
 *    of leaving the port of the internal server.
 *
 * Forked from yiisoft/proxy-middleware (BSD-3-Clause).
 * Original code: Copyright (c) 2008 Yii Software (https://www.yiiframework.com/).
 * See LICENSE.md for the full text of both copyright notices.
 *
 * @psalm-type ProtocolResolvingMapping = array<non-empty-string, self::PROTOCOL_*>
 * @psalm-type ProtocolResolvingCallable = \Closure(non-empty-string): ?non-empty-string
 * @psalm-type ProtocolConfig = lowercase-string | array{0: lowercase-string, 1: ProtocolResolvingMapping | ProtocolResolvingCallable}
 * @psalm-type SeparateForwardedHeaderGroup = array{
 *     ip: lowercase-string,
 *     protocol: ProtocolConfig,
 *     host: lowercase-string,
 *     port: lowercase-string,
 * }
 * @psalm-type ForwardedHeaderGroup = self::FORWARDED_HEADER_GROUP_RFC | SeparateForwardedHeaderGroup
 * @psalm-type ForwardedHeaderGroups = non-empty-list<ForwardedHeaderGroup>
 *
 * @psalm-type RawConnectionChainItem = array{
 *     ip: ?non-empty-string,
 *     protocol: ?self::PROTOCOL_*,
 *     host: ?non-empty-string,
 *     port: ?int,
 *     ipIdentifier: ?non-empty-string,
 * }
 * @psalm-type ConnectionChainItem = array{
 *     ip: non-empty-string,
 *     protocol: ?self::PROTOCOL_*,
 *     host: ?non-empty-string,
 *     port: ?int,
 *     ipIdentifier: ?non-empty-string,
 * }
 *
 * @copyright 2010-2026 Blackcube - Philippe Gaultier
 * @license https://www.blackcube.io/license
 * @link https://www.blackcube.io
 */
class TrustedHostsNetworkResolver implements MiddlewareInterface
{
    public const FORWARDED_HEADER_RFC = 'forwarded';
    public const FORWARDED_HEADER_GROUP_RFC = self::FORWARDED_HEADER_RFC;
    public const FORWARDED_HEADER_GROUP_X_PREFIX = [
        'ip' => 'x-forwarded-for',
        'protocol' => 'x-forwarded-proto',
        'host' => 'x-forwarded-host',
        'port' => 'x-forwarded-port',
    ];
    public const DEFAULT_FORWARDED_HEADER_GROUPS = [
        self::FORWARDED_HEADER_GROUP_RFC,
        self::FORWARDED_HEADER_GROUP_X_PREFIX,
    ];
    public const TYPICAL_FORWARDED_HEADERS = [
        'forwarded',
        'x-forwarded-for',
        'x-forwarded-host',
        'x-forwarded-proto',
        'x-forwarded-port',
        'front-end-https',
    ];

    public const ATTRIBUTE_REQUEST_CLIENT_IP = 'requestClientIp';

    private const ALLOWED_RFC_HEADER_DIRECTIVES = [
        'by',
        'for',
        'proto',
        'host',
    ];

    private const PROTOCOL_HTTP = 'http';
    private const PROTOCOL_HTTPS = 'https';
    private const ALLOWED_PROTOCOLS = [
        self::PROTOCOL_HTTP,
        self::PROTOCOL_HTTPS,
    ];
    private const DEFAULT_PORTS = [
        self::PROTOCOL_HTTP => 80,
        self::PROTOCOL_HTTPS => 443,
    ];

    private const PORT_MIN = 1;
    private const PORT_MAX = 65535;

    /**
     * @psalm-var list<non-empty-string>
     */
    private array $trustedIps = [];
    /**
     * @psalm-var ForwardedHeaderGroups
     */
    private array $forwardedHeaderGroups = self::DEFAULT_FORWARDED_HEADER_GROUPS;
    /**
     * @psalm-var list<lowercase-string>
     */
    private array $typicalForwardedHeaders = self::TYPICAL_FORWARDED_HEADERS;
    /**
     * @psalm-var ?non-empty-string
     */
    private ?string $connectionChainItemsAttribute = null;

    public function __construct()
    {
    }

    /**
     * Returns a new instance with changed list of connection chain trusted IPs and/or CIDR ranges.
     *
     * @param string[] $trustedIps List of trusted IPs (e.g. "192.168.1.1") or CIDR ranges (e.g. "10.0.0.0/8").
     */
    public function withTrustedIps(array $trustedIps): self
    {
        $validatedIps = [];
        foreach ($trustedIps as $ip) {
            $this->assertIsNonEmptyString($ip, 'Trusted IP');

            if (str_contains($ip, '/') === true) {
                try {
                    IpHelper::getCidrBits($ip);
                } catch (InvalidArgumentException) {
                    throw new InvalidArgumentException('"' . $ip . '" is not a valid CIDR range.');
                }
            } elseif (IpHelper::isIp($ip) === false) {
                throw new InvalidArgumentException('"' . $ip . '" is not a valid IP.');
            }

            $validatedIps[] = $ip;
        }

        $new = clone $this;
        $new->trustedIps = $validatedIps;

        return $new;
    }

    public function withForwardedHeaderGroups(array $headerGroups): self
    {
        $this->assertNonEmpty($headerGroups, 'Forwarded header groups');

        /** @psalm-var non-empty-array $headerGroups */

        $allowedHeaderGroupKeys = [
            'ip',
            'protocol',
            'host',
            'port',
        ];
        $validatedHeaderGroups = [];
        foreach ($headerGroups as $headerGroup) {
            if ($headerGroup === self::FORWARDED_HEADER_GROUP_RFC) {
                $validatedHeaderGroups[] = $headerGroup;
            } elseif (is_array($headerGroup) === true) {
                $this->assertNonEmpty($headerGroup, 'Forwarded header group array');
                $this->assertExactKeysForArray($allowedHeaderGroupKeys, $headerGroup, 'forwarded header group');

                $validatedHeaderGroup = [];
                foreach ([
                    'ip',
                    'host',
                    'port',
                ] as $key) {
                    $this->assertIsNonEmptyString($headerGroup[$key], 'Header name for "' . $key . '"');
                    $validatedHeaderGroup[$key] = $this->normalizeHeaderName($headerGroup[$key]);
                }

                if (is_string($headerGroup['protocol']) === true) {
                    $this->assertNonEmpty($headerGroup['protocol'], 'Header name for "protocol"');
                    $validatedHeaderGroup['protocol'] = $this->normalizeHeaderName($headerGroup['protocol']);
                } elseif (is_array($headerGroup['protocol']) === true) {
                    $this->assertNonEmpty($headerGroup['protocol'], 'Protocol header config array');
                    $this->assertExactKeysForArray([
                        0,
                        1,
                    ], $headerGroup['protocol'], 'protocol header config');
                    $this->assertIsNonEmptyString($headerGroup['protocol'][0], 'Header name for "protocol"');
                    $headerName = $this->normalizeHeaderName($headerGroup['protocol'][0]);

                    if (is_array($headerGroup['protocol'][1]) === true) {
                        $this->assertNonEmpty($headerGroup['protocol'][1], 'Values in mapping for protocol header');

                        foreach ($headerGroup['protocol'][1] as $key => $value) {
                            $this->assertIsNonEmptyString($key, 'Key in mapping for protocol header');
                            $this->assertIsAllowedProtocol($value, 'Value in mapping for protocol header');
                        }
                    } elseif (is_callable($headerGroup['protocol'][1]) === false) {
                        $message = 'Protocol header resolving must be specified either via an associative array or a ' .
                            'callable.';

                        throw new InvalidArgumentException($message);
                    }

                    $validatedHeaderGroup['protocol'] = [
                        $headerName,
                        $headerGroup['protocol'][1],
                    ];
                } else {
                    throw new InvalidArgumentException('Protocol header config must be either a string or an array.');
                }

                /** @psalm-var SeparateForwardedHeaderGroup $validatedHeaderGroup */

                $validatedHeaderGroups[] = $validatedHeaderGroup;
            } else {
                $message = 'Forwarded header group must be either an associative array or ' .
                    'TrustedHostsNetworkResolver::FORWARDED_HEADER_GROUP_RFC constant.';

                throw new InvalidArgumentException($message);
            }
        }

        $new = clone $this;
        $new->forwardedHeaderGroups = $validatedHeaderGroups;
        return $new;
    }

    public function withTypicalForwardedHeaders(array $headerNames): self
    {
        $this->assertNonEmpty($headerNames, 'Typical forwarded headers');

        $normalizedHeaderNames = [];
        foreach ($headerNames as $headerName) {
            $this->assertIsNonEmptyString($headerName, 'Typical forwarded header');
            $normalizedHeaderNames[] = $this->normalizeHeaderName($headerName);
        }

        $new = clone $this;
        $new->typicalForwardedHeaders = $normalizedHeaderNames;
        return $new;
    }

    public function withConnectionChainItemsAttribute(?string $attribute): self
    {
        if (is_string($attribute) === true) {
            $this->assertNonEmpty($attribute, 'Attribute');
        }

        /** @var ?non-empty-string $attribute */

        $new = clone $this;
        $new->connectionChainItemsAttribute = $attribute;
        return $new;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        /** @var string|null $remoteAddr */
        $remoteAddr = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        if (empty($remoteAddr) === true) {
            $response = $this->handleNotTrusted($request, $handler);
        } else {
            [$forwardedHeaderGroup, $connectionChainItems] = $this->getConnectionChainItems($remoteAddr, $request);
            $request = $this->filterTypicalForwardedHeaders($forwardedHeaderGroup, $request);

            $validatedConnectionChainItems = [];
            $connectionChainItem = $this->iterateConnectionChainItems(
                $connectionChainItems,
                $validatedConnectionChainItems,
                $request,
            );

            if ($this->connectionChainItemsAttribute !== null) {
                $request = $request->withAttribute($this->connectionChainItemsAttribute, $validatedConnectionChainItems);
            }

            $uri = $request->getUri();

            $protocol = $connectionChainItem['protocol'];
            if ($protocol !== null) {
                $uri = $uri->withScheme($protocol);
            }

            $host = $connectionChainItem['host'];
            if ($host !== null) {
                $uri = $uri->withHost($host);
            }

            // A proxy that tells the protocol but not the port — or whose
            // protocol is forced — means the standard port: otherwise the URI
            // would keep the internal server's one, "https://host:80".
            $port = $connectionChainItem['port'];
            if ($port === null && $protocol !== null) {
                $port = self::DEFAULT_PORTS[$protocol];
            }
            if ($port !== null) {
                $uri = $uri->withPort($port);
            }

            $request = $request
                ->withUri($uri)
                ->withAttribute(self::ATTRIBUTE_REQUEST_CLIENT_IP, $connectionChainItem['ip']);

            $response = $handler->handle($request);
        }

        return $response;
    }

    protected function reverseObfuscateIpIdentifier(
        string $ipIdentifier,
        array $validatedConnectionChainItems,
        array $remainingConnectionChainItems,
        RequestInterface $request,
    ): ?array {
        return null;
    }

    private function assertNonEmpty(string|array $value, string $name, bool $inRuntime = false): void
    {
        if (empty($value) === true) {
            $exceptionClassName = $inRuntime === true ? RuntimeException::class : InvalidArgumentException::class;

            throw new $exceptionClassName($name . ' can\'t be empty.');
        }
    }

    private function assertExactKeysForArray(
        array $allowedKeys,
        array $array,
        string $name,
        bool $inRuntime = false,
    ): void {
        if (array_keys($array) !== $allowedKeys) {
            $allowedKeysStr = implode('", "', $allowedKeys);
            $message = 'Invalid array keys for ' . $name . '. The allowed and required keys are: "' . $allowedKeysStr . '".';
            $exceptionClassName = $inRuntime === true ? RuntimeException::class : InvalidArgumentException::class;

            throw new $exceptionClassName($message);
        }
    }

    private function assertIsNonEmptyString(mixed $value, string $name, bool $inRuntime = false): void
    {
        if (is_string($value) === false || $value === '') {
            $exceptionClassName = $inRuntime === true ? RuntimeException::class : InvalidArgumentException::class;

            throw new $exceptionClassName($name . ' must be non-empty string.');
        }
    }

    private function assertIsAllowedProtocol(mixed $value, string $name, bool $inRuntime = false): void
    {
        $this->assertIsNonEmptyString($value, $name);

        if ($this->isProtocol($value) === false) {
            $allowedProtocolsStr = implode('", "', self::ALLOWED_PROTOCOLS);
            $message = $name . ' must be a valid protocol. Allowed values are: "' . $allowedProtocolsStr . '" (case-sensitive).';
            $exceptionClassName = $inRuntime === true ? RuntimeException::class : InvalidArgumentException::class;

            throw new $exceptionClassName($message);
        }
    }

    private function handleNotTrusted(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        if ($this->connectionChainItemsAttribute !== null) {
            $request = $request->withAttribute($this->connectionChainItemsAttribute, null);
        }

        return $handler->handle($request->withAttribute(self::ATTRIBUTE_REQUEST_CLIENT_IP, null));
    }

    private function filterTypicalForwardedHeaders(
        string|array $forwardedHeaderGroup,
        ServerRequestInterface $request,
    ): ServerRequestInterface {
        $forwardedHeaders = $this->getForwardedHeadersFromGroup($forwardedHeaderGroup);
        $headers = array_diff($this->typicalForwardedHeaders, $forwardedHeaders);
        foreach ($headers as $header) {
            $request = $request->withoutHeader($header);
        }

        return $request;
    }

    private function getForwardedHeadersFromGroup(string|array $group): array
    {
        $headers = [];

        if (is_string($group) === true) {
            $headers[] = $group;
        } else {
            $headers[] = $group['ip'];
            $headers[] = is_string($group['protocol']) === true ? $group['protocol'] : $group['protocol'][0];
            $headers[] = $group['host'];
            $headers[] = $group['port'];
        }

        return $headers;
    }

    private function normalizeHeaderName(string $headerName): string
    {
        return strtolower($headerName);
    }

    private function getConnectionChainItems(string $remoteAddr, ServerRequestInterface $request): array
    {
        $items = [$this->getConnectionChainItem(ip: $remoteAddr, validateIp: false)];
        $matchedHeaderGroup = null;
        foreach ($this->forwardedHeaderGroups as $forwardedHeaderGroup) {
            if ($matchedHeaderGroup === null) {
                if ($forwardedHeaderGroup === self::FORWARDED_HEADER_GROUP_RFC) {
                    /** @psalm-var list<string> $forwardedHeaderValue */
                    $forwardedHeaderValue = $request->getHeader(self::FORWARDED_HEADER_RFC);
                    if (empty($forwardedHeaderValue) === false && empty($request->getHeaderLine(self::FORWARDED_HEADER_RFC)) === false) {
                        $items = [
                            $items[0],
                            ...array_reverse($this->parseProxiesFromRfcHeader($forwardedHeaderValue)),
                        ];
                        $matchedHeaderGroup = $forwardedHeaderGroup;
                    }
                } else {
                    $forwardedHeaderValue = $request->getHeaderLine($forwardedHeaderGroup['ip']);
                    if ($forwardedHeaderValue !== '') {
                        $items = [];
                        $requestIps = array_merge(
                            [$remoteAddr],
                            array_reverse(array_map('\trim', explode(',', $forwardedHeaderValue))),
                        );
                        foreach ($requestIps as $requestIp) {
                            $items[] = $this->getConnectionChainItem(
                                ip: $requestIp,
                                protocol: $this->getProtocolFromSeparateHeader($request, $forwardedHeaderGroup['protocol']),
                                host: $request->getHeaderLine($forwardedHeaderGroup['host']) ?: null,
                                port: $request->getHeaderLine($forwardedHeaderGroup['port']) ?: null,
                                validateProtocol: is_array($forwardedHeaderGroup['protocol']) === false,
                            );
                        }
                        $matchedHeaderGroup = $forwardedHeaderGroup;
                    }
                }
            }
        }

        return [
            $matchedHeaderGroup ?? $forwardedHeaderGroup,
            $items,
        ];
    }

    private function getProtocolFromSeparateHeader(
        ServerRequestInterface $request,
        string|array $configValue,
    ): ?string {
        $protocol = null;
        if (is_string($configValue) === true) {
            $protocol = $request->getHeaderLine($configValue) ?: null;
        } else {
            $headerName = $configValue[0];
            $initialProtocol = $request->getHeaderLine($headerName);
            if ($initialProtocol !== '') {
                if (is_array($configValue[1]) === true) {
                    $protocol = $configValue[1][$initialProtocol] ?? null;
                    if ($protocol === null) {
                        throw new RuntimeException('Unable to resolve "' . $initialProtocol . '" protocol via mapping.');
                    }
                } else {
                    $protocolCallable = $configValue[1];
                    $protocol = $protocolCallable($initialProtocol);
                    if ($protocol === null) {
                        throw new RuntimeException('Unable to resolve "' . $initialProtocol . '" protocol via callable.');
                    }

                    $this->assertIsAllowedProtocol(
                        $protocol,
                        'Value returned from callable for protocol header',
                        inRuntime: true,
                    );
                }
            }
        }

        return $protocol;
    }

    private function parseProxiesFromRfcHeader(array $proxyItems): array
    {
        $forPattern = '/^(?:(?<ipv4>[^:\[\]]+)|(?:\[(?<ipv6>.+)]))(?::(?<port>\d{1,5}+))?$/';
        $proxies = [];
        foreach ($proxyItems as $proxyItem) {
            try {
                /** @psalm-var array<string, string> $directiveMap */
                $directiveMap = HeaderValueHelper::getParameters($proxyItem);
            } catch (InvalidArgumentException) {
                throw new RfcProxyParseException('Unable to parse RFC header value: "' . $proxyItem . '".');
            }

            if (isset($directiveMap['for']) === false) {
                throw new RfcProxyParseException('"for" directive is required.');
            }

            foreach ($directiveMap as $name => $value) {
                if (in_array($name, self::ALLOWED_RFC_HEADER_DIRECTIVES, true) === false) {
                    $allowedDirectivesStr = implode('", "', self::ALLOWED_RFC_HEADER_DIRECTIVES);
                    $message = '"' . $name . '" is not a valid directive. Allowed values are: "' . $allowedDirectivesStr . '" ' .
                        '(case-insensitive).';

                    throw new RfcProxyParseException($message);
                }
            }

            $host = $directiveMap['host'] ?? null;
            $port = null;
            if ($host !== null) {
                $hostParts = explode(':', $host, 2);
                $host = $hostParts[0];

                if (isset($hostParts[1]) === true) {
                    $port = $hostParts[1];
                }
            }

            $wasIpValidated = false;

            if ($this->isIpIdentifier($directiveMap['for']) === true) {
                $ip = null;
                $ipIdentifier = $directiveMap['for'];
            } else {
                if (preg_match($forPattern, $directiveMap['for'], $matches) === 0) {
                    throw new RfcProxyParseException('Contents of "for" directive is invalid.');
                }

                if (isset($matches['ipv6']) === true && empty($matches['ipv6']) === false) {
                    $ip = $matches['ipv6'];

                    if (IpHelper::isIpv6($ip) === false) {
                        throw new RfcProxyParseException(
                            'Enclosing in square brackets assumes presence of valid IPv6, "' . $ip . '" given.'
                        );
                    }

                    $wasIpValidated = true;
                } else {
                    $ip = $matches['ipv4'];

                    if ($ip === '') {
                        throw new RfcProxyParseException('IP is missing in "for" directive.');
                    }
                }

                if ($port === null && isset($matches['port']) === true) {
                    $port = $matches['port'];
                }

                $ipIdentifier = null;
            }

            $proxies[] = $this->getConnectionChainItem(
                ip: $ip,
                protocol: $directiveMap['proto'] ?? null,
                host: $host,
                port: $port,
                ipIdentifier: $ipIdentifier,
                validateIp: $wasIpValidated === false,
            );
        }

        return $proxies;
    }

    private function getConnectionChainItem(
        ?string $ip = null,
        ?string $protocol = null,
        ?string $host = null,
        ?string $port = null,
        ?string $ipIdentifier = null,
        bool $validateIp = true,
        bool $validateProtocol = true,
    ): array {
        if ($ip !== null && $validateIp === true && IpHelper::isIp($ip) === false) {
            throw new InvalidConnectionChainItemException('"' . $ip . '" is not a valid IP.');
        }

        if ($protocol !== null && $validateProtocol === true && $this->isProtocol($protocol) === false) {
            $allowedProtocolsStr = implode('", "', self::ALLOWED_PROTOCOLS);
            $message = '"' . $protocol . '" protocol is not allowed. Allowed values are: "' . $allowedProtocolsStr . '" ' .
                '(case-sensitive).';

            throw new InvalidConnectionChainItemException($message);
        }

        if ($host !== null && $this->isHost($host) === false) {
            throw new InvalidConnectionChainItemException('"' . $host . '" is not a valid host.');
        }

        if ($port !== null && $this->isPort($port) === false) {
            $portMin = self::PORT_MIN;
            $portMax = self::PORT_MAX;
            $message = '"' . $port . '" is not a valid port. Port must be a number between ' . $portMin . ' and ' . $portMax . '.';

            throw new InvalidConnectionChainItemException($message);
        }

        return [
            'ip' => $ip,
            'protocol' => $protocol,
            'host' => $host,
            'port' => $port !== null ? (int) $port : $port,
            'ipIdentifier' => $ipIdentifier,
        ];
    }

    private function iterateConnectionChainItems(
        array $items,
        array &$validatedItems,
        ServerRequestInterface $request,
    ): array {
        $remainingItems = $items;
        $proxiesCount = 0;
        $item = null;
        $isWalking = true;

        do {
            $proxiesCount++;

            $rawItem = array_shift($remainingItems);
            if ($rawItem['ipIdentifier'] !== null) {
                if ($rawItem['ipIdentifier'] === 'unknown') {
                    $isWalking = false;
                } else {
                    $ipData = $this->reverseObfuscateIpIdentifier(
                        $rawItem['ipIdentifier'],
                        $validatedItems,
                        $remainingItems,
                        $request,
                    );
                    $this->assertReverseObfuscatedIpData($ipData);
                    if ($ipData !== null) {
                        $rawItem['ip'] = $ipData[0];
                        $rawItem['port'] = $ipData[1];
                    }
                }
            }

            if ($isWalking === true) {
                $ip = $rawItem['ip'];
                if ($ip === null || ($proxiesCount > 1 && $this->isPrivateIp($ip) === true)) {
                    $isWalking = false;
                } else {
                    $item = $rawItem;

                    $isIpTrusted = $this->isTrustedIp($ip);
                    if ($proxiesCount === 1 || $isIpTrusted === true) {
                        $validatedItems[] = $item;
                    }

                    if ($isIpTrusted === false) {
                        $isWalking = false;
                    }
                }
            }
        } while ($isWalking === true && count($remainingItems) > 0);

        return $item;
    }

    private function assertReverseObfuscatedIpData(?array $ipData): void
    {
        if ($ipData !== null) {
            $this->assertNonEmpty($ipData, 'Reverse-obfuscated IP data', inRuntime: true);
            $this->assertExactKeysForArray([
                0,
                1,
            ], $ipData, 'reverse-obfuscated IP data', inRuntime: true);
            $this->assertIsNonEmptyString($ipData[0], 'IP returned from reverse-obfuscated IP data', inRuntime: true);

            if ($ipData[1] !== null) {
                $this->assertIsNonEmptyString($ipData[1], 'Port returned from reverse-obfuscated IP data', inRuntime: true);

                if ($this->isPort($ipData[1]) === false) {
                    throw new RuntimeException('Port returned from reverse-obfuscated IP data is not valid.');
                }
            }

            if (IpHelper::isIp($ipData[0]) === false) {
                throw new RuntimeException('IP returned from reverse-obfuscated IP data is not valid.');
            }
        }
    }

    private function isPrivateIp(string $value): bool
    {
        return (new IpRanges([IpRanges::PRIVATE]))->isAllowed($value);
    }

    private function isTrustedIp(string $value): bool
    {
        return empty($this->trustedIps) === false && (new IpRanges($this->trustedIps))->isAllowed($value);
    }

    private function isProtocol(string $value): bool
    {
        return in_array($value, self::ALLOWED_PROTOCOLS, true);
    }

    private function isHost(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private function isPort(string $value): bool
    {
        return $value >= self::PORT_MIN && $value <= self::PORT_MAX;
    }

    private function isIpIdentifier(string $value): bool
    {
        return $value === 'unknown' || preg_match('/^_[\w.-]+$/', $value) !== 0;
    }
}
