# Swim test — deployment notes

## First deploy to a new environment

1. Ensure these modules are installed:
   - `picc_registration` (custom)
   - `picc_ext` (custom)
   - `picc_sku` (custom)
   - `time_range` (contrib)
   - `commerce_stock` + `commerce_stock_local`
   - `commerce_email`
   - `better_exposed_filters`
   - `webform`
   - `field_permissions`
   - `locale` (for translation import)

2. Run config import: `drush cim -y`.

3. Run database updates: `drush updb -y`.
   - `picc_registration_update_10001` backfills `field_swim_status = none` on existing participant profiles.
   - `picc_registration_update_10003` forces swim_test_slot variations to $0 CAD.
   - The other hooks, up to `10028` today, are mostly French translation re-imports. See `picc_registration.install` for the full list.

4. Rebuild cache: `drush cr`.

## Cron

The site must run cron regularly for:
- Auto no-show sweep (every run)
- Annual swim status reset (runs once per year on the first cron run of the new year)
- Clearing cached program pages once their registration opening date passes, which also covers the swim test product

Run cron at least once an hour. See [activity deployment](activity-deployment.md#cron).

## Backfilling swim-test exemptions

Activity products have a `field_no_swim_test` boolean ("Skip swim test for this program"). Toggling it on a program does **not** retroactively update existing registrations — new registrations get exempted in real time by the webform handler, but anything already in the system needs a sweep:

```
drush picc:apply-swim-exemptions
```

(Alias: `drush picc-ase`.)

The command scans every `activity_registration` order item, checks whether its program is flagged, and sets `field_swim_status = 'exempt'` on the participant — but only if the current status is `none`. Already-evaluated participants (passed / failed / attested) are never overwritten. Re-running is safe; it reports `0 updated` once everything is in sync.

Run it after:
- Toggling `field_no_swim_test` on for a program with existing registrations.
- Any data import or manual order-item creation that bypassed the webform handler.

## Adding new `t()` strings

When a PHP file gets a new translatable string:

1. Add `msgid` / `msgstr` to `html/modules/custom/picc_registration/translations/fr.po`.
2. Bump the update hook: add `picc_registration_update_1000N()` (next unused number) calling `_picc_registration_import_translations()`.
3. Run `drush updb -y` locally, commit the change.
4. On deploy, `drush updb -y` re-imports the .po.

## Creating the first swim test product

If the swim test product doesn't exist yet (fresh site):

1. Go to `/en/product/add/activity`.
2. Title: "Swim test".
3. Save.
4. Note the product ID. On the current local and prod sites the swim test is product 22. If a new site gives it a different ID, update the user doc [Creating swim test sessions](../user/swim-test-creating-sessions.md), which links to `/en/product/22/variations`.

Variations are created per session. See the user doc [Creating swim test sessions](../user/swim-test-creating-sessions.md).

## Menu items

- `/participants/swim-test-roster`: main menu, **Participants > Swim test roster**. Roles: coach, commerce_manager, content_editor.
- `/admin/people/swim-test-no-shows`: admin menu, **People > Swim test no-shows**. Roles: administrator, commerce_manager.

Both menu links come from the view configs (page display menu settings).

## Removing the feature

If you ever need to disable swim tests entirely:

1. Unpublish the Swim test product. Variants disappear from the public page.
2. The webforms, views, and email configs can be left in place, or manually deleted. They have no effect when the product is unpublished.

### ⚠️ DO NOT uninstall `picc_registration` to disable swim tests

The `picc_registration` module is shared by **all** registration flows on the site, not just swim tests. Uninstalling it will:

- Remove the activity registration webform handler (`PiccRegistrationHandler`) — breaks paid activity registration entirely.
- Remove the swim test handler, swim attestation handler, and coach evaluation form.
- Remove the profile billing pre-fill on checkout.
- Remove order cancellation transition (completed → canceled).
- Remove the cart page customizations ("Register for more activities" button, etc.).
- Remove the `[commerce_order:order_items_formatted]` token used in many email templates.
- Remove annual swim reset and auto no-show cron.

Do not uninstall this module as a way to turn off swim tests. Unpublish the product instead.

### Data cleanup

Data cleanup (profile swim fields, order items, webform submissions) should be a separate conscious decision, handled via drush scripts with backups in place.
