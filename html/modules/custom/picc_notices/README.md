# PICC notices

Emails families about their programs, from the website:

- **Welcome emails.** Each program can send a welcome email a set number of days before each session starts.
- **Messages.** A notice sender writes a message and picks the sessions, or the days. Every family with a child in those sessions gets 1 email.

Both are admin email, so they go to families who unsubscribed from the newsletter. They must never contain a promotion (CASL). Emergencies (heat, smoke, same-day cancellations) don't go through here. Notices go out slowly, under an hourly and a daily limit, and urgent mail needs Brevo.

## Who can do what

| Permission | Role | What it allows |
|---|---|---|
| Send program notices | Notice sender (`notice_sender`), Content editor (`content_editor`), Coach manager (`coach_manager`) | The **Notices** menu item: write messages, see the history, stop a message, edit welcome emails |
| Administer notice sending | Administrators only | **Configuration > PICC > Notice sending**: pause, sending limits, how long records are kept |

Plain coaches don't get the permission. Content editors and coach managers can send already. Give the Notice sender role to anyone else who should email families, such as the head coach.

## Pages

| Path | What it is |
|---|---|
| `/participants/notices` | Message history, with sent, waiting and failed counts. Shows how many emails are waiting. |
| `/participants/notices/new` | The `program_notice` webform: write a message |
| `/participants/notices/message/{sid}` | One message and how its sending is going, with a button to stop it |
| `/participants/notices/welcome` | Programs with a session coming up, and whether their welcome email is on |
| `/participants/notices/welcome/{product}` | The program's welcome email fields. `/fr/...` edits the French text. |
| `/admin/config/picc/notices` | Settings. The menu link sits under **Configuration > PICC**, which picc_attendance provides. Without picc_attendance the page still works, but the link has no parent. |

## How it's built, and why

We used Drupal's own tools where they fit:

- **Messages are webform submissions** (`webform.webform.program_notice`). Webform gives the form, the preview step, storage, the results list, deleting after 2 years (`purge: all`, `purge_days: 730`) and per-permission access. The `picc_program_notice` handler (`ProgramNoticeHandler`) does the rest:
  - It checks that sessions match.
  - On the preview page it shows the family count, the delivery estimate, and a Brevo warning when delivery takes over an hour.
  - It queues 1 email per family.
  - The "Send only a test to me" box sends to the writer with made-up names and queues nothing.
- **The session list** is a views entity reference display (`views.view.picc_notice_sessions`, display `er_sessions`). It lists published paddling sessions and swim test slots that ended no more than 30 days ago. Sessions from any program can be picked together.
- **Welcome text is fields on the program**:
  - `field_welcome_enabled` and `field_welcome_days` are shared by both languages.
  - `field_welcome_subject` and `field_welcome_body` are translatable.
  - They're edited on the `welcome` form mode (`core.entity_form_display.commerce_product.activity.welcome`) through `WelcomeForm`, a plain `ContentEntityForm`. Notice senders can edit them without being able to edit the rest of the program. The fields are hidden on the default product form and display.
- **Sending uses symfony_mailer**, the same as the gift card emails. The tag is `picc_notices.notice`. Reply-to is the club contact email (`[site:contact-mail]`).

These parts are custom, because nothing existing does the job:

- **`picc_notices_recipient` table.** One row per family per email: kind, message (submission ID) or session, account, status, note and time. No copy of the text. A unique key stops a family getting the same email twice. The status lets a waiting email be stopped. Drupal's queue API has neither of those.
- **`picc_notices_mail_log` table and the budget.** `hook_mailer_post_send()` records the time of every email the site sends, not just notices. The rows are kept a day, with no addresses. Notices only use what's left under the limits.
- **`drush picc-notices:send`**, run from the server crontab, so a visitor's page load never sends email.

### Who gets an email

`Audience::families()` uses the roster's rule: order items for the session whose order is `completed` or `fulfillment`. Draft, cancelled and refunded orders don't count. The family is the account that placed the order. Blocked accounts and accounts without an email are skipped. Children are named by first name.

Each email is checked again when it's sent. If the order was cancelled, the session started (welcome emails), the welcome email was turned off, or the message was deleted, the row is marked skipped with the reason.

### Welcome emails

On each `picc-notices:send` run and on Drupal cron, `Sender::queueWelcomes()` finds sessions of programs with the welcome email on. It looks for sessions that start after today and within the program's days, and queues each family once. That one rule covers a missed run and a late registrant. The text is read when the email is sent, so a fix to the text applies to emails still waiting.

### Language

A family gets French when their account's language is French and the French subject and message are both filled in. Otherwise they get English. Program details used in placeholders (location, schedule, what to bring) fall back to English when the French field is empty.

### Placeholders

`{children}`, `{program}`, `{session}`, `{start_date}`, `{end_date}`, `{location}`, `{schedule}`, `{what_to_bring}`, `{contact_email}`. Values are escaped. Program, session and dates come from the first of the family's sessions in the email.

### The sending limits

The site sends through Google Workspace. The account details are only in `settings.local.php`. Google counts a rolling 24 hours: its help page lists 2,000 emails per user on paid accounts and 500 on trials, and doesn't mention the nonprofit plan. We work with 2,000 a day in total for the whole club (decided January 1, 2027, not confirmed by Google). That total includes email people send from their own club accounts, which this module can't count. Going over can block all the site's email for up to 24 hours. Google publishes no hourly limit. The hourly settings are our own, to spread notices out.

Each run sends at most the smallest of these:

- `per_run` (default 10)
- `hourly_notice_cap` (default 40) minus notices sent in the last 60 minutes
- `hourly_ceiling` (default 80) minus all site email sent in the last 60 minutes
- `daily_ceiling` (default 1500) minus all site email sent in the last 24 hours. That leaves 500 of the 2,000 for receipts, password resets and people's club accounts. If Google turns out to allow only 500, lower it to 300.

**Pause notices** on the settings page stops sending and keeps the queue. Use it on registration day.

This module only holds notices back. It doesn't throttle receipts or waiver emails. Those still go out straight away. At 3 emails each, about 666 registrations in 24 hours use up 2,000 emails.

A run that dies halfway leaves rows in `sending`. After an hour they're marked failed and never sent again, because the email may have gone out.

### Retention

- Messages (webform submissions) are deleted after 730 days by webform's purge. Deleting a submission deletes its send records (`hook_webform_submission_delete()`).
- Welcome send records are deleted after `retention_days` (default 730) on cron.
- Mail log rows are deleted after a day.

## Deploying

1. `drush cim` enables the module and imports the fields, form mode, view, webform, role and settings. Webform makes the `/participants/notices/new` alias when the webform is saved.
2. Add the server crontab line, next to the Brevo ones:

   ```
   */15 * * * * cd /path/to/site && /usr/local/bin/php vendor/bin/drush.php picc-notices:send >/dev/null 2>&1
   ```

3. Give the Notice sender role to the people who should send.
4. Each program's welcome email starts off. Turn it on and write the text at **Notices > Welcome emails**.

## Drush

| Command | What it does |
|---|---|
| `picc-notices:send` | Queues new welcome emails, then sends what the limit allows. Every 15 minutes from crontab. |
| `picc-notices:welcome` | Queues welcome emails only |
| `picc-notices:status` | Waiting emails, the counts for the last hour and 24 hours, and the current budget |

## Tests

Unit tests cover language choice, placeholders, name lists, the budget and estimates. Kernel tests cover:

- who gets a welcome email: 2 children in 1 email, and cancelled, draft, blocked, later and started sessions left out
- no duplicates, and late registrants
- checks again at send time
- French with and without French text
- stuck and failed sends
- messages across programs and sessions, with 1 email per family
- the dates audience, including swim tests
- test sends, stopping and deleting
- the hourly and daily limits with other site mail, and the pause
- the mail log hook
- route access

```
ddev exec "SIMPLETEST_DB=sqlite://localhost//tmp/picc-notices-test.sqlite SIMPLETEST_BASE_URL=http://localhost vendor/bin/phpunit -c html/core html/modules/custom/picc_notices/tests"
```

The pages themselves were checked in a browser, not by an automated functional test. A BrowserTestBase test would need the whole commerce and webform setup of the site.
