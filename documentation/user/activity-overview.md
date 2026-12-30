# Activity registration: overview

Petrie Island Canoe Club offers paid activities, such as camps and competitive training, that members register for on the website. This page explains who does what.

## Who does what

### Parents and members

- Find programs on the programs page at `/program`. They can filter by who it's for, program type and the paddler's age. See [The programs page](programs-page.md).
- Open a program page, log in, pick a session, register their kids and pay by card (Stripe). Visitors who aren't logged in see a **Log in to register** box instead of the register buttons.
- Add or edit family members (participant profiles) before registering.

### Coaches

- See who's registered on the participant roster: **Participants** in the menu (`/participants/roster`). See [Participant roster](activity-participant-roster.md).
- Download the roster as a CSV for offline use.

### Commerce manager

- Creates programs (products) and their sessions (variations).
- Sets prices, capacity, family discounts and sales.
- Sets when registration opens. See [Setting when registration opens](activity-registration-opening-date.md).
- Handles cancellations and refunds, and manages orders under **Commerce > Orders**.

### Administrators

- Manage the lists behind the forms, such as program types.
- Manage the waiver and policy pages.
- Configure Stripe.

## Key ideas

### Products and variations

- **Product**: a program in general, such as "Canoe Kids".
- **Variation**, also called a session: a dated offering of that program, such as "Week 1".

Parents register for a session, not the product.

### Registration opening date

A program can have a date and time when registration opens. Until then, the program page shows the date and nobody can register. See [Setting when registration opens](activity-registration-opening-date.md).

### Age requirements

Each session has a minimum and maximum age. The site checks each participant's birth date against them when a parent registers. Parents can't register kids outside the age range.

The program's age range, shown on its card, is set automatically from its sessions.

### Capacity

Each session has a capacity. When it's full, the session stays on the program page with a red **Full** badge and a disabled **Session full** button, so parents can see it but can't register. Spots in carts that haven't been checked out count as taken. If carts hold the last spots, the button says **Full for now**, and the spots open up again when the carts are emptied after 1 day. That includes the parent's own cart. If their cart holds the last spot, the form tells them to check out to keep it. The site checks capacity when the form opens and again at the moment of registering, so 2 parents can't take the last spot at the same time.

### Family discounts

Each session has 5 discount levels:

- 1st participant
- 2nd participant
- 3rd participant
- 4th participant
- 5th and each additional participant

The discount is applied in the cart, based on how many of the family's participants are in the same session.

The program page shows the family discounts once, above the sessions, with the discounts most sessions have. A session with different discounts says so on its card, for example "Family discount for this session: 7% for second person". A session with none says "No family discount for this session."

### Sales

A session can be put on a sale campaign. While the sale runs, it replaces the family discount for that session. See [Running a sale](sales.md).

### Waivers

Every registration needs the parent to agree to:

- The legal authority statement (they must be 18 or older)
- The Release of Liability and Waiver of Claims
- The Concussion Code of Conduct
- The Code of Conduct
- The Swim Test Policy

The agreements are recorded on the registration form. Completed registration forms are kept for 7 years, then deleted automatically.

### Checkout and payment

1. The parent fills in the registration form.
2. The registrations are added to their cart.
3. They can register more kids or programs into the same cart.
4. They check out and pay by card (Stripe).
5. Once paid, the order is complete.
6. 3 emails go out: a receipt and a registration package to the parent, and a notification to the club. See [Website email and Brevo](communications.md).
