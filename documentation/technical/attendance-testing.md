# Attendance feature: manual test scenarios

These scenarios should all pass after any change to attendance code or config. Automated tests are in `html/modules/custom/picc_attendance/tests/src/`. `Unit/CoachViewsLanguageConfigTest.php` checks that the coach attendance view and the participant roster show sessions with no French translation on `/fr`, once each.

Run through them before merging.

## Setup

1. Log in as an admin.
2. Pick (or create) an activity product running today. Edit it, toggle **Track attendance** on, save.
3. Make sure at least one session variation has `field_date_range` covering today.
4. Register a few participants through the normal flow so there are completed orders on that session.

## 1. Coach sees today's roster

- Log in as a user with the `coach` role (only).
- Navigate to `/participants/attendance`.
- Expected: rows for every registered participant on products with `track_attendance = 1` whose session date range covers today.
- Each row shows participant name, status icons (swim, medical, photo), and an Attendance action cell with a **Check in** button.
- Switch to French (`/fr/participants/attendance`). Expected: the same rows, once each, including sessions with no French translation. Programs with a French name show it.

## 2. Menu link and page access by role

- As a coach, then as a commerce_manager: the main menu shows **Attendance** under the registration menu item.
- Log in as a user without the `coach` or `commerce_manager` role.
- Expected: no **Attendance** link in the main menu. Visiting `/participants/attendance` directly returns 403.

## 3. Products without the flag are hidden

- Edit a different product, toggle **Track attendance** off.
- Refresh `/participants/attendance`.
- Expected: that product's participants no longer appear.

## 4. Inactive sessions are hidden

- Edit a session variation and set `field_date_range` entirely in the past.
- Refresh.
- Expected: rows for that variation disappear. No over- or under-inclusion.

## 5. Swim test registrations never appear

- Expected: swim test rows never show up on the attendance view (bundle filter `activity_registration`).

## 6. Check in a participant

- Click **Check in** on any row.
- Expected modal: title `Check in <Jane Smith>`, optional note field, blue **Check in** submit.
- Add a note: "Arrived on time." Submit.
- Expected: modal closes, page reloads, row now shows the note, an `In HH:MM` badge, a `Check out` button and a `Reset check-in` link.

## 7. Check out a participant with authorised contacts

- On a checked-in row, click **Check out**.
- Expected modal: radio list of eligible emergency contacts (those with a non-empty name and `pickup = 1`). Only contact 1 defaults to `pickup = 1`. Contacts 2 and 3 default to 0, so they appear only if the parent ticked pickup.
- After the contacts: a **Self checkout (<name>)** radio and an **Other (enter name)** radio.
- Select one contact. Submit.
- Expected: row shows `Out HH:MM` badge (neutral) and a `Reset check-out` link.
- Database: `check_out_pickup_name` = selected contact name, `check_out_pickup_source` = `contact_1`, `contact_2` or `contact_3`.

## 8. Self checkout

- Check out another checked-in participant. Select **Self checkout**.
- Expected: no name field and no warning. The note stays optional.
- Submit.
- Database: `check_out_pickup_source` = `self`, `check_out_pickup_name` = the participant's name.

## 9. Check out using "Other"

- Check out a different participant. Select **Other**.
- Expected: the name field appears and is required. A warning alert appears saying an unlisted person is picking up and the record is flagged for manager review. The note becomes required.
- Submit with both empty. Expected validation errors: "Please enter the name of the person picking up." and "Please add a note explaining the pickup since "Other" was selected."
- Enter "Grandma" but no note. Submit. Expected: only the note error.
- Add a note. Submit.
- Database: `check_out_pickup_name` = `Grandma`, `check_out_pickup_source` = `freetext`, `check_out_note` set.

## 10. Check out with zero authorised contacts

- Temporarily edit a participant's profile and clear all 3 `field_emercency_contact_N_name` fields (or set all `pickup` flags to 0).
- Start a check-out for that participant.
- Expected: a warning: "No authorised emergency contacts are on file for <name>. Select self checkout or enter the name of the person picking up manually. This will be flagged in the record." The text is in `AttendanceCheckOutForm::buildForm()`.
- Expected: radios with only **Self checkout** and **Other (enter name)**.
- Select **Other**, enter a name and a note. Submit.
- Database: `check_out_pickup_source` = `freetext`.
- **Restore** the emergency contact data before moving on.

## 11. Check out without prior check-in

The warning only shows when today's record already exists and has no check-in.

- On a row with no record today, click **Check out** directly.
- Expected: no warning in the modal. Submit.
- Expected: row shows `Out HH:MM (no check-in)` badge (warning-coloured). Database: `checkout_without_checkin = 1`.
- To see the warning: on another row, check in, reset check-in, then click **Check out**.
- Expected: a warning banner in the modal: "This participant was not checked in today. The check-out will be flagged as "without check-in"."
- Submit. Expected: same badge and `checkout_without_checkin = 1`.

## 12. Reset check-in

- On a checked-in-only row, click **Reset check-in**.
- Expected modal: short caution, required reason textarea and **Reset** submit.
- Submit without reason. Expected: validation error.
- Enter "Clicked the wrong participant." Submit.
- Expected: row returns to showing the **Check in** button.
- There's no revision UI. Check the revisions with SQL:
  ```
  ddev drush sqlq "select revision_id, revision_log_message, check_in_at from picc_attendance_revision where id = ID_HERE order by revision_id"
  ```
- Expected: a `Check-in by ...` revision with `check_in_at` set, then a `Reset check_in by ...` revision with `check_in_at` null.

## 13. Reset check-out

- On a checked-out row, click **Reset check-out**.
- Submit with a reason.
- Expected: row reverts to showing the **Check out** button (if still checked in) or a pristine check-in state (if both were cleared).

## 14. Reset check-in after check-out is recorded

- Full flow: check in, then check out.
- Expected: the row offers only **Reset check-out**. **Reset check-in** is hidden.
- As the coach, visit `/attendance/reset/<id>/check_in` for that record. Expected: 403 ("Reset check-out first.").
- Log in as a commerce_manager. Visit `/attendance/reset/<id>/check_in` for that record.
- Expected: the reset form loads. Submit with a reason.
- Expected: row now shows `Out HH:MM (no check-in)`. Database: `checkout_without_checkin = 1`.
- Revisions in `picc_attendance_revision` still show the original check-in.

## 15. Concurrent coaches

- Open `/participants/attendance` in 2 browsers as 2 different coaches.
- Have both attempt to check in the same participant at the same time.
- Expected: one succeeds. The other either succeeds (no-op on duplicate) or waits briefly. No double rows: the unique index enforces one row per (order_item, date).

## 16. Window enforcement (coach out-of-window)

- Log in as a coach. Copy a check-in URL like `/attendance/check-in/<oi_id>` for a session that is NOT running today.
- Visit directly.
- Expected: 403.

## 17. Window bypass (manager out-of-window)

- Log in as a user with `commerce_manager` role.
- Visit the same out-of-window URL.
- Expected: form loads. Submit works.
- Database: the new record's `date` is today, not a session day. Check-in and check-out can't backfill a past day.

## 18. Coach can't reset a past day

- Find a record dated before today with `check_in_at` set:
  ```
  ddev drush sqlq "select id, date from picc_attendance where date < curdate() and check_in_at is not null limit 1"
  ```
- Log in as a coach. Visit `/attendance/reset/<id>/check_in`.
- Expected: 403. The slot has a value, so the 403 comes from the date rule.
- As a commerce_manager, visit the same URL. Expected: the form loads.

## 19. Coach can't open admin record pages

- Log in as a coach. Visit `/admin/people/attendance/<id>` for any record.
- Expected: 403. Viewing a record needs `administer picc attendance` or `view picc attendance history`.
- Visit `/admin/people/attendance/<id>/edit`. Expected: 403. Only `administer picc attendance` grants update.
- As a commerce_manager, the record page loads and the edit URL gives 403.
- As an admin, both URLs load.

## 20. Coach view filters

- Open `/participants/attendance` with multiple programs running today.
- Program dropdown should list active programs. Select one. The list narrows.
- Name field: type a first name, then a last name, then "first last". The filter matches the full name, so each narrows the list. Each word must match the start of a name part: "ane" won't find Jane.
- Reset clears both.

## 21. Admin history view

- Log in as commerce_manager. Visit `/admin/people/attendance/history`.
- Expected: table of all attendance records, sorted by date DESC. A legend sits above the table.
- Filter by From date and To date. The list narrows.
- Filter by program. The list narrows.
- Name: type the start of a participant's first or last name, or both. Only that participant's rows remain.
- Tick "Show checkouts without check-in". Only rows with `checkout_without_checkin = 1` remain.
- Tick "Show only unlisted-person pickups". Only rows with `check_out_pickup_source = freetext` remain. A Self checkout row from scenario 8 doesn't appear.
- Tick "Show check-ins without check-out". Only rows with a check-in and no check-out remain.
- Row highlighting: a row with no check-in and no check-out has the class `attendance-row--no-show`. A row with only 1 of the 2 has `attendance-row--incomplete`. A complete row has neither.
- Pagination works at 50 per page.

## 22. CSV export

- Apply a filter on the history page, for example a program. Click the CSV export link that views_data_export attaches to the page (`/admin/people/attendance/history/export.csv`, with the page's query string).
- Expected: a file named `YYYY-MM-DD-picc-attendance.csv` downloads and contains only the rows the page shows for that filter, without the 50-row page limit.
- Columns: Date, Program, Participant, Check-in, Checked in by, Check-out, Checked out by, Picked up by, Pickup source, Without check-in, Check-in note, Check-out note.
- Timestamps render as `Y-m-d H:i`.

## 23. Retention purge

```
ddev drush sset picc_attendance.last_purge_ts 0
ddev drush eval '
  $storage = \Drupal::entityTypeManager()->getStorage("picc_attendance");
  $old = $storage->create([
    "order_item" => 1, "participant" => 1, "product" => 1,
    "date" => date("Y-m-d", strtotime("-4 years")),
  ]);
  $old->save();
  print "Seeded old row id: " . $old->id() . "\n";
'
ddev drush cron
ddev drush ws --type=picc_attendance --count=3
```

- Expected watchdog entry: `picc_attendance purge: deleted 1 rows older than YYYY-MM-DD (retention 1095 days).`
- Row no longer exists.

## 24. Manual purge now

- Visit `/admin/config/picc/attendance` as admin.
- Click **Run purge now**.
- Expected: status message `Purge complete. N record(s) deleted.`

## Diagnostics

```
# Inspect today's attendance for a given order item
ddev drush eval '
  $today = (new DateTimeImmutable())->format("Y-m-d");
  $ids = \Drupal::entityTypeManager()->getStorage("picc_attendance")->getQuery()
    ->accessCheck(FALSE)
    ->condition("order_item", OI_ID_HERE)
    ->condition("date", $today)
    ->execute();
  print_r($ids);
'

# Dump an attendance entity
ddev drush eval 'print_r(\Drupal::entityTypeManager()->getStorage("picc_attendance")->load(ID_HERE)->toArray());'

# List revisions of an attendance entity
ddev drush sqlq "select revision_id, revision_created, revision_user, revision_log_message from picc_attendance_revision where id = ID_HERE order by revision_id"

# Count attendance records
ddev drush eval 'print \Drupal::entityTypeManager()->getStorage("picc_attendance")->getQuery()->accessCheck(FALSE)->count()->execute();'

# Last purge timestamp
ddev drush sget picc_attendance.last_purge_ts
```
