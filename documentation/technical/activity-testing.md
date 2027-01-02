# Activity registration: testing and troubleshooting

## Manual testing scenarios

### Parent registers for an activity

1. Log in as an account holder with at least one participant profile (with a birth date in the variation's age range).
2. Visit the activity product page.
3. Scroll to Sessions, pick one with capacity > 0.
4. Click **Register for this session**.
5. On the webform:
   - Check at least one participant.
   - Agree to all 5 required checkboxes.
   - Click Register.
6. Verify: redirected to `/cart` with a status message.
7. Check cart shows an order item per participant, priced correctly, with family discount applied (if applicable).
8. Check billing address is pre-filled from profile.
9. Complete Stripe checkout (use Stripe test cards in dev, see below).
10. Verify: order state = Completed, emails sent.

#### Stripe test cards

These work with any test-mode keys. Use any future expiry date (like 12/34), any 3-digit CVC and any valid postal code.

| Card number | Result |
| --- | --- |
| `4242 4242 4242 4242` | Payment succeeds |
| `4000 0000 0000 0002` | Card is declined |
| `4000 0025 0000 3155` | Triggers the 3D Secure prompt |

The full list is at https://docs.stripe.com/testing.

Before you test on a database pulled from prod, run `ddev drush cim` and disable the `stripe_live` gateway. The dump arrives with `stripe_live` on and `stripe_test` off, and `stripe_live` is in `config_ignore` so `cim` doesn't touch it.

### Age validation

1. Create a variation with `field_age_min: 8`, `field_maximum_age: 12`.
2. Try registering a 6-year-old. You get "The following participants do not meet age requirements (8-12): Participant Name (age 6)". When `field_age_calc_date` is set, " as of [date]" follows the range, for example "(8-12 as of June 30, 2027)".
3. Try registering a 14-year-old. You get the same message with "(age 14)".
4. Verify a participant without a birth date is listed as "Participant Name (no birth date)".

### Capacity enforcement

1. Create a variation with capacity 2.
2. Register participant A (capacity becomes 1).
3. Register participant B (capacity becomes 0).
4. Open the form for the session again. It doesn't open: "This session is full. Go back and choose another session.", with a "Back to [program]" link. The session card shows "Session full".
5. Try registering 2 participants at once when capacity is 1: "Sorry, only 1 spot(s) remain for this session. You selected 2 participants."
6. If the form was already open when the last spot went, submitting it gives "Sorry, this session is at capacity. Please try a different session."

### Places held in carts

1. Create a variation with capacity 1.
2. As family A, register 1 participant and leave the cart without checking out.
3. As family B, view the program page. The session shows a disabled "Full for now" button and "Some places are in carts that haven't been checked out yet. Check back tomorrow." Opening the form shows "This session is full."
4. As family A, open the form again. It doesn't open: "Your cart holds the last place in this session. Check out to keep it.", with a link to the cart. Their own cart counts too, so they can't add a 2nd child to the last place.
5. Empty family A's cart (remove the line). Family B's card goes back to available on the next load, without a cache clear.

### Form summary

1. Open "Register for this session" on any session. The top of the form reads "You're registering for [program]", with the session, "[price] per person" and a "Choose a different session" link to the program page. When the form is closed for any reason, that link is gone and only "Back to [program]" shows.
2. Open the form with a `variation` ID that doesn't exist or isn't published. The form is hidden and shows "We couldn't find that session. Go back to the program page and choose a session."
3. For a session that has ended, the form is hidden and shows "This session has already ended on [date]. Please select a different session."
4. After a successful registration, the cart shows "Added to your cart. Your registration isn't confirmed until you check out. Check out within 24 hours to keep your spot."

### Concurrent registration (stock lock)

Hard to test manually. The mutex lock (`picc_registration_stock_<variation_id>`) is the protection. You can simulate concurrency with two quick registrations from two browsers and verify neither oversells capacity.

### Already-registered participant

1. Register Alex for session X.
2. Without completing checkout, try registering Alex again for session X.
3. The handler silently skips Alex with a status message "Already in cart: Alex Martin". New order items aren't created.
4. If Alex is in a completed order for session X, the skip message is a warning: "The following participants were already registered for this session (skipped): Alex Martin".

### Family discount

1. Create a variation with discounts: 0, 10, 20, 30, 40.
2. Register 5 kids of the same family for the variation.
3. Check the cart: 1st kid full price, 2nd 10% off, 3rd 20% off, 4th 30% off, 5th 40% off.
4. Verify total reflects discounts.

### Session on sale

1. Create a `sale_type` term with "Discount (%)" 50 and "Sale ends" a week from today.
2. On a variation that also has family discounts, set `field_sale_type` to that term.
3. On the programs page (`/program`), the program card shows the sale badge.
4. On the product page, the session shows the original price struck through, the sale price and a note with the percentage, sale name and end date. That session gets no family discount line, and it doesn't count toward the "Family discounts" block above the sessions.
5. Register 2 participants for the session. In the cart, each line gets a 50% adjustment labeled with the term name. No "Family Discount" adjustment is added.
6. At checkout, the warning "Sessions registered at a sale price are non-refundable." shows.
7. Set "Sale ends" to yesterday and save the term. The sale price, badge and adjustment are gone, and the family discount applies again. Saving the term clears its cache tag, so anonymous pages update right away. The cron job `_picc_discount_clear_ended_sales()` only matters when a sale ends on its own at midnight, so you can't test it by editing the term.

### Registration opening date

1. On an activity product with published sessions, set "Registration opens" (`field_registration_opens`) to a time later today. Check your account timezone first. The value is entered in your account timezone and shown in Toronto time.
2. View the product page logged in and logged out:
   - The sessions aside shows "Registration opens [date]", the **Get an email when registration opens** button, then the sessions. Each session card shows "Opens [date]" and no register button, logged in or not.
   - The hero button reads "See when registration opens".
   - The date uses the format "January 11, 2027" in English and "11 janvier 2027" in French.
3. Open `/form/program-registration?product=X&variation=Y` directly. The form is hidden and shows "Registration for this program opens on [date]." with a "Back to [program]" link. For a swim test slot product the message is "Swim test booking opens on [date]." If a form was opened earlier and is submitted now, the handler refuses with the same message and no order is created.
4. Wait until the opening time passes:
   - Logged in: on the next load the "Opens [date]" lines are gone and the cards have register buttons (the render max-age has expired).
   - Logged out: the page stays cached until cron runs. Run `ddev drush cron`, then reload. The "Sessions" heading and the **Log in to register** box show, and the watchdog has "Registration opened: cleared cached pages for 1 products."
5. Running cron again doesn't clear the page again (state `picc_registration.opened_products` holds the handled date).

### Sessions on French pages

1. Open a program whose sessions have no French translation on `/fr`. The sessions show, in English, and the count matches the English page.
2. Open a program with translated sessions on `/fr`. Each session shows once, in French.

### Age range sync

1. On a product with 2 published activity sessions, set ages 8 to 12 on one and 10 to 15 on the other.
2. Save a session. The product's `field_age_range` becomes 8 to 15, and the hero tag reads "Ages 8 to 15".
3. Unpublish the 10 to 15 session and save it. The range becomes 8 to 12.
4. Edit the product. The **Age range** field isn't on the form.

### Program card summary

1. Visit `/program`.
2. For a product with several published sessions, check the card shows "From [lowest price]", the date span from the first start to the last end, and the session count.
3. For a product with 1 session, check the price has no "From".
4. For a product with no published session, check the card says "No sessions open right now."
5. Change a session's price and reload. The card updates (the view carries the `commerce_product_variation_list` cache tag).
6. Cards ignore the opening date and count ended sessions that are still published. A product waiting on "Registration opens" still shows its price and sessions.

### Anonymous visitor

1. Log out and open a product page with available sessions.
2. Above the sessions, check for 1 box with "Log in to pick a session and register.", a "Log in to register" button and a "Create an account" link. "Log in to register" returns to the product page after login. "Create an account" returns there after the new account sets its password.

### New account

1. Log out, open a product page and select **Create an account**. The page title is "Create an account". The name boxes are **First name** and **Last name**.
2. Submit with a test email address. The message is "Check your email for a link to set your password. Then come back to finish registering."
3. Open the email ("Set your password for [site name]"). It has the one-time link, says it expires after 1 day, points to "Reset your password" and doesn't show a username.
4. Use the link and set a password. You land back on the product page with "Your password is set. You can now finish registering."
5. Repeat from `/user/register` with no destination. After setting the password you land on `/program` with "Your account is ready."
6. Delete the test accounts afterwards.
3. Check available and "Almost full" rows have no register button. A full row shows the disabled "Session full" button, or "Full for now" when other carts hold the last places.
4. Log in and reload. The box is gone and each available row has "Register for this session".

### Cancellation

1. As commerce manager, open a Completed order at `/admin/commerce/orders`.
2. Click **Cancel order**.
3. Verify:
   - Order state = Canceled.
   - Stock is returned (capacity on variation increases).
   - Participant no longer shows on `/participants/roster`.

### Participant roster

1. As coach or commerce_manager, visit `/participants/roster` (menu item "Participants").
2. Verify only completed orders show (not draft, not canceled).
3. Verify exposed filters work (program, session, name).
4. Click the CSV link at the bottom of the roster, or visit `/participants/roster/export.csv`. The file is named `YYYY-MM-DD-picc-participant-roster.csv`.
5. Switch to French (`/fr/participants/roster`). The same participants show, once each, including sessions with no French translation.

## Automated tests

- `html/modules/custom/picc_registration/tests/src/Unit/PiccRegistrationStockTest.php`
- `html/modules/custom/picc_registration/tests/src/Unit/SwimTestEmailConfigTest.php` (the swim test email's place and what to bring, in English and French)
- Kernel: `html/modules/custom/picc_registration/tests/src/Kernel/SessionAvailabilityTest.php` (places left, carts held, the check before the form opens) and `RegistrationOpensTest.php`, and `SessionTitleTest.php` (session titles in English and French), and `TrainingGroupsTest.php` (14 tests: shared spots, the lowest group, stock sessions unchanged, stock turned off with a group, the shared lock, the wait and the busy message, the lock timeout, cards cleared across a group and when groups change, groups that can't be removed once there are registrations, a session in the Trash still counting, sessions with groups listed without stock, the Capacity field hidden, and the config)
- `html/modules/custom/picc_discount/tests/src/Unit/FamilyDiscountTest.php`
- `html/modules/custom/picc_discount/tests/src/Unit/EnsurePromotionTest.php`
- picc_ext: `tests/src/Kernel/AccountSignUpTest.php` (the sign-up page title, the "check your email" message, the safe return path, the return to the program page or `/program`), `tests/src/Unit/AccountEmailConfigTest.php` (the new account and password reset emails in English and French), `tests/src/Unit/AddressConfigTest.php` (family address forms don't ask for a company), `tests/src/Unit/FormAutocompleteConfigTest.php` (public forms let browsers fill in personal details), `tests/src/Unit/MailerPolicyConfigTest.php` (no leftover test text in mail settings) and `tests/src/Unit/TryItWaiverConfigTest.php` (the signer's phone is optional and the emergency phone required, the agreement matches the registration form, the version label is short)

Run them with PHPUnit and core's config, for example `ddev exec vendor/bin/phpunit -c html/core html/modules/custom/picc_discount/tests/src/Unit`. Kernel tests also need a test database:

```
ddev exec "SIMPLETEST_DB=sqlite://localhost//tmp/picc-registration-test.sqlite SIMPLETEST_BASE_URL=http://localhost vendor/bin/phpunit -c html/core html/modules/custom/picc_registration/tests"
```

## Common issues

### "Added to your cart" but no order created

Check watchdog for errors: `drush watchdog:show --count=10 --severity=3 --type=picc_registration`. The handler logs everything with full context. Common causes:
- Stock lock acquire failed (high contention, rare).
- Unable to load variation (variation deleted between page load and submit).

### Variation not showing on product page

- No capacity set and no registrations → hidden by `picc_ext_views_query_alter()`. A sold-out session with registrations shows as **Full** instead.
- Variation unpublished.
- `field_date_range.end_value` is in the past (the `variant_session` view filters these out).
- The product's "Registration opens" date is still to come. The aside shows the opening date, and the cards show "Opens [date]" in place of the register button.

### Email not sending

- In ddev, SMTP will time out. This is expected.
- On production, check `drush watchdog:show --type=symfony_mailer`.
- Verify `commerce_email` is enabled.

### Order item title missing participant name

The handler sets the title post-save in `createCommerceOrder()`. If it's missing, check:
- The order item has `field_participant` set.
- The profile has `field_name` with given/family values.
- Nothing adds the name when the item is displayed, so a missing name on screen means the stored title is missing it.

### Family discount not applied

- The discount needs an active commerce promotion with the `picc_family_discount` offer plugin. `picc_discount_install()` creates it and `picc_discount_cron()` re-creates it once a day if it's missing. After a database refresh, run `ddev drush cron`.
- Check the variation has non-zero `field_discount_*` values for the positions you expect. A single participant only gets `field_discount_1`, which is usually 0.
- Verify the order items are for the same variation. Each session is discounted on its own.
- Check the session isn't on sale. While `field_sale_type` points to an active sale, the sale replaces the family discount for that session.

### Checkout not redirecting to Stripe

- `commerce_stripe` module enabled.
- Stripe keys configured at `/admin/commerce/config/payment-gateways`.
- In dev, use test keys.

### Billing address not pre-filling

- The user account (not a participant profile) must have `field_address` populated.
- Check `picc_registration_form_alter()`. It logs to watchdog when it runs. If it's not firing, the form id pattern may have changed.

## Field permission reference

The `field_permissions` module restricts access to swim-related fields but activity-registration fields (birth_date, age fields on the variation, capacity, etc.) use standard Drupal access.

## Data model diagnostic

```sh
# Check a specific order
ddev drush php:eval "
\$o = \Drupal::entityTypeManager()->getStorage('commerce_order')->load(ORDER_ID);
echo 'State: ' . \$o->getState()->getId() . PHP_EOL;
foreach (\$o->getItems() as \$oi) {
  \$p = \$oi->get('field_participant')->entity;
  \$v = \$oi->getPurchasedEntity();
  echo '- ' . \$oi->getTitle() . ' | participant: ' . (\$p ? \$p->id() : 'null') . ' | variation: ' . (\$v ? \$v->id() : 'null') . ' | price: ' . \$oi->getUnitPrice()->getNumber() . PHP_EOL;
}
"

# Check places left for a variation (committed stock, held in carts, left)
ddev drush php:eval "
\$v = \Drupal::entityTypeManager()->getStorage('commerce_product_variation')->load(VARIATION_ID);
\$a = \Drupal::service('picc_registration.session_availability');
echo 'Committed: ' . \$a->committed(\$v) . ' | Left: ' . \$a->placesLeft(\$v) . PHP_EOL;
"
```
