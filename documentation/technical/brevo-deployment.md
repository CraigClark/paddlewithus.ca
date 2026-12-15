# Mailing lists (Brevo): deployment

How to turn on the Brevo integration (`picc_brevo`) on a site. The how and why are in `html/modules/custom/picc_brevo/README.md`. The rules for the people who send email are in `documentation/user/communications.md`.

## 1. Deploy the code

The usual deploy: `composer install`, `drush updb`, `drush cim`, `drush cr`. This enables `brevo` and `picc_brevo`, adds the checkout newsletter box, and imports its French wording.

Sending is off after the deploy. Nothing goes to Brevo until step 3, which comes after the crontab.

### If `drush updb` fails on `state_transition_form`

Drupal core 11.5's `text_post_update_update_form_display_dependencies` stops with "The state_transition_form plugin does not exist". The order edit form's config pointed the order status field at a widget that doesn't exist. The fixed config is in the repo, but `updb` runs before `cim`, so the database still has the old setting. Remove it, then carry on:

```
drush php:eval '\Drupal::entityTypeManager()->getStorage("entity_form_display")->load("commerce_order.default.default")->removeComponent("state")->save();'
drush updb -y
drush cim -y
drush cr
```

Cancelling an order still works. The cancel button is on the order page, which uses other config. Prod needed this on December 15, 2026. Any site still on core 11.4 will too.

## 2. Crontab

The Brevo jobs run from the server's crontab with drush, not from Drupal's cron. Drupal's cron (automated_cron) runs on page loads, on every site, at no fixed time. The Brevo jobs need a schedule you can rely on.

Set this up before you turn sending on in step 3. Without it, nothing drains the queues: newsletter submissions are never deleted, checkout opt-ins never reach Brevo, and failed pushes never retry.

### Find the paths

Cron runs with a bare-bones setup, so use full paths. In a terminal on the server, from the project root (the folder with `vendor/`):

```
pwd
which php
```

Use the PHP path with `vendor/bin/drush.php`. Don't use `vendor/bin/drush` with PHP: it's a shell script, so PHP prints it instead of running it.

Test before you schedule anything:

```
cd /path/to/project && /path/to/php vendor/bin/drush.php picc-brevo:cleanup --dry-run
```

While sending is off it says "Sending to Brevo is off on this site." That means the paths work.

### The jobs

On cPanel, add them under **Advanced > Cron Jobs**. Fill in the Minute, Hour, Day, Month and Weekday boxes, and paste the command. On a server without cPanel, add the same lines to the web user's crontab. Replace `/path/to/project` and `/path/to/php` with what you found.

Every 15 minutes (Minute `*/15`, the rest `*`):

```
cd /path/to/project && /path/to/php vendor/bin/drush.php queue:run picc_brevo_webform --time-limit=120 >/dev/null 2>&1; /path/to/php vendor/bin/drush.php queue:run picc_brevo_checkout --time-limit=120 >/dev/null 2>&1; /path/to/php vendor/bin/drush.php queue:run picc_brevo_account --time-limit=120 >/dev/null 2>&1
```

Daily at 3:30 am (Minute `30`, Hour `3`, the rest `*`):

```
cd /path/to/project && /path/to/php vendor/bin/drush.php picc-brevo:cleanup >/dev/null 2>&1
```

The server clock may not be on Ottawa time. That's fine: the cleanup only needs to run once a day.

`>/dev/null 2>&1` stops cPanel emailing you every 15 minutes. Errors go to Drupal's log (channel `picc_brevo`), not the cron output.

Keep Drupal's own cron running as it is. Other modules still need it.

In a terminal, plain `vendor/bin/drush` works as usual. Only cron needs the full PHP path and `drush.php`.

The status report (**Reports > Status report**, "PICC mailing lists (Brevo)") warns when:

- the cleanup hasn't run in 36 hours, so a missing or broken cron job shows up
- Brevo rejected the API key

"The daily Brevo cleanup has never run" is normal until the first 3:30 run.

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

Use the day after the deploy as the date. Anyone who signed up on deploy day before the deploy saw the old wording, so treating that whole day as old is the safe side.

Registrants who never answered the checkout box are added on implied consent, which lasts 2 years from their last registration or gift card purchase. People who unticked the box are skipped. Newsletter signups are deleted from webform results once Brevo has them.

The backfill prints counts only, never email addresses. It's safe to run again.

## 6. Check

- `drush picc-brevo:cleanup --dry-run` shows counts and changes nothing.
- The status report line shows "Live" on prod.
- Brevo: the Newsletter and Promotions lists have contacts.

## Rolling back

Set `enabled` to FALSE in `settings.local.php` and comment out the crontab lines. Signups stay in webform results and nothing reaches Brevo. Contacts already in Brevo stay there.

## Prod status

Live since December 15, 2026. The backfill added about 231 contacts: 197 registrants and 34 newsletter signups, with 16 more updated.
