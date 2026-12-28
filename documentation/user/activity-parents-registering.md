# How parents register for activities

## Finding an activity

1. The parent goes to the programs page at `/program`. They can filter by who the program is for, program type and the paddler's age. See [The programs page](programs-page.md).
2. They open a program page and read the description, schedule, what to bring and so on.
3. The sessions box is beside the description on a computer, or further down on a phone. On a phone, the button at the top (**See sessions and prices**) jumps to it.

What the sessions box shows depends on the program:

- **Before registration opens:** "Registration opens" and the date, and a link to get club news by email. On phones the top button says **See when registration opens**. See [Setting when registration opens](activity-registration-opening-date.md).
- **No sessions on sale:** "Full or finished for the season", with a link to contact the club.
- **Sessions on sale:** the list of sessions. Visitors who aren't logged in also see a **Log in to register** box, with a link to create an account.

Each session shows its status:

- **Available:** normal display, with a register button.
- **Almost full:** a yellow badge when 3 or fewer spots remain. The register button still works.
- **Full:** a red "Full" badge instead of the spots line, and a disabled "Session full" button. Parents can see the session exists but can't register.
- **On sale:** the original price crossed out, the sale price, the percentage off and when the sale ends. See [Running a sale](sales.md).

Sessions that never had a capacity and have no registrations don't show at all.

## Registering

1. The parent clicks **Register for this session** beside a session. They have to be logged in to see this button.
2. The program registration form opens.
3. The form lists the parent's family members, with each one's name, photo consent and shirt size.
4. The parent can:
   - Tick the participants to register.
   - Click **Add a new family member**. After saving, they come back to the form.
   - Click **Edit your list of family members** to update birth dates, photo consent and so on.
5. They tick all 5 required agreements:
   - They're at least 18 and have the legal authority to agree for everyone they register
   - The Release of Liability and Waiver of Claims
   - The Concussion Code of Conduct
   - The Code of Conduct
   - The Swim Test Policy
6. They click **Register**.

## What the form checks

- **Opening date:** if registration hasn't opened, the form refuses with "Registration for this program opens on" the date.
- **Age:** each participant must be within the session's age range. If not, the form lists who doesn't fit, with their age.
- **Session date:** the session can't have ended.
- **Capacity:** there must be enough spots for everyone selected. If someone else takes the last spot first, the form shows an error.
- **Already registered:** a participant who's already in the cart or a completed order for this session is skipped, with a message.

## Cart and checkout

After a successful registration:

1. The parent sees "Registration successful! Proceeding to checkout..."
2. The cart opens (`/cart`).
3. There's 1 line for each participant, with the session name and the participant's name.
4. Family discounts and sale prices are applied in the cart.
5. The parent can:
   - Click **Register for more activities** to add more.
   - Remove a line if they made a mistake.
   - Go to checkout.
6. They pay by card (Stripe). They can also use a gift card or a coupon code.
7. Once payment goes through, the order is complete and 3 emails go out: a receipt and a registration package to the parent, and a notification to the club.

## Cancellations

Parents can't cancel online. To cancel:

1. The parent emails the club's contact email or uses the contact page at `/contact-us`.
2. The commerce manager cancels the order in the admin pages. See [Cancellations and refunds](activity-cancellations-and-refunds.md).
