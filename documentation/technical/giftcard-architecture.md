# Gift cards: architecture, testing and deployment

Gift cards are built on the contrib module `commerce_giftcard` (2.0.0) plus our own `picc_giftcard` module. We don't patch the contrib module. Everything we change goes through hooks, an order processor and an event subscriber.

## What does what

| Piece | Provided by |
|---|---|
| Gift card entity, balance, transaction log, admin list | `commerce_giftcard` |
| Gift card box at checkout (`commerce_giftcard_redemption` pane, sidebar, multiple cards allowed) | `commerce_giftcard` |
| Creating cards when an order is placed (`commerce_order.place.pre_transition`) | `commerce_giftcard` |
| To, From and message fields, copied to the card after the order is placed | `picc_giftcard` |
| Gift card email with one PDF per card | `picc_giftcard` |
| PDF card and backup print page | `picc_giftcard` + `dompdf/dompdf` |
| Login required to buy | `picc_giftcard` |
| Safety checks (disabled cards, no discounts on gift cards, no paying for gift cards with gift cards) | `picc_giftcard` |
| Stock cap per amount | `commerce_stock` (`field_capacity`, `local_stock`) |

## Data model

- Product type `giftcard`, one product. Its URL alias comes from Pathauto: `/gift-cards/[title]` in English, `/cartes-cadeaux/[title]` in French (patterns `giftcard_en` and `giftcard_fr`). Title and body are translatable.
- Variation type `giftcard` with the `commerce_giftcard_purchaseable` trait. One variation per amount. Fields: `price`, `commerce_giftcard_amount` (hidden, copied from the price), `commerce_giftcard_type` (`standard`), `field_capacity` (stock).
- Order item type `giftcard_purchase`: `field_recipient_name`, `field_from_name`, `field_giftcard_message`.
- Gift card type `standard` (12-character codes), with the same 3 fields.
- Club notifications: `notify_picc` fires for `activity` variations only. `notify_picc_giftcard` is the gift card version, with no policy list and no codes.

## Flows

**Buying.** The product page uses the standard add to cart form (`add_to_cart` form mode of `giftcard_purchase`). Anonymous users see a "Log in or create account to buy" button instead. Checkout is the normal flow. When the order is placed, `commerce_giftcard` creates one card per unit and logs a "Bought" transaction that points at the order item. `GiftcardOrderSubscriber` (`place.post_transition`, priority -100) finds the cards through that transaction, copies the 3 fields onto them and calls `GiftcardMailer::sendForOrder()`. Email failures are logged and never stop the order.

**Redeeming.** The recipient enters the code in the checkout sidebar. `_picc_giftcard_clean_code_input()` runs first: it trims, removes spaces and dashes, upper-cases, and turns 0 into O and 1 into I (generated codes never contain 0 or 1). If someone types a gift card code into the coupon box (it sits right above the gift card box), `_picc_giftcard_coupon_is_giftcard()` replaces "The provided coupon code is invalid" with a message pointing to the gift card box. Real coupon codes are checked first and left alone.

`GiftcardGuardProcessor` (order processor, priority -990, just before `commerce_giftcard`'s at -1000) then:

- removes disabled cards from the order (contrib issue 3620707),
- removes all cards from an order that buys a gift card,
- strips promotion adjustments from gift card lines, including "display inclusive" ones that also lower the unit price.

**Codes.** `picc_giftcard_commerce_giftcard_presave()` normalizes every code on save, so stored codes and typed codes always match (contrib issue 3620718). Codes are shown in groups of 4 (`ABCD-EFGH-JKMN`).

**Printing.** `GiftcardCardBuilder` renders `picc-giftcard-card.html.twig` (one Letter page, card on the top half) to HTML for the print page and to PDF with dompdf. dompdf only handles simple CSS, so the template uses tables and fixed sizes. Images are inlined as data URIs, so dompdf never fetches anything. dompdf's font cache and temp files go to `temporary://picc_giftcard_pdf`, not `vendor/` (its default), because `vendor/` can be read-only on servers. The card text is bilingual: the template calls `t()` with an explicit `langcode` for each language, and short words use the `picc_giftcard` context so they don't pick up core translations ("From" would otherwise be "A partir de").

**Amounts.** `GiftcardCardBuilder::formatAmount()` formats every gift card amount: on the card, in the emails, on the account page and in the cart. It uses Commerce's currency formatter (`commerce_price.currency_formatter`) with the language as its `locale` option, so 1 request can print "$250" and "250 $" on the same card. The "$" is the Canadian dollar's symbol in config, in both languages. Cents show when there are any. They always show for the order total in the email, the "You pay" price on the gift card page, and the balance, used and left amounts at checkout. The account page and the card show cents only when there are any.

**Card graphic** lives in State (`picc_giftcard.graphic_fid`), not config, so a deploy never overwrites what an admin chose on the live site. `hook_install()` sets the holly as the starting graphic. **The contact email** on the card is the site's contact email (`[site:contact-mail]`, from **Configuration > System > Basic site settings**), read by `GiftcardCardBuilder::getContactEmail()`. The old `picc_giftcard.contact_email` State value is deleted by `picc_giftcard_update_10002()`.

**Gift card type delete.** `picc_giftcard_commerce_giftcard_type_access()` forbids deleting a type that any variation or card uses (contrib issue 3620714). The type's edit page explains why.

**Reporting.** `picc_giftcard.views.inc` adds two Views relationships on gift card transactions: to the order a redemption paid for, and to the order item that bought the card (contrib issue 3518916). The report itself waits on the bookkeeper.

## Checkout and account changes (November 25, 2026, from the site owner's review)

- **Gift card box.** Framed box with a heading and "You can use more than one card". Lists the person's own cards with money left (cards they've redeemed before, from `GiftcardLookup::usableBy()`). Each listed card has a "Use this card" button (`_picc_giftcard_use_card_submit()`, same AJAX refresh as the module's own button, only accepts cards from `usableBy()` for the order's customer). The list hides once the order total is $0. Cards they bought for others are never listed. Applied cards show what this order uses and what's left. The button changes to "Redeem another gift card". Built in `_picc_giftcard_build_redemption_box()`. The list lives inside the inline form so it redraws after AJAX, and the order is reloaded because the checkout form holds an older copy.
- **Coupon box.** Label changed to "Discount code" with a line saying gift card codes go in the gift card box.
- **Review step.** Both boxes are hidden. The order summary shows what was applied, and "Go back" lets people change it.
- **Product page.** Variation price is hidden from the injected fields. "You pay $225.00" shows under the amount only when the price and the card value differ.
- **Account tab.** `/user/{user}/gift-cards`: cards used (with balance) and cards bought (with print link).
- **Language.** The email and PDF lead with the language the order was placed in (current interface language at placement), the other language second and smaller. The print page and PDF download use the current page language.
- **Email layout.** Matches the order receipt: blue header, grey order box, each card in a framed block. Inline styles only, passed as `Markup` because `#markup` filtering strips `style` attributes.

## Bug report fixes (November 25, 2026)

From a gift card bug report. Summary of what changed and where:

- **Mixed orders.** Gift cards can pay for everything except gift card lines. `GiftcardGuardProcessor` no longer removes cards from orders that buy a gift card. `GiftcardCapProcessor` (priority -1010, after commerce_giftcard) trims the gift card adjustments so they cover at most the order total minus the gift card lines (`GiftcardOrderHelper::coverableByCards()`). The box explains it. Gift-card-only orders show "Gift cards can't be used to buy gift cards" with no code field.
- **Signed print links.** `/gift-card/{id}/print/{token}` and `/pdf/{token}` open for anyone with the link. The token is an HMAC of the card ID and code with the private key and hash salt (`GiftcardCardBuilder::signedToken()`). The email uses it, so forwarded emails work.
- **Transactions.** `picc_giftcard_commerce_giftcard_transaction_presave()` records the logged-in user on every new transaction. The Owner field is hidden on Add transaction, and Comment is required. "Used on order with id N" is rewritten to the order number after placement (`GiftcardOrderSubscriber::renameUsageNotes()`).
- **Refund tab off.** `GiftcardRouteSubscriber` sets `commerce_giftcard.refund_form` to `_access: FALSE`. Use Add transaction.
- **Issued transactions.** Cards created with a balance (Add gift card, Generate) start at $0, and an "Issued" transaction adds the balance, with the Complimentary reason in the comment.
- **Cancelled orders.** `GiftcardOrderSubscriber::onCancel()` returns what each card still has taken off by the order, as "Returned: order N cancelled." It also turns off any card the order bought (`turnOffCardsBought()`), with a note saying how much was on it.
- **Card history.** `picc_giftcard_commerce_giftcard_update()` adds a $0 transaction when a card is turned on or off, changes owner, or has To, From or Message changed by hand.
- **Card form.** The code is cleaned before the duplicate check. Stores is hidden. Code, balance and owner are locked on existing cards without `delete gift cards`.
- **Amounts.** The variation form requires a price above $0 and a card value, and warns if the price is more than the value.
- **Plain-language checkout messages.** `_picc_giftcard_clean_code_input()` checks the code before commerce_giftcard does and sets friendlier errors (wrong code, $0 left, turned off, already on this order). When the order is fully paid, the code field is replaced by a note.
- **Review reminder.** `_picc_giftcard_review_reminder()` links back to the first step if no card is used or the person has a card with money left.
- **Club notification.** `notify_picc` is programs only again. `notify_picc_giftcard` is the gift card version, with no policy list and no codes.
- **Cart.** The Name column shows "For Sam" on gift card lines (`picc_giftcard_preprocess_views_view_table()`; the cart view is built on the order, so the order item comes from the Item field's relationship). The 24-hour hold note is hidden for gift-card-only carts.
- **Admin list.** Search cleans the code and matches "contains" (`picc_giftcard_views_pre_build()`). Codes show with dashes.
- **Other:** plain-text order line titles (no `&#039;`), the order summary label is translated when shown, emoji are stripped from the PDF only, disabled cards show as turned off on the account tab, the send log records the address, generated cards are owned by whoever generated them, the complete page mentions the email, and "Gift cards" is in the My account menu (`/user/gift-cards`).

## Sales

Commerce products aren't revisionable, so content moderation and Scheduled Transitions can't be used. Gift card amounts use `picc_discount`'s sales instead: `field_sale_type` on the variation points to a `sale_type` term with a percentage and last day.

- A card is always worth its price. `commerce_giftcard_amount` is hidden on the form and copied from the price on presave. If it were empty, commerce_giftcard would use the discounted price.
- `GiftcardGuardProcessor` keeps a promotion adjustment only if its promotion uses the `picc_sale` offer. It strips all the others.
- The extra field `picc_giftcard_sale` on the product display shows the sale prices. It and the add to cart form expire with the sale (max-age).
- The anonymous page cache ignores max-age, so `_picc_discount_clear_ended_sales()` invalidates the term's cache tag on the first cron run after a sale ends.
- The "Sessions registered at a sale price are non-refundable" notice (`picc_ext`) ignores gift card lines.
- Orders refresh at most every 300 seconds, so a cart open at midnight can keep the sale price for up to 5 minutes.

## Complimentary cards

Second gift card type, `complimentary`, for cards the club gives away. Fields: To, From, Message, `field_complimentary_reason` (list, required: raffle_prize, volunteer_thank_you, other) and `field_complimentary_note`. There's deliberately no donor option: the club can't give gifts in return for donations.

Each type has a third-party setting `picc_giftcard.sellable` ("Can be sold on the site", schema in `config/schema/picc_giftcard.schema.yml`). Standard is sellable, Complimentary isn't, new types default to not sellable. Enforced by:

- `PiccSellableGiftcardType` constraint on the variation's `commerce_giftcard_type` field (added in `picc_giftcard_entity_bundle_field_info_alter()`).
- `picc_giftcard_options_list_alter()`, so the Type select only lists sellable types.
- `_picc_giftcard_add_to_cart_require_sellable()`, a backstop on the add to cart form.

The Generate form gets Reason and Note (shown for Complimentary) and its submit is replaced with the same batch plus those 2 values (`_picc_giftcard_generate_submit()`).

## Permissions

Commerce managers have `administer commerce_giftcard` (the module's only permission that covers editing cards and adding transactions). That permission also allows deleting, so `picc_giftcard_commerce_giftcard_access()` forbids `delete` unless the user also has `delete gift cards` (defined in `picc_giftcard.permissions.yml`, not granted to any role, so only administrators have it). This covers the per-card delete form and the bulk delete form.

To protect the audit trail, users without `delete gift cards` also can't update or delete gift card transactions (`picc_giftcard_commerce_giftcard_transaction_access()`), and on an existing card's edit form the balance and code are locked (`picc_giftcard_form_commerce_giftcard_form_alter()`). Balance changes go through Add transaction. Commerce managers can delete the gift card product (`delete any giftcard commerce_product`). Orders and cards bought from it remain.

## Routes

| Path | Who | What |
|---|---|---|
| `/gift-card/{id}/print` | card owner, gift card admins | Print page |
| `/gift-card/{id}/pdf` | card owner, gift card admins | PDF download |
| `/admin/commerce/giftcards/{id}/send` | `administer commerce_giftcard` | Send the gift card email to any address |
| `/admin/commerce/config/giftcard-card` | `administer commerce_giftcard` | Gift card design: the card graphic |
| `/user/{user}/gift-cards` | the account owner, gift card admins | Gift cards used and bought |
| `/user/gift-cards` | logged in | Redirects to your own Gift cards tab (My account menu) |
| `/gift-card/{id}/print/{token}` | anyone with the signed link | Print page from the email |
| `/gift-card/{id}/pdf/{token}` | anyone with the signed link | PDF from the email |

## Key files

- `html/modules/custom/picc_giftcard/picc_giftcard.module`: hooks (code cleanup, login gate, checkout alters, delete guard, operations, cart link)
- `picc_giftcard.install`: install (starting graphic) and update hooks
- `picc_giftcard.views.inc`: the 2 reporting relationships
- `picc_giftcard.routing.yml`, `.links.menu.yml`, `.links.task.yml`, `.permissions.yml` (`delete gift cards`), `.services.yml`, `.libraries.yml`, `css/giftcard.css`
- `config/schema/picc_giftcard.schema.yml`: the `sellable` third-party setting
- `src/OrderProcessor/GiftcardGuardProcessor.php`, `src/OrderProcessor/GiftcardCapProcessor.php`
- `src/EventSubscriber/GiftcardOrderSubscriber.php`
- `src/GiftcardMailer.php`, `src/GiftcardCardBuilder.php`, `src/GiftcardCode.php`, `src/GiftcardLookup.php`, `src/GiftcardOrderHelper.php`
- `src/Controller/GiftcardPrintController.php`, `src/Controller/GiftcardAccountController.php`
- `src/Form/GiftcardSendForm.php`, `src/Form/GiftcardSettingsForm.php`
- `src/Routing/GiftcardRouteSubscriber.php`: turns off the refund tab
- `src/Plugin/EntityReferenceSelection/GiftcardSelection.php`
- `src/Plugin/Validation/Constraint/SellableGiftcardTypeConstraint.php` and its validator
- `templates/picc-giftcard-card.html.twig`
- `images/logo.png`, `images/holly.png` (converted from SVG with `rsvg-convert`, since dompdf's SVG support is weak)
- French strings: `picc_registration/translations/fr.po` (section "Gift cards"), imported by the `picc_registration` translation update hooks (`_picc_registration_import_translations()`, latest `picc_registration_update_10030()`, see [French translations](translations.md))

## Gotchas

- **symfony_mailer 2.x phases.** Addresses can only be set in the init phase. Subject, body and attachments must be set in a build callback (`$email->addCallback(...)`). Setting them directly throws a `LogicException`.
- **commerce_email doesn't fire from drush.** It registers its listeners on the kernel request event. Scripts that place orders won't send the club notification. The gift card email (ours) does send from drush.
- **Only administrators can edit a card's balance directly** on its edit form. Users without `delete gift cards`, commerce managers included, see it locked. A direct edit skips the transaction log, so use "Add transaction" instead (the admin guide says so).
- **Order-level fixed discounts** (for example "$100 off the order") are split across lines. The gift card share is removed, so the buyer gets less than the full discount on a mixed order.

## Testing

### Automated tests

Run them from the project root:

```
scripts/test-giftcards.sh
scripts/test-giftcards.sh --filter Cancel
```

The script runs PHPUnit inside ddev against a throwaway SQLite database in `/tmp`. Never point `SIMPLETEST_DB` at the site's MariaDB database. The full run takes about 2 minutes. Core and contrib print a long list of deprecation notices, which the script hides. `SHOW_DEPRECATIONS=1` shows them.

Kernel tests in `tests/src/Kernel` (no browser):

- `GiftcardKernelTestBase` imports the gift card types, the `giftcard_purchase` order item type, the `giftcard` product and variation types and the card fields straight from `config/sync`. The tests use the real config, so a config change that breaks the code breaks a test.
- The test module `tests/modules/picc_giftcard_test` lets completed orders be cancelled, like `picc_registration` does on the site. It also swaps the mailer for `RecordingMailer`, which records each gift card email. The order subscriber catches mail errors, so without it a broken send would pass silently.
- `GiftcardOrderTest`: cards don't pay for gift card lines (one card, two cards, gift-card-only orders). Disabled cards drop off. Promotions are removed from gift card lines. Placing an order makes the cards, copies To, From and the message, sends one email and renames "Used on order" to the order number. A card's value follows its price. A card bought on sale still gets the full value. A sale applies on its last day and not the day after, and other promotions are still removed. Cancelling returns card money once, even if run twice, and turns off the cards the order bought with one history line.
- `GiftcardAuditTrailTest`: commerce managers can't delete cards or change or delete transactions. A type in use can't be deleted. Transactions record the logged-in user. Hand-made cards get an "Issued" transaction, with the reason for Complimentary cards. Card edits are logged as $0 transactions. Codes are cleaned on save. Add transaction finds a card by its code with dashes.
- `GiftcardCardTest`: the signed print token only works for its card and stops working when the code changes. The HTML and PDF build in English and French with no graphic. Complimentary can't be put on sale. Amounts print as "$250" and "250 $" (French spacing), with cents only when asked or when there are any.

Unit test `tests/src/Unit/GiftcardCodeTest.php` covers code cleanup and formatting.

Each check was confirmed to fail when the code it covers is broken on purpose (November 25, 2026).

Not covered by automated tests, so test these by hand after changes: the checkout gift card box and its buttons, the "Discount code" field catching gift card codes, the add to cart form (login gate, "You pay", message limit), the cart's "For Sam" line and "Buy another gift card" link, the account tab, the print page access, the email layout and the admin forms.

### Manual scenarios

Checked on ddev, November 24, 2026:

1. Buy 3 cards on one order: 3 cards, To/From/message copied, one email with 3 PDFs.
2. $400 program with a $250 card: total $150.
3. Same order with a $250 and a $500 card: total $0, $500 card used for $150.
4. Disable a card that's on a cart: it drops off.
5. Order that buys a gift card: cards pay for the other lines only. Before the bug report round, the card was removed.
6. 3 promotion types (order %, item % display inclusive, order fixed) on a cart with gift cards: gift card lines stay at full price.
7. Browser: $0 checkout paid fully by a gift card, code typed with extra spaces and in lower case, for example ` abcd efgh-ij2k `. Order completes, no payment step, balance drops.
8. Print page: owner and admin allowed, other user and anonymous denied.
9. Gift card type delete: denied while in use, warning shown.
10. Sold out amount: add to cart button becomes a disabled "Out of stock".
11. Admin "Send email" in French.

Not tested: a real Stripe payment for a gift card, and the club notification firing from a real placed gift card order (it was triggered by hand from drush) (the browser test stopped before card entry), and the guest checkout block end to end (anonymous users can't reach the add to cart form, so the backstop only matters if a gift card gets into an anonymous cart some other way).

## Deployment

1. `composer install` (adds `drupal/commerce_giftcard` and `dompdf/dompdf`).
2. `drush cim -y` (installs `commerce_giftcard` and `picc_giftcard`, the gift card types, fields, checkout pane, permissions).
3. `drush updb -y` (imports the French strings).
4. `drush cr`.
5. Create the "Gift cards" product, its amounts and stock (see the user guide). Products are content, not config.
6. Add the French translation of the product and a French URL alias.
7. Add a menu link to the gift card product.
8. After the first real sale, check **Reports > Recent log messages** for `picc_giftcard` errors, and confirm the buyer got the PDF. If the PDF can't be built, the email still goes out without it and the error is only in the log.
