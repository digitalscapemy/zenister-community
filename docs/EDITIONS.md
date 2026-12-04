# Editions: self-hosted and Cloud

Zenister is open source. Every product feature is in this repository under the
[GNU AGPL v3.0](../LICENSE), and a self-hosted copy has no plan limits. The
hosted edition at [zenister.ai](https://zenister.ai) runs the same code. What
you pay for there is the running of it, not extra features.

## Feature by feature

| Area | Self-hosted (this repository) | Zenister Cloud |
| --- | --- | --- |
| Publishing | All 14 platforms, composer, calendar, queue slots, series, CSV/batch import, retries, channel health | Same |
| Inbox | Comments, messages, reviews and mentions; replies, notes, saved replies, assignment, refresh | Same |
| Insights | Account and post metrics, best times, full post history | Same |
| Automation and developers | Flows, REST API v1, MCP server for AI agents, webhooks, OpenAPI document | Same |
| Teams | Unlimited workspaces and members, roles, audit log, two-factor sign-in, Google/GitHub sign-in | Same |
| Limits | None (`SELF_HOSTED=true`) | Depends on your plan |
| Platform apps | You create a developer app on each platform and pass its review yourself (see [CONNECTORS.md](CONNECTORS.md)) | Zenister's own platform apps: no developer accounts or app reviews for you to handle |
| Running it | You: server, Postgres, Valkey/Redis, storage, mail, HTTPS, backups, updates ([DEPLOY.md](DEPLOY.md)) | We do it: hosting, backups, media storage, email delivery, monitoring, updates |
| Support | GitHub issues and discussions | Support from the Zenister team |
| Billing engine | Included but off; set `SELF_HOSTED=false` to charge your own customers with Stripe or CHIP | Used for Zenister's own plans |

## What stays out of this repository

- The zenister.ai marketing site, blog, pricing copy and legal pages.
- Internal plans and research.
- The Zenister name and logo. The code is AGPL, but the brand is covered by
  [TRADEMARK.md](../TRADEMARK.md): a public service built on this code must use
  its own name and logo.

Some features meant only for large organisations may later be offered in the
Cloud edition alone, for example single sign-on with SAML or white-label
client portals. Everything listed in the table above stays open source.
