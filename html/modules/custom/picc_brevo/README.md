# PICC Brevo

Sends newsletter and promotion contacts from the site to Brevo, with proof of consent. Keeps a record of opt-outs so nobody is added back after they leave, and removes people from Brevo who shouldn't be there.

The user guide for the communications people is `documentation/user/communications.md`. Read it first: it explains the rules this module enforces. Deployment, including the crontab, is in `documentation/technical/brevo-deployment.md`.

## What goes where

- **Brevo** sends newsletters and promotions only. Campaign people write and send them in Brevo.
- **The site** sends all admin email (receipts, waivers, notices) through the host's SMTP server with symfony_mailer. This module doesn't touch site mail. `brevo_mailer` and `brevo_commerce` stay off.

Admin email must never carry promotions. Under CASL that makes it a commercial message, which can't go to people who unsubscribed.

## How people get into Brevo

| Way in | Consent | Code |
|---|---|---|
| Newsletter signup form | Express, both lists | Webform handler, queue `picc_brevo_webform` for retries and deletion |
| "Also send me club news" box on the volunteer form | Express, both lists, Volunteering interest | Same webform handler |
| "Send me club news" box at checkout | Express, both lists | Checkout pane, order placed subscriber, queue `picc_brevo_checkout` |
| Registered or bought a gift card before the checkout box existed | Implied, both lists, 2 years | `drush picc-brevo:backfill`, once |

New orders never add anyone on implied consent. An unticked checkout box means "don't add me" (decided December 14, 2026). Implied consent only comes from the backfill, for people who never saw the box.

## Why it's built this way

**Brevo learns about people only through this module.** The Brevo plan charges by contact, and unsubscribed and blocklisted contacts count. So we delete people from Brevo once they leave every list. Deleting a contact makes Brevo forget the opt-out. The opt-out record in Drupal (`picc_brevo_suppression`) remembers it instead. That only works if nothing else adds contacts, so manual imports into Brevo are banned (see the user guide).

**The opt-out record stores a hash, not the email.** It holds SHA-256 of the trimmed, lowercased address. That's enough to block a re-add without keeping a list of addresses on the site. It's a table, not a user field, because newsletter signups have no account and the record must outlast account deletion.

**Newsletter signups live only in Brevo.** The webform submission is deleted once Brevo has the contact, so Brevo holds the only copy. The consent proof (CONSENT_* attributes) goes with the contact.

**Consent rules (CASL):**

- Express consent (signup form, volunteer box, checkout box) doesn't expire. It also clears an earlier opt-out, since the person just asked to hear from us.
- Implied consent from a registration or gift card purchase lasts 2 years from the last one. Opens and clicks don't extend it. Swim-test-only ($0) orders don't count.
- There's no removal for inactivity. It was considered and dropped as needless complexity.

**Nothing here ever sends `emailBlacklisted: false`.** A blocklisted contact is skipped, never unblocked.

**Nothing talks to Brevo during a page request that matters.** The checkout box and account deletion are queued, so a Brevo outage can't slow or break checkout. The newsletter form pushes right away and falls back to its queue.

## Scheduled jobs

The queues and the cleanup run from the server's crontab with drush, never from Drupal's cron. automated_cron fires on page loads on every site, dev and local included, at no fixed time. The queue workers have no `cron` key, so Drupal's cron leaves them alone. The crontab lines are in the deployment doc.

- `drush queue:run picc_brevo_webform`, `picc_brevo_checkout`, `picc_brevo_account`: every 15 minutes.
- `drush picc-brevo:cleanup`: daily.

Cron must call PHP with `vendor/bin/drush.php`, not `vendor/bin/drush`, which is a shell script. The status report warns when the cleanup hasn't run in 36 hours.

## The daily cleanup

`Cleanup::decide()` is the whole decision, in one pure function with unit tests. For each contact:

1. No `CONSENT_TYPE`: keep. Not made by Drupal.
2. Test mode and not on the allowlist: keep.
3. Test mode and on a real list, or unsubscribed from one: keep (`real_contact`). A test address that's also a real subscriber is never touched.
4. Live mode and on the test list, or unsubscribed from it: keep. Prod never touches test contacts.
5. Blocklisted (unsubscribed from everything, spam complaint, bounce): record the opt-out, then delete.
6. On none of our lists (left every list through the preferences form): record the opt-out, then delete. "Our lists" come from `listIds()`, so 3 and 4 when live and the test list in test mode.
7. Implied consent and `LAST_REGISTRATION` more than 24 months ago: delete. Nothing recorded: expiry isn't an opt-out. Implied consent with no `LAST_REGISTRATION` at all: keep (`implied_no_date`).
8. Otherwise keep.

`Cleanup::run()`:

- fetches every page of contacts before acting, since deleting while paging by offset would skip contacts
- writes the opt-out before the delete, so a failed delete still protects the person
- stops without deleting anything when it would delete more than 20% of our contacts (with a floor of 10), unless run with `--force`
- holds a lock, and records the last good run in state (`picc_brevo.cleanup_last_run`)

Consent is read from Brevo, not Drupal, so an address left behind by an account email change still expires.

How a hard bounce shows on a contact record isn't verified yet. Check after the first real send.

## Test mode

Dev, local and prod share one Brevo account. So the module defaults to `mode: test`, including in the exported config. In test mode:

- every list key maps to the test list (`test_list_id`, list 5)
- only emails on the `test_emails` allowlist are sent. A line is an exact address, or `@domain` for a whole domain.
- anything else returns `ContactSync::SKIPPED_TEST` without calling Brevo, and the webform submission is kept
- the cleanup only touches allowlisted contacts, and judges them by the test list

Only prod goes live, in its `settings.local.php`:

```php
$config['picc_brevo.settings']['mode'] = 'live';
```

A site missing that line stays in test mode and syncs nothing real. The settings page shows the mode, read with overrides.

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

Brevo keys expire after 90 days without use, and can also have a fixed expiry. When Brevo rejects the key (401), `ContactSync` logs an error and records the time in state (`picc_brevo.auth_failed`). The status report then shows an error under "PICC mailing lists (Brevo)" until a call succeeds again.

The test allowlist (`picc_brevo.settings:test_emails`) is set on the settings page only, never in `settings.local.php` (decided December 14, 2026). An override there silently beat the settings page, and signups were skipped. It's in config_ignore, so it never reaches this public repo, and a config import leaves it alone. Pulling the database from prod replaces it with prod's (empty) value, so enter it again after a database refresh. Never write a real email address, or the address anyone signs in to a service with, in this repo's code, config or docs.

The settings page disables any field a settings file overrides, shows the value this site actually uses, and doesn't save it. That's expected for `enabled`, which is set in `settings.local.php`.

## Pieces

| File | What it does |
|---|---|
| `src/ContactSync.php` | Every call to Brevo. `addWithExpressConsent()`, `addWithImpliedConsent()`, `removeIfImplied()`, `fetchAllContacts()`, `deleteContact()`, `ensureAttributes()`. Also test mode (`isLive()`, `mayTouch()`, `listIds()`) and the rejected-key tracking. |
| `src/Suppression.php` | The opt-out record: `isSuppressed()`, `add()`, `remove()`, email normalizing and hashing. |
| `src/Cleanup.php` | The daily cleanup. `decide()` and `run()`. |
| `src/Backfill.php` | The one-time backfill of registrants and newsletter signups. |
| `src/NewsletterChoice.php` | Each account's answer to the checkout box (user data: accepted, declined, or none). |
| `src/Plugin/Commerce/CheckoutPane/NewsletterOptIn.php` | The checkout box, on the order information step, never review: on review, the Stripe payment form stops the form submit, so the answer would never be saved. Unticked by default. The review page shows the answer with an Edit link. Saves the answer and the exact wording on the order. Hidden for people who already ticked it and haven't left since. |
| `src/EventSubscriber/OrderPlacedSubscriber.php` | On order placed: records the answer on the account, queues a ticked box. An unticked box never overrides an earlier yes. |
| `src/Plugin/WebformHandler/BrevoContactHandler.php` | Webform handler "Send contact to Brevo". |
| `src/Plugin/QueueWorker/WebformSignupWorker.php` | Queue `picc_brevo_webform`: retries failed pushes, deletes submissions Brevo now holds. |
| `src/Plugin/QueueWorker/CheckoutOptInWorker.php` | Queue `picc_brevo_checkout`: sends ticked checkout boxes. |
| `src/Plugin/QueueWorker/AccountRemovalWorker.php` | Queue `picc_brevo_account`: removes deleted accounts whose only consent was implied. |
| `src/Hook/PiccBrevoHooks.php` | Status report entry. Queues a removal when an account is deleted or cancelled. |
| `src/Form/SettingsForm.php` | `/admin/config/services/brevo/picc`: switch, list IDs, test list and allowlist. Flags fields a settings file overrides. |
| `src/Drush/Commands/PiccBrevoCommands.php` | The drush commands, below. |
| `picc_brevo.install` | The `picc_brevo_suppression` table. |

The checkout box's French wording is in `picc_registration/translations/fr.po`, with the rest of the site's custom strings.

### Webform handler

Used on 2 forms:

- **newsletter_signup:** consent element `consent`, interests from `interests`, language from `preferred_language`, source `newsletter_form`, deletes the submission once Brevo has it.
- **volunteer:** consent element `newsletter_opt_in` (optional box), fixed interest `volunteering`, source `volunteer_form`. Keeps the submission, since the volunteer form has its own 3-year retention.

The push happens in `postSave()`. On failure the contact goes on the queue and is retried. When the queue sees an outage it suspends until the next run. Deletion always waits for the queue because the confirmation page still needs the submission.

An edited submission only counts when the consent box was just ticked. A box left ticked from last time isn't new consent and could re-add someone who unsubscribed since. A draft being completed counts as new. `preSave()` loads the saved submission to tell.

The consent element's label is saved in Brevo as `CONSENT_TEXT`, in the language of the request, with tokens replaced (such as `[site:contact-mail]`) and HTML tags stripped (`BrevoContactHandler::buildContact()`).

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

Interests: Drupal keeps the webform keys (camps, volunteering, fundraising_events, club_news). Brevo stores readable values, because a multiple-choice attribute has no separate label and Brevo's preferences form shows the value as the checkbox text. `ContactSync::INTEREST_OPTIONS` maps key to value. `toBrevoInterests()` and `interestKeysFromBrevo()` convert both ways, and reading back also accepts old key values. An unknown key is dropped with a warning.

To add an interest, add it to the newsletter webform and to `INTEREST_OPTIONS`, then run `drush picc-brevo:attributes --recreate=INTERESTS`. The check compares options as well as type. Recreating wipes interests on every contact, and the preferences forms in Brevo need the field added back. So add interests rarely, and never edit the options in the Brevo UI.

The SDK's models fail on real data: `getAttributes()` rejects the multiple-choice type (brevo-php 2.0.14). So `ContactSync::apiGet()` reads the attribute list and the contact list with plain requests through Drupal's HTTP client.

### Drush

- `drush picc-brevo:attributes` creates any missing attributes and reports any that don't match. Once per Brevo account. `--recreate=NAME` deletes and recreates one, which wipes that value on every contact.
- `drush picc-brevo:lists` lists Brevo lists and their IDs.
- `drush picc-brevo:test-contact you@example.com` adds one test contact, on the Newsletter and Promotions lists by default. `--lists=newsletter` picks the lists (comma-separated keys). In test mode the address must be on the allowlist.
- `drush picc-brevo:cleanup` runs the daily cleanup. `--dry-run` only counts. `--force` goes past the safety limit.
- `drush picc-brevo:backfill` counts what the backfill would do. It skips blocked accounts, accounts with no email, and people who answered the checkout box either way. `--execute` sends. `--new-wording-from=YYYY-MM-DD` is when the "news, updates and offers" wording went live. Signups before it, or all of them without the option, are saved with the old wording (`Backfill::OLD_CONSENT_TEXT`), since that's what they agreed to. They go on both lists anyway: the club judged that people who want the newsletter want offers too, and they can unsubscribe (decided December 14, 2026).

All of them print counts, never email addresses.

## Brevo account

- One shared account for all sites. Login details are kept privately, never in this repo (it's public). Free plan for now.
- Lists: Newsletter 3, Promotions 4, Test 5 (development only). There are no other lists.
- petriecanoe.ca is authenticated. communications@ is the sender.
- Campaign footers have 2 links: "Update your preferences" (Brevo's profile update form, with a multi-list field and the interests) and "Unsubscribe" (Brevo's unsubscribe form, which blocklists the contact everywhere). A preferences change only takes the contact off a list. It shows in `listUnsubscribed` and doesn't set `emailBlacklisted`. The cleanup handles both.

## Tests

Unit tests cover the cleanup decision. Kernel tests run against a mocked Brevo contacts API. Run them inside ddev with a throwaway SQLite database. Never point `SIMPLETEST_DB` at the site's database.

```
ddev exec "SIMPLETEST_DB=sqlite://localhost//tmp/picc-brevo-test.sqlite SIMPLETEST_BASE_URL=http://localhost vendor/bin/phpunit -c html/core html/modules/custom/picc_brevo/tests"
```

The one deprecation notice comes from the contrib brevo module (`brevo_requirements`), not this module.

The mocks can't catch a wrong SDK call. When you change a Brevo call, also try it in test mode against the real account with an allowlisted address.

## Scenarios

What happens when one person reaches us several ways.

| What the person does | Result |
|---|---|
| Newsletter form, box ticked | Added to both lists with express consent. Submission deleted by the queue. |
| Volunteer form, newsletter box not ticked | Nothing sent to Brevo. |
| Volunteer form, box ticked | Added with the Volunteering interest. Submission kept. |
| Volunteer form edited, box left ticked | Nothing sent. Not new consent. |
| Volunteer form edited, box ticked for the first time | Sent. |
| Volunteer form edited, box unticked | Nothing happens. Leaving is done with the unsubscribe link (decided December 14, 2026). |
| Volunteer form saved as a draft, submitted later | Sent when submitted. |
| Signs up twice with different interests | One contact. Interests merge. Latest consent details win. |
| Ticks the checkout box | Express consent, both lists. Clears any earlier opt-out. |
| Unticks the checkout box | Not added. The account remembers, so the backfill skips them. |
| Ticked it on one order, unticked on a later one | Stays subscribed. An unticked box never removes anyone. |
| Registered before the checkout box existed | Added by the backfill on implied consent, signups first. On an existing contact, the backfill only moves `LAST_REGISTRATION` forward. It never changes lists or downgrades express consent. |
| Registers, then signs up on a form | Express consent replaces implied. Never expires. |
| Left everything, signs up again after the daily cleanup | The cleanup removed the contact and recorded the opt-out. The signup is new consent: opt-out cleared, added to both lists. |
| Left everything, signs up again before the daily cleanup | Brevo still has them blocklisted. The signup is held and retried every hour for up to 3 days, until the cleanup removes the old contact. After 3 days the worker gives up, logs a warning and keeps the submission. |
| Left everything, registered before the box existed | The backfill skips them: an opt-out beats implied consent. |
| 2 years since last registration, no express consent | The cleanup deletes them. Expiry isn't an opt-out, so they can come back. |
| Changes their account email | The old address expires on its own 2-year clock, because the cleanup reads consent from Brevo. |
| Deletes or cancels their account | Implied consent only: deleted from Brevo. Express consent: kept, because they asked for it separately. The site cancels by blocking, so cancelling counts too. An admin just blocking an account, for spam say, changes nothing (decided December 14, 2026). |

