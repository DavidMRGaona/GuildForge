# Project documentation index

> Core 3.8.0

## Reference

- [Project overview](./project-overview.md) — Executive summary, tech stack, features
- [System architecture](./architecture.md) — Layers, patterns, dependency injection, security
- [Source tree analysis](./source-tree-analysis.md) — Annotated directory structure
- [Component inventory](./component-inventory.md) — Vue pages, components, composables, stores, types
- [API contracts](./api-contracts.md) — Routes, endpoints, validation, middleware, HTTP resources
- [Data models](./data-models.md) — DB schema, domain entities, VOs, enums, DTOs

## Guides

- [README.md](../README.md) — Quick start guide
- [Development guide](./development-guide.md) — Installation, commands, testing
- [Deployment guide](./deployment-guide.md) — Docker, CI/CD, environment variables, monitoring
- [What CI and local checks run](./ci-and-tests.md) — Blocks by path, storage zones, `make test-changed`, changing a rule
- [Real time](./realtime.md) — Optional WebSockets: variables, the Reverb process and the proxy rule
- [Push notifications](./web-push.md) — Optional browser push: VAPID keys, push services, privacy
- [Usage analytics](./analytics.md) — Optional Umami analytics: variables, what is and is never measured, heatmaps, privacy
- [Server errors](./system-errors.md) — Errors grouped by fingerprint, their notices and the «Errores» page
- [Module development guide](./modules/README.md) — Structure, SDK, scaffolding, testing
- [Writing knowledge guides](./modules/knowledge-guides.md) — In-app help guides for modules
- [Module CI/CD](./module-ci-cd.md) — Release pipeline with GitHub Actions

## Module documentation

Each module is its own repository; its README is also at `src/modules/<name>/README.md` once the module is cloned.

- [announcements](https://github.com/DavidMRGaona/guildforge-announcements) — Announcements system
- [channel-notifications](https://github.com/DavidMRGaona/guildforge-channel-notifications) — Channel notifications
- [cookie-consent](https://github.com/DavidMRGaona/guildforge-cookie-consent) — Cookie consent management
- [event-registrations](https://github.com/DavidMRGaona/guildforge-event-registrations) — Event registrations
- [game-tables](https://github.com/DavidMRGaona/guildforge-game-tables) — Game tables and campaigns
- [memberships](https://github.com/DavidMRGaona/guildforge-memberships) — Membership and dues system
- [tournaments](https://github.com/DavidMRGaona/guildforge-tournaments) — Tournaments with Swiss pairing
- [venue-bookings](https://github.com/DavidMRGaona/guildforge-venue-booking) — Venue bookings
