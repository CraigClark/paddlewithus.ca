# Activity registration: technical architecture

## Overview

Paid activity registration (separate from swim tests and attestation). The flow is: webform → handler → cart → Stripe checkout → completed order → email receipts.

Custom code lives mainly in 2 modules:

- **`picc_registration`**: webforms, the activity handler, the registration opening date, hooks for billing prefill, order workflow, cart customization, tokens.
- **`picc_discount`**: the graduated family discount and per-session sales.

Plus:
- `picc_ext`: the session visibility filter and the sale badge and sale price Views fields.
- `picc_sku`: auto-generates SKUs for all variations.
- Config in `config/sync/` (product type, variation type, order item type, fields, webforms, views, emails, checkout flow).
- Stripe via `commerce_stripe`.

## Data model

### Product type `activity`

Holds both activity variations AND swim test slot variations (shared product type). The type config is at `config/sync/commerce_product.commerce_product_type.activity.yml`.

**Fields on the product**:
- `body`: description (text_with_summary, required). The summary feeds the hero lead line and the meta descriptions.
- `field_primary_image`: hero image
- `field_acivity_type`: taxonomy
- `field_age_range`: range_integer. Synced automatically from the published activity variations by `_picc_registration_sync_product_age_range()` (see [Age range sync](#age-range-sync)). It drives the programs page filter, the program card and the hero tags.
- `field_audience`: youth/adult/all ages
- `field_experience`: experience level
- `field_coach_lang`: coaching language
- `field_location`
- `field_schedule`
- `field_equipmenet_provided`
- `field_what_to_bring`
- `field_registration_opens`: datetime (date and time), optional. See [Registration opening date](#registration-opening-date).
- `field_no_swim_test`: boolean. When on, participants are marked exempt from the swim test on registration (`picc_registration.swim_exemption_applier`).
- `field_track_attendance`: boolean. When on, coaches can record check-in and check-out on the attendance roster.
- `field_season`: taxonomy (`season`), optional. On the product form under "About this activity". It sorts the sprint cards (see [Program cards](#program-cards)).
- `field_display_order`: integer, optional. On the product form under "About this activity". It sorts the adults cards.

The "Questions? Contact" line on the activity page isn't a field. The template prints the contact email from Basic site settings (`contact_mail`, set in `picc_ext_preprocess_commerce_product()`).

### Age range sync

`picc_registration_commerce_product_variation_insert()`, `_update()` and `_delete()` call `_picc_registration_sync_product_age_range()` for `activity` variations. It sets the product's `field_age_range` to the lowest `field_age_min` and the highest `field_maximum_age` of the product's published activity variations (source language). If no published variation has both ages, the product range is left alone. The product is saved only when the range changes.

The registration check uses the variation ages, so they're the source of truth. `field_age_range` is hidden on the product form (`core.entity_form_display.commerce_product.activity.default.yml`), so only the sync sets it.

### Variation type `activity`

- Order item type: `activity_registration`
- `generateTitle: false` on the variation type. The title comes from auto_entitylabel instead (`auto_entitylabel.settings.commerce_product_variation.activity.yml`, status 1, so the title field is hidden on the form).
- `picc_registration_auto_entitylabel_label_alter()` replaces the pattern's result with `_picc_registration_session_title()`: program title (in the variation's language), `field_desc`, then the dates. English: "Summer sprint U12, June 28 to August 20, 2027". French: "Sprint d'été U12, du 28 juin au 20 août 2027". A session that runs into the next year names both years ("September 7, 2026 to August 20, 2027", "du 7 septembre 2026 au 20 août 2027"). A 1-day session gives just the date ("June 28, 2027", "le 28 juin 2027"). French writes the first of the month as "1er" ("du 1er mars au 24 avril 2027", "le 1er juin 2027"). Dates are formatted at noon UTC so the day never shifts. An optional 2nd argument, `$langcode`, writes the title in another language. The program title and dates are translated, and `field_desc` stays in the session's language. Without it, the title uses the session's own language. The token pattern (`... [start_date:custom:F j] to [end_date:custom:F j, Y]`) is only the fallback, when the date range is incomplete.
- auto_entitylabel only rebuilds the language being saved. `picc_registration_commerce_product_variation_presave()` rebuilds the title of every translation, so 1 save in either language updates both.
- A title changes only when its session is saved. Changing the program title doesn't rename existing sessions.

**Fields on the activity variation**:
- `field_date_range`: daterange (required). Session dates.
- `field_desc`: short description (string)
- `field_capacity`: commerce_stock_level. Mapped to `local_stock` in `commerce_stock.service_manager`.
- `field_age_min`: integer, default 1
- `field_maximum_age`: integer, default 99
- `field_age_calc_date`: datetime (optional, defaults to "today" during validation)
- `field_discount_1` through `field_discount_5_up`: integers 0 to 100 (percentage)
- `field_sale_type`: entity reference to the `sale_type` taxonomy, optional. The term holds `field_discount_percent` ("Discount (%)", integer) and `field_sale_ends` ("Sale ends", date). See [Sales](#sales).

### Order item type `activity_registration`

- `field_participant`: entity reference to profile (single cardinality). One order item per participant.

## Registration flow

### Webform: `program_registration`

Path: `/form/program-registration?product=X&variation=Y`

Elements:
- `product_id`, `variation_id`: hidden, pulled from query string via `[current-page:query:...]` tokens.
- `participants`: `webform_entity_checkboxes` using the `participants` view, `er_participants` display (shows photo consent + shirt size inline).
- `manage_participants`: webform markup with add/edit links.
- `policy_info`: processed text embedding 4 policy node references.
- 5 required waiver checkboxes:
  - `waiver_agreement_authority` (18+ legal authority)
  - `waiver_agreement` (liability waiver)
  - `concussion_acknowledgment`
  - `code_of_conduct_acknowledgment`
  - `swim_test_acknowledgment`
- `notify_by_email`: processed text telling the parent they'll get a copy of the policies by email.
- `actions`: submit button labeled "Register".

Handler: `picc_registration_handler` (single cardinality, RESULTS_PROCESSED).

Retention: completed submissions are purged after 2557 days (`purge: completed`, `purge_days: 2557`). Orders and order items stay. See [activity-deployment.md](activity-deployment.md#webform-submission-retention).

A registration that fails inside the handler (opening date, age or capacity) still saves a submission. The handler catches the exception in `submitForm()` and shows it with `addError()`, so the form doesn't fail validation. The ended-session check in `picc_registration_webform_submission_validate()` uses `setErrorByName()`, so that one blocks the save. This is read from the code, not tested.

### Validate hook

`picc_registration_webform_submission_validate()` runs for `program_registration` only. It loads the variation from the `variation` query string and sets a form error ("This session has already ended. Please select a different session.") when `field_date_range.end_value` is in the past. It doesn't check the opening date or ages. The handler does that.

### Handler: `PiccRegistrationHandler`

File: `html/modules/custom/picc_registration/src/Plugin/WebformHandler/PiccRegistrationHandler.php`

### Before the form opens

Both registration handlers use `BookingFormTrait` (`src/Plugin/WebformHandler/BookingFormTrait.php`). Its `alterForm()` runs on new submissions:

1. Loads the session from `?variation=` (`bookingVariation()`: a published variation of the handler's bundle, `activity` or `swim_test_slot`). If there isn't one, the form is closed with "We couldn't find that session."
2. Adds the summary at the top (`bookingSummary()`): "You're registering for @program" or "You're booking a swim test", the session, "@price per person" when the price isn't $0, and a **Choose a different session** link to the program.
3. Runs `validateRegistrationOpen()` and `validateSessionDate()`, then `placesLeft()`. If any fails, `closeBookingForm()` hides every element and the actions, drops the **Choose a different session** link, and shows the reason in an alert with a **Back to @program** link. When no places are left and `heldByAccount()` says the current account's cart holds some, the reason is "Your cart holds the last place in this session. Check out to keep it." with a link to the cart.

The form is uncacheable (max-age 0, contexts `url.query_args:variation` and `user`), so the summary and the places are always current. The same checks run again on submit.

### On submit

`submitForm()` flow:
1. Extract selected participants (filter out zero/unchecked).
2. `validateVariation()`: load variation by ID.
3. `validateRegistrationOpen()`: refuses with "Registration for this program opens on @date." while the product's opening date is still to come.
4. `validateSessionDate()`: `field_date_range.end_value` must be in the future.
5. `validateParticipantsAge()`: each participant's `field_birth_date` vs. `field_age_min`/`field_maximum_age`/`field_age_calc_date`. Throws with a list of failures.
6. `createCommerceOrderWithStockLock()`: acquires a mutex lock, re-checks places left, creates order items, adds to cart.
7. Shows "Added to your cart. Your registration isn't confirmed until you check out. Check out within 24 hours to keep your spot." and redirects to `/cart`. Carts expire after 1 day (`cart_expiration` on the `default` order type).

Main methods:
- **`checkStockAvailability()`**: asks `picc_registration.session_availability` for `placesLeft()` and throws if there aren't enough for the participants selected. Participants already in the family's cart or a completed order aren't counted as new, so re-sending a child already in the cart passes. See [Places left](#places-left).
- **`createCommerceOrder()`**: finds existing draft cart for the user, skips participants already in cart or in completed orders, creates new order items, then adds to cart or creates a new draft order. Post-save, reloads each order item and sets its title to the variation title plus the participant name ("Variation title - Participant Name"). It then calls `picc_registration.swim_exemption_applier` on each item.
- **`createCommerceOrderWithStockLock()`**: wraps the above in `\Drupal::lock()->acquire($lock_name, LOCK_TIMEOUT)`. `LOCK_TIMEOUT` is 30 seconds, how long the lock lasts if it's never released. It's released once the registration is saved. The name comes from `SessionAvailability::lockName()`: `picc_registration_stock_ID` for a session with its own stock, and 1 shared `picc_registration_training_groups` for every session with training groups, because 2 of them can share a group's last spot. While another request holds the lock, it waits (`wait($lock_name, 1)`) and tries again until `LOCK_WAIT_SECONDS` (10 seconds) has passed. This applies to every session. Past the deadline it throws "The registration system is busy. Please try again in a moment." Holding the lock takes about 1 to 2 seconds, so a family can wait behind about 5 others when registration opens. Releases in `finally`.
- **`findDraftOrder()`**: loads most recent draft+cart order for the user.
- **`isInCompletedOrder()`**: checks if participant+variation is already in a completed or fulfillment order.
- **`getStore()`**: loads the first store (assumes 1 store).

### Cart and checkout

Standard Commerce cart + `commerce_checkout` flow. Configured at `config/sync/commerce_checkout.commerce_checkout_flow.default.yml`.

Steps and panes:
1. `login`: `login` pane. Guest checkout and registration are off, so the customer must have an account.
2. `order_information`: `contact_information`, `payment_information` (Stripe), `picc_brevo_newsletter`.
3. `review`: `review`, `stripe_review`.
4. `payment`: `payment_process` (capture).
5. `complete`: `completion_message`, `completion_register`.

Sidebar: `order_summary`, `coupon_redemption`, `commerce_giftcard_redemption`. `customer_comments` is disabled.

When the order holds a session on sale, `picc_ext_form_alter()` adds a warning to the checkout form: "Sessions registered at a sale price are non-refundable."

Uses `commerce_stripe` module. Config at `config/sync/commerce_stripe.settings.yml`.

### Order lifecycle

- Handler creates order in state `draft`, `cart: TRUE`.
- Parent proceeds through checkout → state becomes `completed`.
- Emails fire on the `order_placed` event (see below).

## Registration opening date

Set `field_registration_opens` on a product to hold registration until a date and time. Leave it empty to open as soon as sessions are published.

- **Storage and timezone**: the datetime widget takes the value in the editor's account timezone (`system.date` lets users set their own) and stores it in UTC. It's always shown in `America/Toronto`. The field help tells editors the time is in their account's time zone (Ottawa time unless they changed it).
- **`_picc_registration_opens_at($product)`**: returns the opening timestamp while it's still in the future, otherwise NULL.
- **`_picc_registration_format_opens($timestamp)`**: formats the date in `America/Toronto`, `F j, Y` in English and `j F Y` in French.
- **Handler gates**: `PiccRegistrationHandler::validateRegistrationOpen()` and `PiccSwimTestRegistrationHandler::submitForm()` ("Swim test booking opens on @date.") refuse sign-ups before the opening time. They check the clock, so a late cron never lets anyone register early.
- **Page**: `picc_registration_preprocess_commerce_product()` sets `registration_opens` (formatted date) for activity products. It sets the render max-age to the seconds left until opening, so logged-in pages expire on time. The hero button label (`hero_cta_label` in `daisyui_ext.theme`) gets the same max-age.
- **Anonymous page cache**: the page cache ignores max-age, so `_picc_registration_clear_opened_products()` runs on cron. For each product whose opening time has passed, it invalidates the product's cache tags plus `commerce_product_list`, once per opening date (state key `picc_registration.opened_products`). For cron frequency see [activity-deployment.md](activity-deployment.md#cron).

Program cards on the programs page ignore the opening date. See [Program cards](#program-cards).

## Family discount plugin

File: `html/modules/custom/picc_discount/src/Plugin/Commerce/PromotionOffer/FamilyDiscount.php`

Commerce Promotion offer plugin (id: `picc_family_discount`). Applied via a commerce promotion at the order level. `picc_discount_install()` creates the promotion, and `picc_discount_cron()` re-creates it once a day if it's missing (see [activity-deployment.md](activity-deployment.md#family-discount-and-sale-promotions)).

Logic:
1. Groups order items by variation ID.
2. Skips the group if the variation is on sale (`picc_discount.sale_manager` `getVariationSale()`). The family discount comes back on its own once the sale ends.
3. Takes the order items in `getItems()` order (no sorting) and gives each a position (1st, 2nd, ..., 5+).
4. Reads the matching discount field on the variation (`field_discount_1` ... `field_discount_5_up`).
5. Computes the adjustment: `unit_price * (discount_pct / 100)`, negated.
6. Attaches as a `promotion` adjustment on the order item, label "Family Discount".

Discounts are visible in the cart and on the order receipt.

Note: the plugin groups per-variation. So if a family registers for 2 different sessions, each session's discount is calculated on its own. A single participant gets `field_discount_1` if it isn't 0.

## Sales

A session is on sale when its `field_sale_type` references a `sale_type` term with a positive `field_discount_percent` and a `field_sale_ends` date that hasn't passed. The sale runs through the end of that day in the site timezone (`system.date` `timezone.default`). A term with no end date counts as ended.

- **`SaleManager`** (`picc_discount.sale_manager`, `src/SaleManager.php`): the single definition of "on sale", used by the offer, the family discount, the Views fields, the checkout notice and cron. `getProductSale()` rolls a product's sessions up to the best sale (highest percentage, then soonest end). `getProductIdsOnSale()` feeds the programs `block_sale` display through `picc_ext_views_query_alter()`.
- **Offer** `picc_sale` (`src/Plugin/Commerce/PromotionOffer/Sale.php`): takes the term's percentage off each on-sale line. The adjustment label is the term name. The "Seasonal Sale" promotion uses the `picc_order_has_sale_item` condition (`src/Plugin/Commerce/Condition/OrderHasSaleItem.php`) and `any` compatibility.
- **Badge**: the `picc_sale_badge` field (`picc_ext/src/Plugin/views/field/SaleBadge.php`) on the `programs` view.
- **Price**: the `picc_sale_price` field (`picc_ext/src/Plugin/views/field/SalePrice.php`) on the `variant_session` view shows the original price struck through, the sale price and a note with the percentage, sale name and end date. The row template shows it in place of the normal price, and the session gets no family discount line while it's on sale. Both prices use `picc_ext_format_price()`. The display carries the term's cache tags and a max-age that ends with the sale.
- **Cron**: `_picc_discount_clear_ended_sales()` in `picc_discount_cron()` invalidates `taxonomy_term:ID` tags for sales that ended since the last run (state key `picc_discount.last_sale_check`), for the anonymous page cache.

## Session listing on the activity page

Each activity product page renders a **Sessions** block listing its variations as cards (date range, capacity, price, register button). The family discounts most sessions share show once, above the cards. `_daisyui_ext_session_discounts()` in the theme finds the most common set of `field_discount_1` to `field_discount_5_up` among the sessions not on sale. A card whose set differs gets "Family discount for this session: ..." or "No family discount for this session." A session on sale doesn't count, and its card says "The sale price replaces the family discount." (picc_discount's `FamilyDiscount` skips sale sessions.) The block is the `variant_session` view (display `block_session`) embedded in `commerce-product--activity--full.html.twig` via `drupal_view()`.

### Product template

`html/themes/custom/daisyui_ext/templates/commerce/commerce-product--activity--full.html.twig` puts the title hero full width, the details in the main column and the sessions in an aside. The aside branches:

1. `registration_opens` set: a "Registration opens @date" box with a **Get an email when registration opens** button (`signup_url`). If the product has sessions, a "Sessions" heading and the sessions view follow, read-only: each card shows "Opens @date" in place of the register button, and there's no sign-in box. The swim test (a product with `swim_test_slot` variations, `swim_test` from the theme preprocess) with no listed sessions gets a "Swim test times" box instead: "We'll post swim test times after camp registration opens." and a link to `signup_url`.
2. Else, if `session_count` is more than 0: the "Sessions" heading. Anonymous visitors (`not logged_in`) get 1 sign-in box with "Log in to register" and "Create an account" above the sessions view. Then the sessions view.
3. Else: a "No sessions are open right now" box with a "Get an email when new sessions are posted." link (`signup_url`) and a contact link.

`daisyui_ext_preprocess_commerce_product()` adds the `user.roles:authenticated` cache context, because the output changes with `logged_in`. It also sets `signup_url` and `session_count` (the number of `variant_session` / `block_session` rows, through `Views::getViewResult()`).

On the session cards, `daisyui_ext_preprocess_views_view_fields()` sets `session_label`, the session title without the program name ("June 28 to July 2, 2027"). On a French page, a session with no French version is named in French by `_picc_registration_session_title($variation, 'fr')`: the French program name and dates, with the description still in English ("Mornings, du 28 juin au 20 août 2027"). The theme checks `function_exists()` first, so it still works without picc_registration. Swim test slots, and titles that don't start with the program name, fall back to the view's date field. Before registration opens it also sets `registration_opens` on each card. The card's cache then carries the product's cache tags, which cron clears at opening, and a max-age that ends at the opening time.

### Account sign-up

The "Create an account" link goes to `user.register` with `?destination=` the product page. picc_ext handles the rest:

- `Routing/RouteSubscriber.php` titles the `user.register` route "Create an account". The `field_name` parts are labelled "First name" and "Last name" (`field.field.user.user.field_name.yml`).
- `picc_ext_register_set_first_login_flag_submit()` sets the `first_login_pending` user data flag. It also stores the destination as `return_to`, after `_picc_ext_return_path()` checks it. Only a path on this site that starts with a single "/" and isn't under `/user` is kept.
- `_picc_ext_replace_welcome_message()` swaps core's "A welcome message with further instructions has been sent" for "Check your email for a link to set your password. Then come back to finish registering."
- `picc_ext_user_form_first_login_redirect_submit()` runs when the new account saves its password. It clears the flag and `return_to`. With a return path, it redirects there with "Your password is set. You can now finish registering." Without one, it goes to `/{langcode}/program`.
- The emails are `register_no_approval_required` and `register_admin_created` in `user.mail.yml`, with French in `config/sync/language/fr/user.mail.yml`. Users sign in with email or username (login_emailusername), so the emails don't show the username.

### Hero

`html/themes/custom/daisyui_ext/templates/field/field--commerce-product--title--activity.html.twig` renders the hero. Its variables come from `daisyui_ext_preprocess_field()` in `daisyui_ext.theme`: `hero_tags` (age range and coaching language), `hero_summary` (the body summary as plain text) and `hero_cta_label` ("See sessions and prices", or "See when registration opens" before the opening date).

### Row template

`html/themes/custom/daisyui_ext/templates/view/views-view-fields--variant-session--block-session.html.twig` handles per-row rendering. Beyond the visible fields, the template also reads 4 preprocess-injected variables: `variation_bundle`, `registration_status`, `spots_remaining` and `spots_held`.

Anonymous visitors see no register button on available rows, because the product template shows the sign-in box. A full row shows the disabled "Session full" button to everyone, or "Full for now" when `spots_held` is TRUE. Logged-in visitors get "Register for this session" (or "Register for this swim test") linking to the webform with `product` and `variation` in the query string.

### Visibility filter

`picc_ext_views_query_alter()` in `html/modules/custom/picc_ext/picc_ext.module` adds the condition from `picc_ext_visible_sessions_condition()`. It keeps a tracked-bundle variation visible if any of these is true:

- `SUM(commerce_stock_transaction.qty) > 0` (positive remaining stock)
- it has at least 1 `activity_registration` or `swim_test_registration` order item in a `completed` or `fulfillment` state order
- it has training groups (`SessionAvailability::groupedSessionsQuery()`). A session with groups has no stock of its own, so it always shows. A group at 0 spots shows it as **Full**.

A sold-out session with real registrations stays on the page (rendered as **Full**). A misconfigured session that was never stocked AND has no registrations stays hidden, so a manager who forgets to set capacity doesn't surface a broken row. Tracked bundles are those not set to `always_in_stock` in `commerce_stock.service_manager.yml`: `activity`, `swim_test_slot` and `giftcard`. Only `activity` and `swim_test_slot` show in this view.

The same hook also limits the `programs` view's `block_sale` display to products with a session on sale. `picc_ext_views_pre_render()` then adds the cache tags `taxonomy_term_list:sale_type`, `commerce_product_variation_list` and `taxonomy_term:TID` for each running sale (from `SaleManager::getActiveSaleTermIds()`), and a max-age until the soonest sale ends. Keep them: editors can embed this block in any page, and without them a cached page keeps an ended sale or misses a new one. picc_discount's cron clears the term tags when a sale ends.

The `variant_session` view itself filters on published status and an end date of today or later (`field_date_range_end_value >= today`). For language, it picks each session and its program in their original language (`default_langcode = 1` on both), and renders each row in the interface language when a translation exists, the original otherwise (`rendering_language`, set on every display, because Views doesn't share it between displays). So French pages list sessions that have no French translation yet, in English, and a translated session shows once.

### Places left

`picc_registration.session_availability` (`src/Service/SessionAvailability.php`) is the one count of places left. The session cards, the check before the form opens and both handlers' submit checks all use it, so they always agree.

- `isTracked()`: TRUE for a session with training groups. Otherwise, the variation's stock service isn't `always_in_stock` and has a checker.
- `committed()`: the stock level from commerce_stock (`getTotalStockLevel()` over active locations). Paid registrations have already taken their places off it. A tracked variation with no stock records has 0.
- `heldInCarts($variation_id, $type, $uid)`: order items of the session's registration type (`activity_registration` or `swim_test_registration`) in `draft` orders. With a uid, it counts only that account's carts.
- `heldByAccount($variation, $uid)`: places in 1 account's own cart. The form uses it to tell a family their cart holds the last place.
- `placesLeft($variation)`: for a session with training groups, see [Training groups](#training-groups). Otherwise `committed - heldInCarts`, never below 0, or NULL when untracked. It counts every cart, the family's own included, so the cards, the form check and the submit check give the same answer. Counting the family's own cart stops a family adding a 2nd child to the last place.
- `status($variation, $threshold)`: `status` (`available`, `low` or `full`), `spots_remaining`, and `held`, which is TRUE when the session is full only because of carts (`committed > 0`, or for a session with groups, a group's limit minus its paid registrations is above 0 in every group).

#### Training groups

Sprint sessions that share coaches take their places from training groups instead of stock. A training group is a `training_group` taxonomy term (translatable name) with `field_spots` (integer, not translatable). A session picks its groups in `field_training_groups` (checkboxes, any number, on the `activity` variation). `SessionAvailability::GROUPS_FIELD` and `SPOTS_FIELD` name them. Camps, Regatta Ready, swim tests, adult sprint, masters and the winter sprint running now have no group and use stock as before.

- `groupIds($variation)`: the session's group term ids, or an empty array for a session that uses stock.
- `groupCounts($group_id)`: `limit` (the group's spots, 0 when the term is gone, so its sessions show as full), `paid` (registrations in orders that aren't `draft` or `canceled`) and `held` (registrations in `draft` orders). It counts `activity_registration` order items across every session that uses the group.
- `registrationCount($variation)`: the session's registrations in orders that aren't canceled, carts included.
- `groupedSessionsQuery()`: a query for every session with a group. picc_ext uses it to keep those sessions visible.
- `sessionIds($group_ids)`: every session that uses the groups. It reads the field table, not an entity query, so a session in the Trash still counts its registrations.
- A group's places left are `limit - paid - held`. Each registration takes 1 place in every group its session picks, and the session's places left are the lowest among its groups, never below 0.
- Draft carts count until they expire (1 day, as for stock). A canceled order, or an order item deleted from an order, frees the place. A refund done only in Stripe doesn't.
- The groups don't check ages. `field_age_min` and `field_maximum_age` on each session still decide who can register.

In `picc_registration_commerce_product_variation_presave()`, `_picc_registration_training_groups_stock()` sets `commerce_stock_always_in_stock` to TRUE on a session with a group, so commerce_stock never blocks it or records stock for it. When the last group is removed, it sets it back to FALSE and the session counts its own stock again. `picc_registration_form_commerce_product_variation_form_alter()` hides `field_capacity` with `#states` while any group box is ticked.

`_picc_registration_training_groups_validate()` refuses to remove a group from a session with registrations (`registrationCount()`, carts or paid): "This session has registrations or unpaid carts, so its training groups can't be removed. You can add a group. To remove one, cancel the registrations first. Unpaid carts expire after 1 day." Removing it would free the spots those registrations took, and a later cancel would give back a spot the group never lost. Adding a group is allowed.

When a registration changes, `_picc_registration_clear_session_cards()` also invalidates the cards of every session in the same groups. `_picc_registration_clear_group_cards()` does the same when a group changes (`picc_registration_taxonomy_term_update()`), when it's deleted (`picc_registration_taxonomy_term_predelete()`, while sessions still point at it) and when a session moves to another group. Commerce managers can create and edit `training_group` terms, but not delete them.

Not built yet: a group end date, the full-year "Registration closes" date and a coach list per group, planned before full year goes on sale in August 2027.

Card caches only know about the variation, so `_picc_registration_clear_session_cards()` invalidates `commerce_product_variation:ID` when a registration order item is inserted or deleted, and when an order changes state (`hook_commerce_order_item_insert`, `_delete` and `hook_commerce_order_update`).

### Status computation

`picc_registration_views_post_execute()` loads the view's variations and stores `SessionAvailability::status()` for each in a static cache. `picc_registration_preprocess_views_view_fields()` exposes `registration_status`, `spots_remaining` and `spots_held` to the row template.

The statuses:

| Places left | Status | Display |
|---|---|---|
| `> PICC_REGISTRATION_LOW_STOCK_THRESHOLD` | `available` | Capacity line + active register button |
| `1` to `PICC_REGISTRATION_LOW_STOCK_THRESHOLD` | `low` | Capacity line + warning badge "Almost full" + active register button |
| `0`, places taken by paid registrations | `full` | Red badge "Full" (replaces capacity line) + disabled "Session full" button |
| `0`, last places in draft carts, any account's (`held`) | `full` | Disabled "Full for now" button and "Some places are in carts that haven't been checked out yet. Check back tomorrow." |

A family whose own cart holds the last places also sees "Full for now" on the card. The form tells them to check out.

### Hardcoded threshold

`PICC_REGISTRATION_LOW_STOCK_THRESHOLD = 3` is a module-level `const` at the top of `picc_registration.module`. To change the spots-remaining cutoff for the "Almost full" badge, edit that constant and `drush cr`. There's no admin UI for this yet. See GitHub issue [#38](https://github.com/CraigClark/paddlewithus.ca/issues/38) for the deferred follow-up to expose it as a config form.

### Accessible disabled buttons

DaisyUI's default `:disabled` styling washes button text below WCAG AA contrast. `daisyui_ext/css/base/base.pcss` overrides `.btn:disabled / .btn[disabled] / .btn-disabled` (matching DaisyUI's `:not(.btn-link, .btn-ghost)` specificity, including a `--btn-fg` reset) to use a solid `--color-base-300` background with full-contrast `--color-base-content` text and a `not-allowed` cursor. This is global: every disabled `.btn` on the site uses the accessible styling. Style changes require `npm run build` in `html/themes/custom/daisyui_ext/`.

## Program cards

The `programs` view (`config/sync/views.view.programs.yml`, page at `/program`) lists activity products as cards. `picc_registration_views_post_execute()` calls `_picc_registration_program_summaries()`, which stores per product: lowest price, session count, first start date and last end date. `picc_registration_preprocess_views_view_fields()` passes it to the template as `program_summary`. `daisyui_ext_preprocess_views_view_fields()` formats `program_price` and `program_dates` for `views-view-fields--programs.html.twig`.

Prices: `picc_ext_format_price()` in `picc_ext.module` formats every displayed program and session price, and the sale prices, with Commerce's currency formatter in the page's language. Whole dollars have no cents. English: "$325", "$307.50". French: "325 $", "307,50 $". The Canadian dollar's French translation (`language/fr/commerce_price.commerce_currency.CAD.yml`) keeps the "$" symbol: Commerce's French default is "$CA". Dates: `_picc_registration_date_range()` in `picc_registration.module`, the same wording as the session titles ("June 28 to August 20, 2027", "du 28 juin au 20 août 2027").

Every display picks each program in its original language (`default_langcode = 1`) and renders it in the interface language (`rendering_language`, set on each display). French pages list programs that have no French translation yet, in English, linked as `/fr/product/ID` until they get a French alias. A translated program shows once.

Card blocks: `block_camps` (program type 107 Summer camp, or Mini Canoe, product 7), `block_sprint` (type 108 Sprint, audience not Adult), `block_adults` (audience Adult) and `block_sale` (programs on sale).

Order, then product ID within it:

- `page_1` (`/program`): the program type term's weight, so the groups follow the Activity type vocabulary order (Summer camp, then Sprint program, then the rest). Inside a group: the Season term's weight, then `field_display_order`, then title. The view groups on the program type's term ID (`rendered: false`), so a program with no French translation joins its French group. `daisyui_ext_preprocess_views_view_unformatted()` names each group from the term in the page's language, because Views takes the heading from the group's first program.
- `block_sprint`: the Season term's weight (`field_season`), for training-year order: Fall, Winter, Spring, Summer, All year.
- `block_adults`: the program's `field_display_order` number.
- `block_camps`, `block_card` and `block_sale`: product ID only.

These 3 sorts use picc_registration's `picc_empty_last` sort plugin (`EmptyLast`), added in `picc_registration.views.inc` as `weight_empty_last` on taxonomy terms and `field_display_order_empty_last` on programs. MySQL puts empty values first in an ascending sort. The plugin puts them last, so a program with no season, type or number goes to the end. The term relationships aren't required, and the displays use DISTINCT, because the term has a row per language.

`picc_registration_views_pre_render()` adds the `commerce_product_variation_list` cache tag to the programs view, so a change to a session's price, date or status clears the cached page.

The cards ignore `field_registration_opens`. They count every published activity session, including ones that have ended, so ended sessions must be unpublished (see [activity-deployment.md](activity-deployment.md#setting-up-a-new-season)).

## Participant roster view

File: `config/sync/views.view.registration.yml`

Display `page_1`:
- Path: `participants/roster`
- Access: roles `coach`, `commerce_manager`
- Menu: main menu, title "Participants"
- Base entity: `commerce_order_item`
- Relationships: `field_participant` → profile, `commerce_product_variation`, `order_id`

Filters:
- `type = activity_registration`
- `state = completed` (via state_machine_state filter on order)
- `default_langcode = 1` (on the variation): the session's original language, so English-only sessions show on `/fr` and a translated session gives 1 row per registration. Each display renders in the interface language (`rendering_language`). The program heading follows the session's translation, so on `/fr` a program with only some sessions translated shows under both its English and French names until the rest are translated.

Exposed filters: program (selective), session (selective), Name (`field_name` full text on the participant profile), with Better Exposed Filters.

Fields:
- Participant name (linked to profile)
- `participant_status_icons` (custom plugin from picc_ext): pool, medical, photo icons
- Hidden fields used in header grouping: program title, session description, date range

Display `data_export_1`: CSV export at `participants/roster/export.csv`. The `filename` option names the download `YYYY-MM-DD-picc-participant-roster.csv`.

## Emails

3 `commerce_email` configs fire on `order_placed`, all filtered to `variation_types: [activity]`:

1. **`receipt.yml`**: to the customer. HTML table with order details, total, `[commerce_order:order_items_formatted]` token showing each participant.
2. **`notify_picc.yml`**: to `[site:contact-mail]` (the contact email in Basic site settings, defined in `picc_ext`). Same format, plus a checklist of what the customer received.
3. **`registration.yml`**: to the customer. Registration package with embedded policy PDFs (waiver, concussion policy, code of conduct, swim test policy) via node references.

All 3 are French-translatable via `config/sync/language/fr/commerce_email.commerce_email.*.yml`.

The `[commerce_order:order_items_formatted]` token is custom, defined in `picc_registration_token_info()` + `picc_registration_tokens()`. Renders each order item as "**Participant Name**: Activity Title" on separate lines, with a deduplication check so the name isn't shown twice when the title already contains it.

## Hooks in picc_registration.module related to activity registration

- **`picc_registration_workflows_alter()`**: adds a `completed → canceled` transition to `order_default`, letting commerce manager cancel completed orders.
- **`picc_registration_form_alter()`** (checkout branch): pre-populates billing address from the user account's `field_address` during checkout.
- **`picc_registration_form_views_form_commerce_cart_form_default_alter()`**: removes "Update cart" button, adds "Register for more activities" link on the cart page. The theme (`daisyui_ext_form_views_form_commerce_cart_form_default_alter()`) styles that link as an outline button and **Checkout** as the primary button, so Checkout is the main action.
- **`picc_registration_commerce_product_presave()`**: auto-assigns the default store when none is set.
- **`picc_registration_webform_submission_validate()`**: blocks registration for a session that has ended.
- **`picc_registration_token_info()` / `picc_registration_tokens()`**: defines the `[commerce_order:order_items_formatted]` token.
- **`picc_registration_preprocess_commerce_product()`**: sets `registration_opens` and the cache max-age until opening.
- **`picc_registration_commerce_product_variation_insert()` / `_update()` / `_delete()`**: sync the product age range.
- **`picc_registration_views_post_execute()`**: session status for `variant_session`, program summaries for `programs`.
- **`picc_registration_preprocess_views_view_fields()`**: passes `variation_bundle`, `registration_status`, `spots_remaining` and `spots_held` to session rows, and `program_summary` to program cards.
- **`picc_registration_views_pre_render()`**: adds the `commerce_product_variation_list` cache tag to the `programs` view.
- **`picc_registration_auto_entitylabel_label_alter()`**: builds activity session titles with `_picc_registration_session_title()`. See [Variation type](#variation-type-activity).
- **`picc_registration_commerce_product_variation_presave()`**: rebuilds the title of every translation of an activity session, and forces swim test slots to $0 CAD.
- **`picc_registration_commerce_order_item_insert()` / `_delete()`, `picc_registration_commerce_order_update()`**: clear the session card cache when a registration enters or leaves a cart, or its order changes state (`_picc_registration_clear_session_cards()`).
- **`picc_registration_cron()`**: among other jobs, calls `_picc_registration_clear_opened_products()` (state key `picc_registration.opened_products`).

## picc_sku auto-generated SKUs

File: `html/modules/custom/picc_sku/picc_sku.module`

- `hook_form_alter()` on variation forms pre-fills the SKU with `ACT-<8 hex chars>` (hash of microtime + random int). Loops until unique.
- `hook_entity_presave()` safety net: fills SKU if still empty (for API/import cases).
- SKU field is hidden from the form completely.
- Applies to every variation bundle (`activity`, `swim_test_slot`, `giftcard`, `default`). The prefix is always `ACT-`.

## Preventing duplicate registrations

2 layers in `PiccRegistrationHandler::createCommerceOrder()`:
1. **Already in cart**: checks the user's draft cart for the same participant+variation. Skipped with status message.
2. **Already in completed order**: `isInCompletedOrder()` queries all order items for the participant+variation, checks if any are in `completed` or `fulfillment` state. Skipped with warning message.

## Main files

### Module
- `html/modules/custom/picc_registration/picc_registration.module`
- `html/modules/custom/picc_registration/src/Plugin/WebformHandler/PiccRegistrationHandler.php`
- `html/modules/custom/picc_registration/src/Plugin/WebformHandler/BookingFormTrait.php`: the check and summary before the form opens, shared with the swim test handler
- `html/modules/custom/picc_registration/src/Service/SessionAvailability.php`: places left
- `html/modules/custom/picc_discount/src/Plugin/Commerce/PromotionOffer/FamilyDiscount.php`
- `html/modules/custom/picc_discount/src/Plugin/Commerce/PromotionOffer/Sale.php`
- `html/modules/custom/picc_discount/src/Plugin/Commerce/Condition/OrderHasSaleItem.php`
- `html/modules/custom/picc_discount/src/SaleManager.php`
- `html/modules/custom/picc_discount/picc_discount.install` and `picc_discount.module`
- `html/modules/custom/picc_ext/picc_ext.module` (`picc_ext_views_query_alter()`)
- `html/modules/custom/picc_ext/src/Plugin/views/field/SaleBadge.php`
- `html/modules/custom/picc_ext/src/Plugin/views/field/SalePrice.php`
- `html/modules/custom/picc_sku/picc_sku.module`

### Config
- `commerce_product.commerce_product_type.activity.yml`
- `commerce_product.commerce_product_variation_type.activity.yml`
- `commerce_order.commerce_order_item_type.activity_registration.yml`
- `webform.webform.program_registration.yml`
- `views.view.registration.yml`: participant roster
- `views.view.variant_session.yml`: session listing on product pages
- `views.view.programs.yml`: program cards
- `views.view.participants.yml`: entity checkboxes for the registration webform
- `commerce_email.commerce_email.receipt.yml`
- `commerce_email.commerce_email.notify_picc.yml`
- `commerce_email.commerce_email.registration.yml`
- `commerce_checkout.commerce_checkout_flow.default.yml`
- `commerce_stripe.settings.yml`
- `commerce_stock.service_manager.yml`: maps activity, swim test slot and gift card variations to `local_stock`
- `metatag.metatag_defaults.commerce_product.yml`: description, Open Graph and Twitter descriptions from `[commerce_product:body:summary]`
- Field configs: `field.field.commerce_product.activity.*.yml`, `field.field.commerce_product_variation.activity.*.yml`, `field.field.commerce_order_item.activity_registration.*.yml`, `field.field.taxonomy_term.sale_type.*.yml`

### Theme
- `html/themes/custom/daisyui_ext/daisyui_ext.theme`: `hero_tags`, `hero_summary`, `hero_cta_label`, the `user.roles:authenticated` cache context on products, program card formatting, and `show_register` (hides the header Register link on the cart, checkout and registration forms)
- `html/themes/custom/daisyui_ext/templates/commerce/commerce-product--activity--full.html.twig`
- `html/themes/custom/daisyui_ext/templates/field/field--commerce-product--title--activity.html.twig`
- `html/themes/custom/daisyui_ext/templates/view/views-view-fields--variant-session--block-session.html.twig`
- `html/themes/custom/daisyui_ext/templates/view/views-view-fields--programs.html.twig`
- `html/themes/custom/daisyui_ext/templates/view/views-view-fields--registration.html.twig`
- `html/themes/custom/daisyui_ext/templates/view/views-view-grouping--registration.html.twig`
- `html/themes/custom/daisyui_ext/templates/view/views-view-unformatted--registration.html.twig`

### Related (shared with swim tests)
- `views.view.variant_session.yml`: uses `variation_bundle` from `picc_registration_preprocess_views_view_fields()` to pick the right webform link.
- `ParticipantStatusIcons` plugin in `picc_ext`: renders the icons on the roster.
