# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [2.0.0] - 2026-12-22

### Changed

- The major version follows the Blackcube 2.0.0 packages.
- Declares the packages its code uses and used to receive through other dependencies: `psr/http-message`,
  `psr/http-server-handler`, `psr/http-server-middleware`, `yiisoft/http`.

## [1.1.0] - 2026-12-02

## [1.0.1] - 2026-11-28

### Fixed

- `TrustedHostsNetworkResolver::process()`: a resolved protocol without a resolved port now sets the standard port of that protocol (443 for `https`, 80 for `http`) on the request URI. Behind a TLS proxy that sends no `X-Forwarded-Port`, the URI kept the port of the internal server (`https://example.com:80/`). A port sent by the proxy still wins; without a resolved protocol the port is left untouched.

## [1.0.0] - 2026-10-25

Initial release.
