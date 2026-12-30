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
   - **Capacity**: the number of spots. If the field isn't there on the first save, save, then edit the session to set it.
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
- A session with no capacity (never set, or set to 0) and no registrations is hidden. If a new session doesn't show up, check its capacity.

## Editing a running activity

Be careful editing a session once parents have registered:

- **Changing dates** affects everyone already registered. Tell them yourself.
- **Changing the price** applies to new registrations only, not existing orders.
- **Changing capacity** changes the number of spots left. Don't set it below the number already registered.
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
