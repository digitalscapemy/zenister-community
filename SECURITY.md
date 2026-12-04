# Security policy

## Reporting a vulnerability

Please do **not** open a public issue for a security problem.

Report it privately through GitHub: **Security → Report a vulnerability** on
this repository (a private security advisory). Include:

- what is affected (route, feature, version or commit),
- how to reproduce it,
- the impact you see.

We aim to acknowledge a report within 3 working days and to tell you what we
plan to do within 10. Please give us a reasonable time to release a fix before
you disclose anything publicly. We credit reporters who want to be credited.

## Scope

In scope: this repository's code (the web app, the public API, the MCP server,
the admin panel, webhooks and the Docker image).

Out of scope: your own deployment's configuration (TLS, reverse proxy,
firewall, leaked keys in your environment), third-party platforms' APIs, and
issues that need a compromised admin account.

## Supported versions

Only the latest commit on `main` receives security fixes.
