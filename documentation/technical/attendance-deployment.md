# Attendance feature: deployment

## Prerequisites

- `picc_registration` must already be installed. `picc_attendance` declares it as a dependency because it relies on the shared participant / order-item / variation data model.
- `picc_ext` must be enabled. `picc_attendance.info.yml` doesn't list it, but `views.view.picc_attendance.yml` declares it as a module dependency, so `drush cim` won't import that view without it.
- `config_split` and `config_ignore` workflows already in use. The attendance feature adds config only to the main `config/sync/` folder. No dev or prod splits needed.

## First-time install

**Order matters.** The roles and views in `config/sync` declare `picc_attendance` as a module dependency. `drush cim` will refuse to import them until the module is enabled. If you run `cim` first you will get:

```
Configuration user.role.coach depends on the PICC Attendance module that will not be installed after import.
```

Do the steps in this order:

1. Pull the code containing `html/modules/custom/picc_attendance/` and all `config/sync/` changes.
2. **Enable the module first.** This creates the `picc_attendance` and `picc_attendance_revision` tables:
   ```
   ddev drush en picc_attendance -y
   ```
3. **Then import configuration**: the product field, views, French view translations, role permission updates, module settings:
   ```
   ddev drush cim -y
   ```
4. Run any pending updates and clear cache:
   ```
   ddev drush updb -y
   ddev drush cr
   ```
5. Verify:
   ```
   ddev drush eval 'print (int) Drupal::database()->schema()->tableExists("picc_attendance");'  # returns 1
   ddev drush eval 'print (int) Drupal::database()->schema()->tableExists("picc_attendance_revision");'  # returns 1
   ```

### If install crashes mid-way

If `drush en picc_attendance` WSODs (the module is in `core.extension` but the tables didn't get created), clean up before retrying:

```
ddev drush pmu picc_attendance -y    # harmless error if never fully enabled
ddev drush cr
```

Then fix the underlying error and re-run the install sequence from step 2.

## Subsequent deploys

Standard flow:

```
ddev drush cim -y
ddev drush updb -y
ddev drush cr
```

If you add translatable strings in code:

1. Add `msgid`/`msgstr` to `html/modules/custom/picc_attendance/translations/fr.po`.
2. Add a new update hook in `picc_attendance.install`. The last one is `picc_attendance_update_10001()`, so the next is `10002`:
   ```php
   function picc_attendance_update_10002() {
     _picc_attendance_import_translations();
     return 'Re-imported translations from picc_attendance/translations/*.po.';
   }
   ```
3. Run `ddev drush updb -y`.

French strings for the 2 views (labels, filter names, the legend) don't live in `fr.po`. They're config translations in `config/sync/language/fr/views.view.picc_attendance.yml` and `config/sync/language/fr/views.view.picc_attendance_history.yml`, and `drush cim` imports them.

## Enabling attendance on a program

1. Edit the Commerce product (admin/commerce/products).
2. Tick the top-level **Track attendance** checkbox. It's not inside the "About this activity" fieldset.
3. Save.
4. The product's active sessions will now appear on `/participants/attendance` for coaches.

No changes needed for existing sessions. The flag is product-scope, not variation-scope. Turning it on immediately applies to all current and future session variations.

## Retention

- Default retention: **3 years** (1095 days).
- Configurable at `/admin/config/picc/attendance`. Min 30, max 3650 days.
- Purge runs once per 24h via cron (first cron tick after 23h have elapsed). Each run deletes up to 500 records. A "Run purge now" button on the settings form bypasses the gate.
- Every run logs `picc_attendance purge: deleted N rows older than YYYY-MM-DD (retention D days)` to watchdog on the `picc_attendance` channel. Monitor this if you need to confirm the purge is running.

## Data volume

At projected peak (150 participants × about 78 days × 3 years, about 35k rows) the tables are small for MySQL or MariaDB. Indexes on the `picc_attendance` table:

- `picc_attendance__order_item_date`: unique on `(order_item, date)`. Enforces one row per registration per day and speeds the coach-view lookup.
- `picc_attendance__date`: on `date`. Drives the purge query and the admin history date filters.

Revisions live in a separate table (`picc_attendance_revision`), so entity queries aren't affected by revision volume.

## Disabling (if needed)

```
ddev drush pmu picc_attendance -y
```

Uninstall is destructive. It drops both `picc_attendance` and `picc_attendance_revision` tables and loses all historical attendance data. Export the admin history CSV first if you need to preserve records.

The product field `field_track_attendance` is unrelated to the module and will remain until removed manually.

## Troubleshooting

**Attendance buttons don't appear on coach view**
- Product must have `field_track_attendance = 1`.
- Session variation's `field_date_range` must cover today.
- Order must be in `completed` state. The access checker also accepts `fulfillment`, but the coach view only lists `completed` orders.
- User must have `record picc attendance` permission.

**Coach can't check in: 403**
- Window rule: check session date range covers today in site timezone.
- Only users with `view picc attendance history` (commerce_manager) or `administer picc attendance` (admin) skip the window. Eligibility (product flag, order state) still applies to them.

**Purge doesn't run**
- Check `ddev drush sget picc_attendance.last_purge_ts`. It should be within the last 24h.
- Force with "Run purge now" button at `/admin/config/picc/attendance`.
- Check watchdog: `ddev drush ws --type=picc_attendance`.

**Duplicate writes**
- Per-`(order_item, date)` lock with 15s timeout and one retry after a 10s wait. If the second try fails, `AttendanceRecorder::withLock()` throws a `RuntimeException`. The check-in, check-out and reset forms don't catch it, so the coach gets Drupal's generic error page, not a form error. Rare in practice: it means 2 coaches hit the same participant within 15s.
- A duplicate check-in or check-out on an already-set slot doesn't write. The recorder logs it at info level and returns the existing record.

## Related modules

- `picc_registration`: parent registration flow, source of `field_participant` and order item types.
- `picc_ext`: not in `picc_attendance.info.yml`, but `views.view.picc_attendance.yml` depends on it. Its `ParticipantStatusIcons` Views field plugin (`participant_status_icons`) is reused on the coach attendance view. Keep `picc_ext` enabled, or `drush cim` fails on that view.
