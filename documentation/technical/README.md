# Technical documentation

For developers maintaining or extending the site.

## Activity registration

- [Architecture](activity-architecture.md) — product/variation/order model, handler, family discount, views, emails, hooks
- [Testing and troubleshooting](activity-testing.md) — manual test scenarios, common issues, diagnostic snippets
- [Deployment notes](activity-deployment.md) — required modules, Stripe config, policy nodes, family discount promo setup

## Swim test

- [Architecture](swim-test-architecture.md) — modules, data model, flows, key files
- [Testing and troubleshooting](swim-test-testing.md) — manual test scenarios, common issues, field permissions reference
- [Deployment notes](swim-test-deployment.md) — first deploy, update hooks, cron setup, translation updates

## Profiles admin

- [Profiles admin](profile-admin.md) — Views-based replacement for `/admin/people/profiles`, customer profile labels

## Icons

- [Icon system](icons.md) — how Material Icons + custom SVGs are wired into menu pickers and content; how to add new icons

## Gift cards

- [Architecture, testing and deployment](giftcard-architecture.md): commerce_giftcard plus picc_giftcard, PDF card, safety checks, deploy steps

## Mailing lists (Brevo)

- [picc_brevo README](../../html/modules/custom/picc_brevo/README.md): how contacts reach Brevo, the opt-out record, test mode, the cleanup and backfill. The user side is [communications](../user/communications.md).
- [Deployment](brevo-deployment.md): settings, the crontab for the Brevo jobs, the one-time backfill
