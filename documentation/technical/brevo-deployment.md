# Mailing lists (Brevo): deployment

How to turn on the Brevo integration (`picc_brevo`) on a site. The how and why are in `html/modules/custom/picc_brevo/README.md`. The rules for the people who send email are in `documentation/user/communications.md`.

## 1. Deploy the code

The usual deploy: `composer install`, `drush updb`, `drush cim`, `drush cr`. This enables `brevo` and `picc_brevo`, adds the checkout newsletter box, and imports its French wording.

Sending is off after the deploy. Nothing goes to Brevo until step 3, which comes after the crontab.

## 2. Crontab

The Brevo jobs run from the server's crontab with drush, not from Drupal's cron. Drupal's cron (automated_cron) runs on page loads, on every site, at no fixed time. The Brevo jobs need a schedule you can rely on.

Set this up before you turn sending on in step 3. Without it, nothing drains the queues: newsletter submissions are never deleted, checkout opt-ins never reach Brevo, and failed pushes never retry.

Add these to the web user's crontab on each site where sending is on. Replace the path with the site's project root.

```
# Brevo: send queued signups, checkout opt-ins and account removals.
*/15 * * * * cd /path/to/project && vendor/bin/drush queue:run picc_brevo_webform --time-limit=120 >/dev/null 2>&1; vendor/bin/drush queue:run picc_brevo_checkout --time-limit=120 >/dev/null 2>&1; vendor/bin/drush queue:run picc_brevo_account --time-limit=120 >/dev/null 2>&1

# Brevo: daily cleanup of people who left, bounced or whose consent ran out.
30 3 * * * cd /path/to/project && vendor/bin/drush picc-brevo:cleanup >/dev/null 2>&1
```

Errors go to Drupal's log (channel `picc_brevo`), not the cron output.

Keep Drupal's own cron running as it is. Other modules still need it.

The status report (**Reports > Status report**, "PICC mailing lists (Brevo)") warns when:

- the cleanup hasn't run in 36 hours, so a missing or broken crontab shows up
- Brevo rejected the API key

## 3. settings.local.php

Each site has its own Brevo API key. Never put a key in the repo or the Brevo settings form.

Dev and local (test mode, the default):

```php
$config['brevo.settings']['api_key'] = '...';
$config['picc_brevo.settings']['enabled'] = TRUE;
```

Then add the test addresses on the settings page (**Configuration > Web services > PICC mailing lists**), not in this file. A line here would override the page without any sign of it. Pulling the database from prod wipes the list, so enter it again after a refresh.

Prod:

```php
$config['brevo.settings']['api_key'] = '...';
$config['picc_brevo.settings']['mode'] = 'live';
$config['picc_brevo.settings']['enabled'] = TRUE;
```

Set `enabled` here, not on the settings page. A config import would turn the settings page value back off. The settings page shows any field set in a settings file as disabled, with the value the site actually uses.

## 4. Brevo attributes

Once per Brevo account, not per site. Already done for the club's account.

```
drush picc-brevo:attributes
```

## 5. Backfill (prod, once)

Sends existing registrants and newsletter signups to Brevo. Count first:

```
drush picc-brevo:backfill
```

Check the counts, then run it for real. Pass the date the "news, updates and offers" wording went live on prod. Signups before it agreed to the old wording, "news and updates", and it's saved as their proof of consent. They go on both lists anyway, Newsletter and Promotions. They can unsubscribe from either.

```
drush picc-brevo:backfill --execute --new-wording-from=YYYY-MM-DD
```

Registrants who never answered the checkout box are added on implied consent, which lasts 2 years from their last registration or gift card purchase. People who unticked the box are skipped. Newsletter signups are deleted from webform results once Brevo has them.

The backfill prints counts only, never email addresses. It's safe to run again.

## 6. Check

- `drush picc-brevo:cleanup --dry-run` shows counts and changes nothing.
- The status report line shows "Live" on prod.
- Brevo: the Newsletter and Promotions lists have contacts.

## Rolling back

Set `enabled` to FALSE in `settings.local.php` and comment out the crontab lines. Signups stay in webform results and nothing reaches Brevo. Contacts already in Brevo stay there.
