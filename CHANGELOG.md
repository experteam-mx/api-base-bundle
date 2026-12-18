# Changelog

Notable changes to this package. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and versions follow [Semantic Versioning](https://semver.org/).

## [5.0.3] - 2026-12-17

### Fixed
- A route that does not exist, a method the route does not allow, or a record that does not exist now responds 404 or 405 with status `fail` and a generic message, without the internal URL or class names.

## [5.0.2] - 2026-11-26

### Added
- `experteam:supervisor:fatal-alert`, a Supervisor event listener. When a worker reaches FATAL it emails support and logs the event to ELK. The email goes by Symfony Mailer when the API has it, and otherwise through the API Services email route, retrying once on a transport error either way. A rejected or unreachable email is logged too. It is configured under `supervisor_alert` and reads `SUPERVISOR_FATAL_ALERT_EMAIL` and `MY_POD_NAMESPACE`. The email is an HTML template with the DHL colors, in `src/Resources/supervisor-fatal-alert.html`.

## Earlier versions

Versions before 5.0.2 are described by their git tags.
