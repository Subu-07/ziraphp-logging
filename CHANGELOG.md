# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package
follows [Semantic Versioning](https://semver.org/). Until 1.0, minor versions
may contain breaking changes.

## [0.1.0] - 2026-12-04

### Added

- `LoggerFactory`, building Monolog loggers from channel configuration with
  the stream, daily, stderr, syslog, errorlog, null, stack and custom drivers,
  line or JSON formatting, levels, processors and message placeholders.
- `LogManager`, a PSR-3 logger for the default channel with access to every
  other channel and `reset()` for long-running workers.
- `RequestLoggingMiddleware`, logging one line per request with its status
  and duration.
- `LoggingServiceProvider`, configured from `config/logging.php`, binding
  PSR-3's `LoggerInterface` and discoverable by `ziraphp/service-provider`.

[0.1.0]: https://github.com/Subu-07/ziraphp-logging/releases/tag/v0.1.0
