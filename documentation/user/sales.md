# Running a sale

A sale takes a percentage off program sessions or gift card amounts for a set time. You set the sale up once as a campaign, then put sessions or gift card amounts on it. The sale stops by itself at the end of its last day.

## 1. Create the sale campaign

Commerce managers can do this.

1. Go to **Structure > Taxonomy > Sale type** (`/admin/structure/taxonomy/manage/sale_type/overview`) and click **Add term**. Or go straight to `/admin/structure/taxonomy/manage/sale_type/add`.
2. Fill in:
   - **Name**: the campaign name parents see, such as "Paddle into summer!"
   - **Discount (%)**: how much off. For half price, enter 50.
   - **Sale ends**: the last day of the sale. The discount applies until the end of that day, Ottawa time.
3. Save.

You can reuse a campaign for as many sessions as you like. Editing the campaign changes the discount or end date for all of them. To find a running sale, go to **Structure > Taxonomy > Sale type**, which lists every campaign.

## 2. Put sessions on sale

1. Edit the program, then edit the session (variation).
2. In **Sale**, choose the campaign.
3. Save.

To take a session off the sale, empty the **Sale** field. Gift card amounts work the same way, on the gift card product's variations.

## Refunds on sale sessions

The site tells parents that sessions registered at a sale price are non-refundable. The registration policy doesn't cover sales yet, and the board still has to decide on it. Until then, check with the board before you refuse a refund on a sale session.

## What parents see

While the sale runs:

- The program card on the programs page shows a sale badge.
- The session shows the original price crossed out, the sale price, the percentage off, the campaign name and "Sale ends" with the date.
- Under the price: "Sessions registered at a sale price are non-refundable."
- The discount is applied in the cart.

## Sales replace the family discount

A session on sale doesn't get the family discount. For that session, the sale replaces it. On the program page, the family discounts are listed above the sessions, and a sale session's card shows the sale price and says "The sale price replaces the family discount." If no session in the program has a family discount, there's no discount list and no note.

## When the sale ends

At the end of the **Sale ends** day, the sale stops everywhere it's used: the badge, the sale price and the cart discount. You don't need to remove it from each session. The family discount applies again.

If a campaign has no end date or a discount of 0, it doesn't discount anything.
