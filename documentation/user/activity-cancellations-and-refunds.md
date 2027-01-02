# Cancellations and refunds

Commerce manager handles all cancellations. Parents cannot self-cancel.

## Cancelling an order

1. The parent asks to cancel, by email to the club's contact email or through the contact page at `/contact-us`.
2. Commerce manager opens `/admin/commerce/orders`.
3. Finds the order (filter by customer email or order number).
4. Opens the order.
5. Clicks **Cancel order** (available on Completed orders thanks to the custom workflow transition).
6. Confirms the cancellation.

## What happens on cancellation

- Order state → `canceled`.
- Commerce Stock automatically returns the capacity (seat becomes available for someone else).
- For a sprint session with training groups, the spot goes back to its group, so every session in that group gets it. See [Training groups](activity-creating.md#training-groups).
- Participant disappears from the participant roster view.
- The participant can be re-registered for the same variation if desired.

## Partial cancellation

To cancel some but not all participants on an order:
1. Open the order.
2. Click **Edit** on the order item line you want to remove.
3. Delete that order item. Each participant has their own line, so there's no quantity to change.
4. Save the order.
5. The remaining items stay Completed; the removed item is gone.

The commerce manager handles refund processing for the removed portion outside Drupal (Stripe dashboard, etc.).

### If a gift card paid for the order

Cancelling a whole order puts the gift card money back on the card by itself. A partial cancellation doesn't, so put the card's share back by hand:

1. On the order, look at the **Gift card** line in the order total to see the card's code and how much it paid.
2. Decide how much of the refund goes back on the card and how much goes to Stripe. Gift cards aren't refunded in cash, so the card's share goes back on the card.
3. Go to **Commerce > Gift cards**, find the card and choose **Add transaction**.
4. Enter the amount as a positive number, for example 200.
5. In **Comment**, write why and the order number, for example "Camp A cancelled, order 386".
6. Save. The card's balance goes up, and its Transactions tab records the amount, your name and the comment.

## Refunds

Drupal does not initiate credit card refunds automatically. The commerce manager:
1. Cancels the order (or order item) in Drupal. If a gift card paid for the order, see "If a gift card paid for the order" above.
2. Processes the credit card refund, if any, in the Stripe dashboard.
3. Optionally notes the refund reference in the order comments/notes.

## Cancellations after event date

Cancelling after the session has happened is allowed by the workflow, but doesn't make practical sense. The commerce manager should apply the club's cancellation policy and refund guidance here.

## Re-registering after a cancellation

Once an order is canceled, the participant is no longer considered "registered" for that variation. They can register again normally.
