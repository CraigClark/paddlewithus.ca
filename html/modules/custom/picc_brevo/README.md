# PICC Brevo

Sends newsletter and promotion contacts from the site to Brevo, with proof of consent. Keeps a record of opt-outs so nobody is added back after they leave.

The user guide for the communications people is `documentation/user/communications.md`. Read it first: it explains the rules this module enforces.

## What goes where

- **Brevo** sends newsletters and promotions only. Campaign people write and send them in Brevo.
- **The site** sends all admin email (receipts, waivers, notices) through the host's SMTP server with symfony_mailer. This module doesn't touch site mail. `brevo_mailer` and `brevo_commerce` stay off.

Admin email must never carry promotions. Under CASL that makes it a commercial message, which can't go to people who unsubscribed.

## Why it's built this way

**Brevo learns about people only through this module.** The Brevo plan charges by contact, and unsubscribed and blocklisted contacts count. So we delete people from Brevo once they leave every list. Deleting a contact makes Brevo forget the opt-out. The opt-out record in Drupal (`picc_brevo_suppression`) remembers it instead. That only works if nothing else adds contacts, so manual imports into Brevo are banned (see the user guide).

**The opt-out record stores a hash, not the email.** It holds SHA-256 of the trimmed, lowercased address. That's enough to block a re-add without keeping a list of addresses on the site. It's a table, not a user field, because newsletter signups have no account and the record must outlast account deletion.

**Newsletter signups live only in Brevo.** The webform submission is deleted once Brevo has the contact, so Brevo holds the only copy. The consent proof (CONSENT_* attributes) goes with the contact.

**Consent rules (CASL):**

- Express consent (signup form, volunteer box, checkout box) doesn't expire. It also clears an earlier opt-out, since the person just asked to hear from us.
- Implied consent from a program registration lasts 2 years from the last registration. Opens and clicks don't extend it. Swim-test-only ($0) registrations aren't counted as purchases until that's confirmed.
- There's no removal for inactivity. It was considered and dropped as needless complexity.

**Nothing here ever sends `emailBlacklisted: false`.** A blocklisted contact is skipped, never unblocked.

## Test mode

Dev, local and prod share one Brevo account. So the module defaults to `mode: test`, including in the exported config. In test mode:

- every list key maps to the test list (`test_list_id`, list 5)
- only emails on the `test_emails` allowlist are sent. A line is an exact address, or `@domain` for a whole domain.
- anything else returns `ContactSync::SKIPPED_TEST` without calling Brevo, and the webform submission is kept

Only prod goes live, in its `settings.local.php`:

```php
$config['picc_brevo.settings']['mode'] = 'live';
```

A site missing that line stays in test mode and syncs nothing real. The settings page shows the mode, read with overrides.

The cleanup job and opt-out sync (not built yet) must follow the same rule: in test mode, read and delete only contacts on the test list. In any mode, touch only contacts Drupal created (those with a `CONSENT_TYPE` attribute). That leaves anything not made by Drupal alone.

## API key

The key lives in each site's `settings.local.php`, never in the brevo settings form:

```php
$config['brevo.settings']['api_key'] = '...';
```

`brevo.settings:api_key` is in config_ignore, so `drush cex` never exports it.

Each site has its own key (local, dev, live), so one can be revoked without breaking the others. Brevo keys are restricted. This module and brevo 1.0.6 need:

- **Contacts: All.** Contacts, lists and attributes, and deleting contacts for the cleanup.
- **Account: Read.** brevo 1.0.6 checks the key with `getAccount()` on the status report and its settings form.
- **Everything else: None.** Nothing reads transactional or campaign data, and there are no webhooks.

Brevo keys expire after 90 days without use, and can also have a fixed expiry. When Brevo rejects the key (401), `ContactSync` logs an error and records the time in state (`picc_brevo.auth_failed`). The status report then shows an error under "PICC mailing lists (Brevo)" until a call succeeds again. The same entry shows the mode, and whether sending is on.

The test allowlist (`picc_brevo.settings:test_emails`) is in config_ignore too. This repo is public, and the allowlist holds real people's test addresses. Set it on the settings page or in `settings.local.php`. Never write a real email address, or the address anyone signs in to a service with, in this repo's code, config or docs.

## Pieces

| File | What it does |
|---|---|
| `src/ContactSync.php` | Every write to Brevo. `addWithExpressConsent()` creates or updates a contact, merges interests, sets the consent attributes. Also test mode (`isLive()`, `mayTouch()`, `listIds()`) and `ensureAttributes()`. |
| `src/Suppression.php` | The opt-out record: `isSuppressed()`, `add()`, `remove()`, email normalizing and hashing. |
| `src/Plugin/WebformHandler/BrevoContactHandler.php` | Webform handler "Send contact to Brevo". Pushes right after save if the consent box is ticked. Its settings map the form's elements. |
| `src/Plugin/QueueWorker/WebformSignupWorker.php` | Queue `picc_brevo_webform` on cron. Retries failed pushes and deletes submissions Brevo now holds. |
| `src/Form/SettingsForm.php` | `/admin/config/services/brevo/picc`: switch, list IDs, test list and allowlist. |
| `src/Drush/Commands/PiccBrevoCommands.php` | Setup and checking commands, below. |
| `picc_brevo.install` | The `picc_brevo_suppression` table. |
| `src/Hook/PiccBrevoHooks.php` | Status report entry: mode, sending on or off, rejected key. |

### Webform handler

Used on 2 forms:

- **newsletter_signup:** consent element `consent`, interests from `interests`, language from `preferred_language`, source `newsletter_form`, deletes the submission once Brevo has it.
- **volunteer:** consent element `newsletter_opt_in` (optional box), fixed interest `volunteering`, source `volunteer_form`. Keeps the submission, since the volunteer form has its own 3-year retention.

The push happens in `postSave()`. On failure the contact goes on the queue and is retried on cron. When the queue sees an outage it suspends until the next cron run. Deletion always waits for cron because the confirmation page still needs the submission.

An edited submission only counts when the consent box was just ticked. A box left ticked from last time isn't new consent and could re-add someone who unsubscribed since. A draft completed just now (completed time equals changed time) counts as new.

The consent element's label is saved in Brevo as `CONSENT_TEXT`, in the language of the request.

### Contact attributes

`FIRSTNAME` and `LASTNAME` exist in every Brevo account. The module adds:

| Attribute | Type | Value |
|---|---|---|
| `LANGUAGE` | text | en or fr |
| `INTERESTS` | multiple-choice | Readable values: Camps, Volunteering, Fundraising and events, Club news. Merged over time. |
| `CONSENT_TYPE` | text | express or implied |
| `CONSENT_SOURCE` | text | newsletter_form, volunteer_form, checkout, registration, drush_test |
| `CONSENT_DATE` | date | When consent was given |
| `CONSENT_TEXT` | text | The wording they agreed to (express only) |
| `LAST_REGISTRATION` | date | For the 2-year implied consent clock |

### Drush

- `drush picc-brevo:attributes` creates any missing attributes and reports any with the wrong type. Run it once per Brevo account. `--recreate=NAME` deletes and recreates an attribute whose type is wrong, which wipes that value on every contact.

Interests: Drupal keeps the webform keys (camps, volunteering, fundraising_events, club_news). Brevo stores readable values, because a multiple-choice attribute has no separate label and Brevo's preferences form shows the value as the checkbox text. `ContactSync::INTEREST_OPTIONS` maps key to value. `toBrevoInterests()` and `interestKeysFromBrevo()` convert both ways, and reading back also accepts old key values. An unknown key is dropped with a warning.

To add an interest, add it to the newsletter webform and to `INTEREST_OPTIONS`, then run `drush picc-brevo:attributes --recreate=INTERESTS`. The check compares options as well as type. Recreating wipes interests on every contact, and the preferences forms in Brevo need the field added back. So add interests rarely, and never edit the options in the Brevo UI.

The SDK's `getAttributes()` can't read a multiple-choice attribute (brevo-php 2.0.14 rejects the type), so `ContactSync` reads the attribute list with a plain request through Drupal's HTTP client.
- `drush picc-brevo:lists` lists Brevo lists and their IDs.
- `drush picc-brevo:test-contact you@example.com` adds one test contact. In test mode the address must be on the allowlist.

## Brevo account

- One shared account for all sites. Login details are kept privately, never in this repo (it's public). Free plan for now.
- Lists: Newsletter 3, Promotions 4, Test 5 (development only). There are no other lists.
- petriecanoe.ca is authenticated. communications@ is the sender.

## Tests

Kernel tests run against a mocked Brevo contacts API. Run them inside ddev with a throwaway SQLite database. Never point `SIMPLETEST_DB` at the site's database.

```
ddev exec "SIMPLETEST_DB=sqlite://localhost//tmp/picc-brevo-test.sqlite SIMPLETEST_BASE_URL=http://localhost vendor/bin/phpunit -c html/core html/modules/custom/picc_brevo/tests"
```

The one deprecation notice comes from the contrib brevo module (`brevo_requirements`), not this module.

## Scenarios

What should happen when one person reaches us several ways. Rows marked *planned* depend on code that isn't built yet. Build it to match.

| What the person does | Result |
|---|---|
| Newsletter form, box ticked | Added to both lists with express consent. Submission deleted on cron. |
| Volunteer form, newsletter box not ticked | Nothing sent to Brevo. |
| Volunteer form, box ticked | Added with the Volunteering interest. Submission kept. |
| Volunteer form edited, box left ticked | Nothing sent. Not new consent. |
| Volunteer form edited, box ticked for the first time | Sent. |
| Volunteer form edited, box unticked | Nothing happens. Leaving is done with the unsubscribe link (decided December 14, 2026). |
| Volunteer form saved as a draft, submitted later | Sent when submitted. |
| Signs up twice with different interests | One contact. Interests merge. Latest consent details win. |
| Registers for a program or buys a gift card (*planned*) | New contact: implied consent, both lists, `LAST_REGISTRATION` set. Existing contact: only `LAST_REGISTRATION` is updated. Lists and express consent are never touched. Gift card purchases count (decided December 14, 2026). Swim-test-only ($0) orders don't. |
| Unticks the checkout box (*planned*) | Not added. The account remembers the decline, so the registration sync and backfill skip them. Only 2026 registrants, who never saw the box, are added on implied consent (decided December 14, 2026). |
| Ticks the checkout box (*planned*) | Express consent. Clears any earlier decline or opt-out. |
| Registers, then signs up on a form | Express consent replaces implied. Never expires. |
| Left Promotions, then registers again (*planned*) | Stays off Promotions. |
| Left everything, signs up again after the daily cleanup | Cleanup removed the contact and recorded the opt-out. The signup is new consent: opt-out cleared, added to both lists. |
| Left everything, signs up again before the daily cleanup | Brevo still has them blocklisted. The signup is held and retried every hour for up to 3 days, until the cleanup removes the old contact. Then it goes through. After 3 days the worker gives up, logs a warning and keeps the submission. |
| 2 years since last registration, no express consent (*planned*) | Cleanup deletes them. Expiry isn't an opt-out, so nothing is recorded and they can come back. |
| Changes their account email (*planned*) | The old address expires on its own 2-year clock. So the cleanup must read `CONSENT_TYPE` and `LAST_REGISTRATION` from Brevo, not look people up in Drupal. |
| Deletes their account (*planned*) | Implied consent only: deleted from Brevo. Express consent: kept, because they asked for it separately (decided December 14, 2026). |

## Not built yet

- Registrant sync when an order completes (implied consent, `LAST_REGISTRATION`).
- Daily cleanup job: pull unsubscribes, spam complaints and bounces into the opt-out record and delete those contacts. Delete registrants whose 2 years ran out and who never gave express consent. Must respect test mode and only touch contacts with `CONSENT_TYPE`.
- Backfill command for existing registrants and newsletter submissions. Dry run by default.
- Checkout box for express consent. Not decided: brevo_commerce's pane or our own. Ours would go through `ContactSync`, which brevo_commerce's doesn't.
- Per-list unsubscribe through Brevo's profile update form (a Brevo setting, not code). Campaign footers get "Update your preferences" (profile form with a multi-list field) and "Unsubscribe" (Brevo's unsubscribe form, which blocklists the contact everywhere).
- The opt-out sync must handle both kinds of leaving. A preferences change only removes the contact from list 3 or 4 (it shows in `listUnsubscribed`) and doesn't set `emailBlacklisted`. A contact has left every list when they're on neither 3 nor 4, or they're blocklisted.
- French strings for the admin UI go through `picc_registration/translations/fr.po`.
