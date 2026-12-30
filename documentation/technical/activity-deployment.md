# Activity registration: deployment notes

## Required modules

These must be installed:

- Custom:
  - `picc_registration`: handlers, hooks, tokens, cron
  - `picc_discount`: the family discount and sale offer plugins
  - `picc_sku`: automatic SKUs
  - `picc_ext`: participant status icons, the sessions stock filter, sale badge and price fields, the contact email setting
  - `picc_brevo`: the checkout newsletter box
  - `picc_giftcard`: gift card redemption at checkout
- Commerce: `commerce`, `commerce_cart`, `commerce_checkout`, `commerce_order`, `commerce_payment`, `commerce_price`, `commerce_product`, `commerce_promotion`, `commerce_store`, plus `commerce_giftcard`
- `commerce_stock` and `commerce_stock_local` (stock tracking)
- `commerce_stripe` (Stripe payments)
- `commerce_email` (emails on order events)
- `webform`
- `better_exposed_filters` and `views_selective_filters` (the Program and Session filters on the roster and attendance history)
- `datetime_range` (session dates)
- `auto_entitylabel` (session titles)
- `profile` (participant profiles)
- `symfony_mailer` (HTML email)
- `field_group` (product form sections), `range` (age range), `views_data_export` (roster CSV), `metatag` (program page descriptions), `field_permissions`

## First deploy to a new environment

1. `drush cim -y`
2. `drush updb -y`
3. `drush cr`

## Stripe configuration

The Stripe payment gateway isn't in config, because secret keys don't belong there. Set it up by hand:

1. Go to `/admin/commerce/config/payment-gateways`.
2. Add or edit the Stripe gateway.
3. Enter the publishable key and secret key from the Stripe dashboard.
4. Switch to live mode on production.

## Default store

`picc_registration_commerce_product_presave()` assigns the first store marked `is_default: TRUE` to new products. Make sure 1 store is the default at `/admin/commerce/config/stores`.

## Family discount and sale promotions

The family discount and sale offers only apply through Commerce promotion entities, which are content, not config. You don't create them by hand: `picc_discount_install()` creates both, and `picc_discount_cron()` checks once a day and re-creates any that are missing (`picc_discount_ensure_promotion()` and `picc_discount_ensure_sale_promotion()` in `picc_discount.install`). After a database refresh, run cron once to be sure.

Don't edit or delete these 2 promotions. The install creates them as "Family Multi-Participant Discount" and "Seasonal Sale". The local site has renamed the first one "PICC family discount - DO NOT ALTER", so check the names on each site.

## Policy content

The registration webform (`policy_info` element) and the `registration` email embed 4 policy nodes by UUID:

| Node | UUID |
|---|---|
| 130 (waiver) | `75bda914-483e-4dfb-bd8e-b46a5e53b10a` |
| 123 (concussion code of conduct) | `4787287a-681d-46f6-b289-839820928e70` |
| 122 (code of conduct) | `e668b1df-3897-4a27-a3dd-1aad94ca113f` |
| 133 (swim test policy) | `91bf1982-5de8-4eec-afc4-b7f5cea54bdb` |

If these nodes don't exist in the destination with the same UUIDs, the webform and email show empty boxes.

## Cron

Run cron at least once an hour. Hook-based cron jobs:

- `picc_registration_cron()`:
  - the annual swim status reset
  - the swim test no-show sweep
  - `_picc_registration_clear_opened_products()`: once a product's `field_registration_opens` time has passed, it clears the product's cache tags and `commerce_product_list`, once per opening date (state key `picc_registration.opened_products`)
- `picc_discount_cron()`: clears cached pages for sales that ended (state key `picc_discount.last_sale_check`), and once a day re-creates missing promotions

The registration forms check the opening date against the clock, so a late cron never lets anyone register early. It only delays when anonymous visitors stop seeing the "Registration opens" box, because the page cache ignores max-age. Logged-in pages expire at the opening time on their own.

## Setting up a new season

Do these in order.

1. **Unpublish the ended sessions.** Every session whose end date has passed must be unpublished first. The programs page cards count every published session for the "From" price, dates and session count, and the age range sync uses published sessions only. To unpublish every activity session that ended before a date (here January 1, 2027), in every language:

   ```
   drush php:eval '$s=\Drupal::entityTypeManager()->getStorage("commerce_product_variation"); $ids=\Drupal::entityQuery("commerce_product_variation")->accessCheck(FALSE)->condition("type","activity")->condition("status",1)->condition("field_date_range.end_value","2027-01-01","<")->execute(); foreach($s->loadMultiple($ids) as $v){ foreach(array_keys($v->getTranslationLanguages()) as $l){ $v->getTranslation($l)->setUnpublished(); } $v->save(); } echo count($ids)," unpublished\n";'
   ```

   Sessions that run past that date are left alone.
2. **Add the new sessions as variations on the existing products.** Don't make new products. Pages and menus link to the product aliases, so new products break those links.
3. **Set "Registration opens"** (`field_registration_opens`) on each product before you publish it. It's stored in UTC. Midnight Toronto time in winter is 05:00 UTC, for example `2027-01-11T05:00:00`. Leave it empty on products that should be on sale right away.
4. **Publish the products and sessions.** They can go up well before registration opens, so people can read about them.
5. **Check cron** runs at least hourly (see above).

## Webform submission retention

Completed `program_registration` submissions are purged after 2557 days (7 years) by webform's own purge setting (`purge: completed`, `purge_days: 2557` in `config/sync/webform.webform.program_registration.yml`). The orders and order items stay.

## Adding new translatable strings

The handlers and module use `$this->t()` and `t()` for visible text. French translations are in:

- `html/modules/custom/picc_registration/translations/fr.po`: custom module strings
- `config/sync/language/fr/`: config translations (webforms, views, emails)

After adding new `t()` calls:

1. Add them to `fr.po`.
2. Bump the update hook (see `picc_registration.install`).
3. Run `drush updb -y`.

For config translations (webform labels, email subjects and bodies), edit the `fr` yml file and run `drush cim`.

## Pausing or stopping activity registration

To pause registration:

- For a set time: set **Registration opens** on the products to the date it should resume.
- To stop it: unpublish the products, or close the webform (`status: closed` in `config/sync/webform.webform.program_registration.yml`). Closing `program_registration` doesn't stop swim test bookings, which use `swim_test_registration`.

### Don't uninstall `picc_registration` to stop activity registration

`picc_registration` is shared by every registration flow. Uninstalling it removes:

- The swim test handler, the swim attestation handler and the coach evaluation form.
- The annual swim reset, the no-show sweep and the opening-date cache clear.
- Cart changes, the order cancellation transition, tokens and the profile billing prefill.

## Database size

Each registration creates 1 order item per participant. A family of 4 registering for 3 activities makes 12 order items across 1 to 3 orders. Consider cleaning up old cancelled or test orders from time to time.

## Related documentation

- [Activity architecture](activity-architecture.md)
- [Swim test architecture](swim-test-architecture.md)
- [User documentation](../user/README.md)
