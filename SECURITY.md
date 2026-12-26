# Security policy

## Supported versions

| Version | Supported |
|---|---|
| 0.1.x | Yes |

## Reporting

Report vulnerabilities privately through the repository's security advisories:
https://github.com/gouveatech/profiler/security/advisories/new

Do not open public issues for security problems. Include the affected version, a minimal reproduction with
synthetic data and the impact you observed.

## Scope

The profiler is a development tool. Its main guarantees are listed in [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md):
- it is inert outside `APP_ENV=local`;
- it only serves allowed client addresses;
- it never stores bound SQL values, headers, cookies, session values or request bodies.

Any way to break one of these is a security issue.

Out of scope, documented as limitations: free-text redaction is pattern-based, and an `APP_ENV=local`
application published through a public reverse proxy that strips forwarding headers cannot be protected by the
client allow-list.
