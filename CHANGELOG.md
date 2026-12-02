# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.1.0] - 2026-12-02

## [1.0.1] - 2026-11-28

### Fixed

- `TrustedHostsNetworkResolver::process()`: a resolved protocol without a resolved port now sets the standard port of that protocol (443 for `https`, 80 for `http`) on the request URI. Behind a TLS proxy that sends no `X-Forwarded-Port`, the URI kept the port of the internal server (`https://example.com:80/`). A port sent by the proxy still wins; without a resolved protocol the port is left untouched.

## [1.0.0] - 2026-10-25

Initial release.
