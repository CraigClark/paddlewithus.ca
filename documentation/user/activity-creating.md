# Creating activity products and sessions

Activities are **products**. Each dated offering of an activity is a **variation**, also called a session. Commerce managers create both.

## Creating an activity product

1. Go to `/en/product/add/activity`.
2. Fill in:
   - **Title**: the activity name, such as "Canoe Kids".
   - **Primary image**: shown at the top of the program page and on its card.
   - **Registration opens** (optional): when registration opens. See [Setting when registration opens](activity-registration-opening-date.md).
   - **Track attendance**: tick it for programs where coaches check kids in and out. See [Attendance overview](attendance-overview.md).
   - **Skip swim requirement for this program**: leave it off for water programs. See "Skipping the swim test" below.
   - **Published**: leave it off until the program is ready to show.
3. Under **Who is this activity for**:
   - **Audience**: Youth or Adult.
   - **Experience level**: Beginner, Intermediate or Advanced.
4. Under **About this activity**:
   - **Acivity type** (the label has a typo): such as summer camp or sprint team.
   - **Description**: the program description. Keep it simple. By the time people reach this page, they're already interested.
     - The summary of this field shows under the title on the program page and on the program's card. Search engines and social media posts use it too, so write it as 1 or 2 plain sentences.
   - **Coaching language**: French, English, "Primarily English (coach is bilingual)" or "Bilingual (English and French)".
   - **Location**: such as "Petrie Island".
   - **Schedule**: free text about when the program runs.
   - **Equipment provided**: what the club provides.
   - **What to bring**: what participants need.
   - **Season**: for sprint programs, the season it runs in (Fall, Winter, Spring, Summer or All year). The sprint cards follow the season order. A sprint program with no season shows last.
   - **Display order** (optional): a number that sets the order of the cards on the adults page. Lower numbers show first. Programs with no number show last.
5. Save. If you published it, the program page is live, with no sessions yet.

## Creating sessions

1. Go to the product's Variations tab, for example `/en/product/{id}/variations`.
2. Click **Add variation** and choose **Activity**.
3. Fill in:
   - **Price**: the amount per participant. Use $0 for free activities.
   - **Dates**: the start and end of the session (required).
   - **Description**: a short line shown in the sessions list, such as "U12". It also goes into the session's name.
   - **Training groups**: for sprint sessions that share coaches. See [Training groups](#training-groups) below. Leave it empty for every other program.
   - **Capacity**: the number of spots. If the field isn't there on the first save, save, then edit the session to set it. Once you tick a training group, this field disappears.
   - **Minimum age** and **Maximum age**.
   - **Age calculation date** (optional): if set, ages are worked out on this date instead of today.

There's no title to type. The site names the session from the program title, the description and the dates, for example "Summer sprint U12, June 28 to August 20, 2027". The French name is "Sprint d'été U12, du 28 juin au 20 août 2027". A session that runs into the next year shows both years, and a 1-day session shows just its date. The name is updated in both languages each time you save the session, in either language. After you change the program title, save each session again to update its name.
   - **Sale** (optional): a sale campaign. See [Running a sale](sales.md).
   - **Add discounts**: the family discount for the 1st, 2nd, 3rd, 4th, and 5th and each additional participant, as whole percentages from 0 to 100. All 5 are required, so enter 0 where there's no discount.
   - **Published**: on to show the session.
4. Save.

## Multiple sessions

A product can have many sessions. Parents pick one when registering.

- Sessions whose end date has passed are hidden from the program page automatically. They still count on the program's card until you unpublish them, so **unpublish each session once it's over**.
- Full sessions stay on the page, marked **Full**, and parents can't register for them.
- A session with no capacity (never set, or set to 0) and no registrations is hidden. If a new session doesn't show up, check its capacity. A session with a training group always shows. If its group has no spots left, it shows as **Full**.

## Training groups

Sprint sessions that share the same coaches share their spots. A training group is 1 coaching group in 1 season, for example "Summer 2027 U12", with a number of spots. Every session that picks the group takes from those same spots. The full summer U12 session and the 5 weeks U12 session both count against Summer 2027 U12.

These programs don't use training groups and keep their own **Capacity**: camps, Regatta Ready, swim tests, adult sprint, masters and the winter sprint running now.

### Managing the groups

1. Go to **Structure > Taxonomy > Training groups** (`/admin/structure/taxonomy/manage/training_group/overview`). It lists every group.
2. To add a group, click **Add term**. Give it a name, such as "Fall 2027 U12", and the number of **Spots**. Add the French name on the group's **Translate** tab, such as "Automne 2027 U12".
3. To change a limit, edit the group and change **Spots**. The program pages show the new number of spots left right away.

Commerce managers can add and edit groups, but not delete them. Don't delete a group that sessions use: those sessions would show as **Full**.

### Picking groups on a session

On the session form, **Training groups** is a list of checkboxes. Tick the group the session trains with.

- As soon as you tick a group, the **Capacity** field disappears. The session takes its spots from the group.
- Untick every group and **Capacity** comes back. The session counts its own spots again, so check the number.
- Kids who train together share 1 group. A mixed-age session, such as Fall U14+ (ages 13 to 20), picks 1 group, never 2.
- A session can pick more than 1 group only across seasons. Each registration then takes 1 spot in every group ticked, and the session shows the lowest number left among them. This is for later, when a full-year session will pick the fall, winter, spring and summer groups. Never tick 2 groups from the same season on 1 session: 1 child would take 2 spots.

Set the groups before registration opens. Once a session has registrations, paid or in a cart, you can add a group but not remove one. To remove one, cancel the paid registrations on the site. A cart can't be cancelled: it expires after 1 day. The form says: "This session has registrations or unpaid carts, so its training groups can't be removed. You can add a group. To remove one, cancel the registrations first. Unpaid carts expire after 1 day."

Moving a session to another group, changing a group's spots or deleting a group updates the program pages right away.

### How spots are counted

- Paid registrations take a spot. So do registrations in a cart that hasn't been checked out, for up to 1 day, as for camps.
- Only a cancellation on the site frees the spot: cancelling the order, or deleting the participant's line from it. A refund done only in Stripe doesn't. See [Cancellations and refunds](activity-cancellations-and-refunds.md).
- A group with "+" in its name, such as U14+, takes anyone in the session's age range. The **Minimum age** and **Maximum age** on each session still decide who can register.

### The 2027 groups

These are the starting numbers. Change them on the group when the coaches confirm.

| Group | Spots |
|---|---|
| Spring 2027 U12 | 14 |
| Spring 2027 U14+ | 14 |
| Summer 2027 U12 | 14 |
| Summer 2027 U14 | 14 |
| Summer 2027 U16 | 14 |
| Fall 2027 U12 | 14 |
| Fall 2027 U14+ | 14 |

Summer has U12, U14 and U16 sessions, each also as a 5 weeks option. Fall has U12 and U14+ (ages 13 to 20). Spring has U12 and U14+ (ages 13 to 18).

Not built yet: an end date for each group, a "Registration closes" date for full-year sessions, and a list of coaches for each group. They're planned before full year goes on sale in August 2027.

## Editing a running activity

Be careful editing a session once parents have registered:

- **Changing dates** affects everyone already registered. Tell them yourself.
- **Changing the price** applies to new registrations only, not existing orders.
- **Changing capacity** changes the number of spots left. Don't set it below the number already registered.
- **Changing a training group's spots** changes the spots left in every session that uses the group. Don't set it below the number already registered across those sessions.
- **Changing age requirements** affects new registrations only.

## Translation

Click the **Translate** tab on a product or session to add French. On a product you can translate the title, description, location, schedule, equipment provided, what to bring and the primary image. On a session, the title and description. Prices, dates, capacity and ages are shared by both languages.

## SKU

The SKU is created automatically and hidden from the form. You don't need to do anything.

## Skipping the swim test

The **Skip swim requirement for this program** checkbox controls whether registered participants need to clear the swim test.

- **Off (default)**: participants need a passed test, an attestation or an exemption to count as cleared.
- **On**: every participant registered for this program is marked **Exempt** when they register. They don't show on the coach roster as needing a test. Use it for programs that don't involve open water, such as dryland training.

If you turn this on for a program that **already has registrations**, those participants aren't updated automatically. Ask the site admin to run:

```
drush picc:apply-swim-exemptions
```

That applies the exemption to everyone already registered in programs with the box ticked. It never overwrites a participant who passed, failed or attested. Only participants with no status become exempt.

Turning the checkbox off later doesn't undo anything. Exemptions stay until the annual reset on January 1 or until someone changes them by hand.
