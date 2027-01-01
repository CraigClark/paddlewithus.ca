# Technical documentation

For developers who maintain or extend the site.

## Activity registration

- [Architecture](activity-architecture.md): product, variation and order model, the registration handler, family discount, views, emails, hooks
- [Testing and troubleshooting](activity-testing.md): manual test scenarios, common issues, diagnostic snippets
- [Deployment notes](activity-deployment.md): required modules, Stripe config, policy nodes, family discount promotion
- [picc_registration README](../../html/modules/custom/picc_registration/README.md): the module's own notes
- [picc_discount README](../../html/modules/custom/picc_discount/README.md): the family discount and per-session sales

## Swim test

- [Architecture](swim-test-architecture.md): modules, data model, flows, key files
- [Testing and troubleshooting](swim-test-testing.md): manual test scenarios, common issues, field permissions
- [Deployment notes](swim-test-deployment.md): first deploy, update hooks, cron, translation updates

## Attendance

- [Architecture](attendance-architecture.md): the picc_attendance entity, access, recording, the coach and history views, the retention purge
- [Testing](attendance-testing.md): manual test scenarios
- [Deployment](attendance-deployment.md): install, later deploys, turning attendance on for a program, retention, troubleshooting
- Background: the [original plan](../planning/attendance-plan.md) and the [user acceptance test results](../uat-results/picc-attendance-test-results.md)

## Profiles admin

- [Profiles admin](profile-admin.md): the Views-based replacement for `/admin/people/profiles`, customer profile labels

## Pages and content

- [Home page](home-page.md): which blocks and view make up the home page, the order, the styles and how to change each part
- [Content patterns](content-patterns.md): the `picc-*` HTML that content uses in Full HTML for heroes, cards, bands, FAQs and other layouts, and the review marks to remove before go-live
- [French translations](translations.md): where interface French lives (fr.po and config translations), adding a string, contexts, wording rules
- [Content deploy](content-deploy.md): the export and import commands that carry the refresh content to prod by UUID
- [daisyui_ext README](../../html/themes/custom/daisyui_ext/README.md): building the theme CSS, DaisyUI themes, and the theme's kernel tests

## Icons

- [Icon system](icons.md): how Material Icons and custom SVGs are wired into menu pickers and content, and how to add new icons

## Gift cards

- [Architecture, testing and deployment](giftcard-architecture.md): commerce_giftcard plus picc_giftcard, PDF card, safety checks, deploy steps

## Site notices

- [picc_notices README](../../html/modules/custom/picc_notices/README.md): welcome emails and messages to families, the send record, the sending limits, the crontab line. The user side is [Emailing families](../user/notices.md).

## Mailing lists (Brevo)

- [picc_brevo README](../../html/modules/custom/picc_brevo/README.md): how contacts reach Brevo, the opt-out record, test mode, the cleanup and backfill. The user side is [communications](../user/communications.md).
- [Deployment](brevo-deployment.md): settings, the crontab for the Brevo jobs, the one-time backfill
