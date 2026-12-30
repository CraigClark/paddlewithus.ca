# Attendance feature: technical architecture

## Overview

The attendance feature lives in a single custom module:

- **`picc_attendance`**: custom content entity, recorder, access and purger services, coach modal forms, Views field and filter plugins, Views date handler overrides, a small admin overview controller, admin settings form, translations.

Plus:

- Config in `config/sync/` (product field, views, role permissions, module settings).
- Reuses patterns established by `picc_registration` (lock-wrapped writes, `hook_views_query_alter` for dynamic conditions, state-gated cron, translations-on-install).

Attendance applies **only** to paddling programs: the `activity` product type with its `activity` variation type. Swim tests are not tracked here.

## Data model

### Product flag

`field_track_attendance` (boolean) on `commerce_product` bundle `activity`. Default `0`. When `1`, the product's sessions surface on the coach attendance view and attendance actions are available.

The admin edit form shows it as a top-level checkbox (`boolean_checkbox`, weight 5). It's not inside any field group, including "About this activity".

### Content entity: `picc_attendance`

Revisionable content entity, not translatable. Base table `picc_attendance`, revision table `picc_attendance_revision`. There's no `_field_data` table. One row per `(order_item, date)`, enforced by a composite unique index.

| Field | Type | Purpose |
|---|---|---|
| `order_item` | entity_reference to `commerce_order_item` (bundle `activity_registration`) | The registration being tracked. |
| `participant` | entity_reference to `profile` (bundle `participant`) | Denormalized from order item. Survives order item edits. |
| `product` | entity_reference to `commerce_product` | Denormalized from the variation. Survives order item deletion for audit continuity. |
| `date` | datetime (date-only) | Calendar day, site timezone. Partition key. Drives retention. |
| `check_in_at` | timestamp | Set at button press. Null until checked in. Rendered `Y-m-d H:i`. |
| `check_in_by` | entity_reference to user | Coach who recorded check-in. |
| `check_in_note` | string_long | Optional. |
| `check_out_at` | timestamp | Set at button press. Null until checked out. Rendered `Y-m-d H:i`. |
| `check_out_by` | entity_reference to user | Coach who recorded check-out. |
| `check_out_pickup_name` | string | Resolved name of the person who picked up. For `self`, the participant's name. |
| `check_out_pickup_source` | list_string | `contact_1`, `contact_2`, `contact_3`, `self` or `freetext`. Labels: Emergency contact 1 to 3, Self checkout, Other. |
| `check_out_note` | string_long | Optional, except required when the source is `freetext`. |
| `checkout_without_checkin` | boolean | 1 if at the moment of check-out, `check_in_at` was null. Reflects the final non-reset state. |
| `revision_*` | standard | Every write creates a revision with a `revision_log_message`. |

### Indexes

Defined in `AttendanceStorageSchema::getEntitySchema()` on the `picc_attendance` base table. Both fields are single-property, so the columns are `order_item` and `date` (no `_target_id` or `_value` suffix):

- **`picc_attendance__order_item_date`**: unique key on `(order_item, ['date', 20])`. Enforces one row per registration per day and speeds the coach-view lookup. `date` is varchar(20), and MySQL needs a prefix length on varchar columns in a composite key.
- **`picc_attendance__date`**: index on `['date', 20]`. Drives the 3-year retention purge and the history-view date filters.

Drupal also adds its own `picc_attendance_field__*` indexes on the reference columns (`order_item`, `participant`, `product`, `check_in_by`, `check_out_by`) and on `date`.

## Roles and permissions

Defined in `picc_attendance.permissions.yml`:

- **`record picc attendance`**: granted to coach and commerce_manager. Allows the check-in, check-out and reset forms. For coaches, check-in and check-out are limited to today within the session window, and reset to records dated today.
- **`view picc attendance history`**: granted to commerce_manager. Allows `/admin/people/attendance/history` (Views page) and the CSV export. It also skips the date window on the write forms. Eligibility still applies.
- **`administer picc attendance`**: granted to administrator (via `is_admin: true`). Allows `/admin/config/picc/attendance`, the admin list at `/admin/people/attendance`, the generic edit and delete forms, and manual purge. It also skips the date window, with the same eligibility rule.

## Access flow

Access is enforced in 2 separate layers.

1. **Coach forms.** The `/attendance/*` routes use `_custom_access` callbacks on `picc_attendance.access_checker` (`accessCheckInRoute`, `accessCheckOutRoute`, `accessResetRoute`). These call `AttendanceAccessChecker::canCheckIn()`, `canCheckOut()` and `canReset()` and return 403 for out-of-window direct URL visits. The `AttendanceAction` Views field plugin calls the same 3 methods to decide which buttons to render.
2. **Entity routes.** `AttendanceAccessControlHandler` gates the canonical, edit and delete routes under `/admin/people/attendance/{id}`. It checks permissions only and doesn't call the access checker:
   - `view`: `administer picc attendance` or `view picc attendance history`. A coach gets 403 on `/admin/people/attendance/{id}`, so past records (pickup names, notes) can't be read by changing the id.
   - `update`: `administer picc attendance` only. A coach gets 403 on `/admin/people/attendance/{id}/edit`. Coaches change records only through the check-in, check-out and reset forms, which don't depend on this grant.
   - `delete`: `administer picc attendance` only.
   - create: `administer picc attendance` or `record picc attendance`.

### Window rule (v1)

Let `today` = current date in site timezone. `start = field_date_range.value` and `end = field_date_range.end_value`.

Eligibility (`isOrderItemEligible()`) applies to everyone: order item bundle `activity_registration`, order state `completed` or `fulfillment`, product has `field_track_attendance = 1`.

| Action | Coach allowed when | Manager or admin allowed when |
|---|---|---|
| Check-in | Eligible and `start <= today <= end` | Eligible, any day |
| Check-out | Same as check-in | Eligible, any day |
| Reset | Record `date` = today and the slot has a value | The slot has a value, any day |

`canCheckOut()` returns the result of `canCheckIn()`. There's no hour-level gate. Attendance is keyed to the calendar day.

Check-in and check-out always write to today's record (`AttendanceRecorder::loadOrCreate()` uses today's date). A manager working outside the window still creates or updates a record dated today and can't backfill a past day. Past-day corrections are limited to reset by direct URL and the admin-only edit form.

## Flows

### Coach checks in a participant

1. Coach opens `/participants/attendance` (coach attendance view). Page renders rows for today's active programs (date range covers today, product has `field_track_attendance = 1`, order state = `completed`). The view filters on `completed` only, so an order in `fulfillment` passes the access checker but doesn't appear in the list.
2. Each row has an **Attendance action** cell rendered by the `AttendanceAction` Views field plugin. Buttons are `use-ajax` links with `data-dialog-type="dialog"` that open the form routes in Drupal's dialog.
3. Coach taps **Check in**. The modal shows `Check in <name>`, an optional note field and a submit button. The access checker has already validated the window at route level.
4. On submit, `AttendanceCheckInForm::submitForm()` calls `AttendanceRecorder::recordCheckIn()`:
   - Acquires lock `picc_attendance_{oi_id}_{Y-m-d}` (15s timeout, one retry after a 10s wait).
   - Loads today's attendance record if any. Otherwise builds a new entity with `order_item`, `participant`, `product`, `date` populated.
   - If already checked in, logs and returns without writing.
   - Sets `check_in_at`, `check_in_by`, `check_in_note`.
   - Saves with new revision and log message `Check-in by <coach>`.
   - Releases lock.
5. Form redirects back to the attendance page. The row now renders with the "In HH:MM" badge. Today's check-in note, if any, shows above the buttons.

### Coach checks out a participant

1. Coach taps **Check out**. The modal shows `Check out <name>`.
2. If today's record exists and has no check-in, the form shows the warning "This participant was not checked in today. The check-out will be flagged as "without check-in"." When no record exists yet, the warning doesn't show, but the recorder still sets the flag.
3. Emergency contacts come from the participant profile. Each contact is listed where `field_emercency_contact_N_name` is non-empty and `field_emercency_contact_N_pickup = 1`. The field defaults are `pickup = 1` for contact 1 and `pickup = 0` for contacts 2 and 3, so a named contact 2 or 3 only appears if the parent ticked pickup.
4. With 1 or more eligible contacts, the radio list shows each contact, then **Self checkout (<name>)**, then **Other (enter name)**.
5. With 0 eligible contacts, the form shows a warning that no authorised contacts are on file. The radios offer only **Self checkout** and **Other**.
6. Choosing **Other** shows a name field and the `other_warning` alert through `#states`. The alert says an unlisted person is picking up and the record is flagged for manager review. `validateForm()` requires both the name and the note when the source is `freetext`.
7. The note textarea is optional for the other choices.
8. On submit, `AttendanceRecorder::recordCheckOut()` sets `check_out_at`, `check_out_by`, `check_out_pickup_name`, `check_out_pickup_source`, `check_out_note`, and `checkout_without_checkin = 1` if `check_in_at` is currently null. For `self`, the pickup name is the participant's name. Revision log: `Check-out by <coach>; pickup: <name>`.

### Coach resets a slot

1. Coach taps **Reset check-in** or **Reset check-out**. The modal requires a short reason.
2. The action cell only offers **Reset check-in** while the participant is checked in and not checked out. Once check-out is recorded, it offers only **Reset check-out**. `canReset()` enforces the same order for coaches: resetting check-in on a checked-out record by URL (`/attendance/reset/{id}/check_in`) returns 403 "Reset check-out first." Managers (administer or `view picc attendance history`) can still reset check-in on a checked-out record.
3. On submit, `AttendanceRecorder::reset()` clears that slot's fields. If the check-in slot is reset while check-out is active, `checkout_without_checkin` is set to 1. Resetting check-out sets it to 0. Revision log: `Reset <slot> by <coach>: <reason>`.
4. Prior revisions keep the original values in `picc_attendance_revision`. There's no revision UI and no revision routes. The history view shows current values only. To inspect revisions, query `picc_attendance_revision` with drush or SQL.

### Admin history review

`/admin/people/attendance/history`: Views table for users with `view picc attendance history` (commerce_manager, and admin). Filters: Name, From date, To date, Program, "Show checkouts without check-in", "Show only unlisted-person pickups", "Show check-ins without check-out". CSV export path: `/admin/people/attendance/history/export.csv`. The `filename` option names the download `YYYY-MM-DD-picc-attendance.csv`. The export uses the same filters as the page.

### Cron purge

`picc_attendance_cron()` calls `AttendancePurger::runIfDue()` once per cron tick. The purger:

- Bails if `picc_attendance.last_purge_ts` state key is less than about 23 hours old.
- Computes cutoff = `today - retention_days` (default 1095). Site timezone.
- Queries up to 500 records where `date < cutoff` and deletes them (and their revisions).
- Logs `picc_attendance purge: deleted N rows older than YYYY-MM-DD (retention D days)` to watchdog on the `picc_attendance` channel.

## View architecture

### Coach attendance view: `views.view.picc_attendance.yml`

Base: `commerce_order_item`. Relationships: `commerce_product_variation`, `field_participant`, `order_id`.

- Static filters: type = `activity_registration`, order.state = `completed`, and the session's original language (`default_langcode = 1` on the variation). So sessions with no French translation still show on `/fr`, and a translated session gives 1 row per registration. Each display renders in the interface language (`rendering_language`), so a translated program shows its French name on `/fr`.
- Dynamic filter: `picc_attendance_views_query_alter()` adds 1 WHERE expression on the base table:
  - `commerce_order_item.purchased_entity IN (SELECT v.variation_id FROM {commerce_product_variation_field_data} v INNER JOIN {commerce_product__field_track_attendance} t ON t.entity_id = v.product_id AND t.field_track_attendance_value = 1 INNER JOIN {commerce_product_variation__field_date_range} d ON d.entity_id = v.variation_id AND d.field_date_range_value <= :today AND d.field_date_range_end_value >= :today)`
- Exposed filters: Program (`product_id_selective`, `views_selective_filters_filter`) and Name (`field_name`, `name_fulltext`, contains). The name filter matches against the full name (title, given, middle, family and more). Each typed word must match the start of a word, so "jane sm" finds Jane Smith but "ane" doesn't.
- Unformatted style, grouped by program (`product_id`). Rows render as cards through the theme templates `views-view-fields--picc-attendance.html.twig` and `views-view-unformatted--picc-attendance.html.twig`.
- Fields include `participant_status_icons`, a Views field plugin from `picc_ext`. The view declares `picc_ext` as a module dependency.
- One page display (`attendance_page`) at `/participants/attendance`, with a main-menu link "Attendance" under the registration view's menu item.
- Access: role-based, coach and commerce_manager. The menu link is hidden from other roles.

The plan originally proposed adding a display to the existing `registration` view. During implementation I chose a standalone view file instead. Rationale: clearer diff, no risk to the existing roster, simpler to reason about. The behavioural outcome is identical.

### Admin history view: `views.view.picc_attendance_history.yml`

Base: `picc_attendance`. Relationship: `participant`.

- Exposed filters, all with Better Exposed Filters:
  - Name (`field_name`, `name_fulltext`, contains, through the participant relationship)
  - From date (`date_from`, `date >=`) and To date (`date_to`, `date <=`)
  - Program (`product_selective`, `views_selective_filters_filter`)
  - "Show checkouts without check-in" (`checkout_without_checkin`, identifier `flag_only`)
  - "Show only unlisted-person pickups" (`pickup_other_only`, grouped filter on `check_out_pickup_source = freetext`)
  - "Show check-ins without check-out" (`checkin_without_checkout`, the virtual filter from `CheckinWithoutCheckout`)
- `picc_attendance_form_views_exposed_form_alter()` reorders these: Name on its own row, then dates and program, then the 3 toggles, then actions.
- Table style. `picc_attendance_preprocess_views_view_table()` adds `attendance-row--no-show` (no check-in and no check-out) or `attendance-row--incomplete` (only 1 of the 2) to each row. A header legend explains the colours.
- Default sort: date DESC. Pager: 50 per page.
- 3 displays: `default`, `page_1` at `/admin/people/attendance/history` (admin menu link under People), `data_export_1` for CSV, attached to `page_1`.
- `data_export_1` inherits the default display's filters (`defaults: filters: true`, `filter_groups: true`) and has `include_query_params: true`, so the CSV follows the filters on the page.
- Access: permission `view picc attendance history`.

### Views data: `picc_attendance.views.inc`

`picc_attendance_views_data_alter()`:

- Registers the `attendance_action` field on `commerce_order_item`.
- Replaces the string handlers on `picc_attendance.date` with datetime field, filter, sort and argument handlers. Without this, the `datetime` From and To filters are dropped.
- Adds the virtual `checkin_without_checkout` filter (plugin `picc_checkin_without_checkout`), which matches `check_in_at IS NOT NULL AND check_out_at IS NULL`.

## File map

```
html/modules/custom/picc_attendance/
├── picc_attendance.info.yml
├── picc_attendance.install                    # translations on install, update_10001
├── picc_attendance.module                     # hook_cron, hook_views_query_alter,
│                                              # hook_form_views_exposed_form_alter,
│                                              # hook_preprocess_views_view_table
├── picc_attendance.permissions.yml            # 3 permissions
├── picc_attendance.routing.yml                # 9 routes
├── picc_attendance.services.yml               # 3 services + logger channel
├── picc_attendance.links.menu.yml             # 3 links: PICC group, Attendance settings, Attendance records
├── picc_attendance.views.inc                  # attendance_action field, date handlers,
│                                              # checkin_without_checkout filter
├── config/install/picc_attendance.settings.yml
├── config/schema/picc_attendance.schema.yml
├── translations/fr.po
└── src/
    ├── AttendanceAccessControlHandler.php
    ├── AttendanceListBuilder.php
    ├── AttendanceStorageSchema.php
    ├── Controller/
    │   └── PiccAdminController.php            # /admin/config/picc overview
    ├── Entity/
    │   ├── Attendance.php                     # @ContentEntityType
    │   └── AttendanceInterface.php
    ├── Form/
    │   ├── AttendanceCheckInForm.php
    │   ├── AttendanceCheckOutForm.php
    │   ├── AttendanceResetForm.php
    │   └── AttendanceSettingsForm.php
    ├── Plugin/views/field/
    │   └── AttendanceAction.php
    ├── Plugin/views/filter/
    │   └── CheckinWithoutCheckout.php         # picc_checkin_without_checkout
    └── Service/
        ├── AttendanceAccessChecker.php        # time-window rule + route access
        ├── AttendanceRecorder.php             # lock-wrapped write path
        └── AttendancePurger.php               # 23h-gated cron purge
```

The 9 routes in `picc_attendance.routing.yml`: `check_in`, `check_out`, `reset`, `admin_config_picc`, `settings`, `admin_collection`, and the entity `canonical`, `edit_form` and `delete_form` routes. `AdminHtmlRouteProvider` also registers `entity.picc_attendance.collection` on `/admin/people/attendance`.

`PiccAdminController::overview()` renders `/admin/config/picc`. Core's `SystemController::overview()` drops a group's direct children when they have no children of their own, so the PICC group would show "You do not have any administrative items."

Related config files (in `config/sync/`):

```
field.storage.commerce_product.field_track_attendance.yml
field.field.commerce_product.activity.field_track_attendance.yml
core.entity_form_display.commerce_product.activity.default.yml
picc_attendance.settings.yml                                     # retention_days: 1095
views.view.picc_attendance.yml                                   # depends on picc_ext
views.view.picc_attendance_history.yml
language/fr/views.view.picc_attendance.yml                       # FR view strings
language/fr/views.view.picc_attendance_history.yml               # FR view strings
user.role.coach.yml
user.role.commerce_manager.yml
```

Related theme templates (in `html/themes/custom/daisyui_ext/templates/view/`):

```
views-view-fields--picc-attendance.html.twig
views-view-unformatted--picc-attendance.html.twig
```
