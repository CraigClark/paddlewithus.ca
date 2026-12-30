# The programs page

The programs page at `/program` lists every published program. Parents use it to find a program, then open the program page to register.

## What visitors can do

At the top are 3 filters:

- **Programs for**: Youth or Adult
- **Program type**: the program's type, such as summer camp
- **Paddler's age**: shows programs whose age range includes that age

Programs are grouped by program type.

## What each card shows

Each program shows as a card with:

- The program's main image. If a session is on sale, a sale badge shows on the image (see [Running a sale](sales.md)).
- The program title.
- The ages, such as "Ages 8 to 12", "Ages 13 and up" or "All ages".
- The coaching language.
- The summary from the program description.
- If the program has published sessions: the dates from the first session's start to the last session's end, the price ("From" the lowest price when there's more than 1 session) and the number of sessions. The button says **See sessions and register**.
- If it has none: "No sessions open right now." and a **See program details** button.

## Where the card information comes from

You don't edit the cards directly. They come from the program and its sessions:

| On the card | Comes from |
|---|---|
| Image | The program's **Primary image** |
| Summary | The summary of the program's **Description** (body) field |
| Ages | Worked out from the sessions (see below) |
| Coaching language | The program's coaching language |
| Dates, price, number of sessions | The program's published sessions |

### Ages are set from the sessions

The program's age range is filled in automatically. Each time a session is added, changed or deleted, the site sets the range from the lowest **Minimum age** to the highest **Maximum age** of the program's published sessions. Don't set the age range on the program by hand, because it gets overwritten. To change the ages, change the sessions.

## Keep the cards accurate

- **Unpublish sessions once they're over.** The card counts every published session, including past ones. A finished session still published makes the dates, price and session count wrong, and it can stretch the age range.
- At the start of a new season, unpublish the last season's sessions before you publish the new ones.
- The cards don't show the registration opening date. The program page does. See [Setting when registration opens](activity-registration-opening-date.md).

## Other pages that show program cards

The "Summer camps in Orléans" page, the sprint team page and the "Paddling for adults" page show the same kind of cards. The summer camps page shows the summer camps and Mini Canoe. The sprint team page shows the sprint programs, without adult sprint. The adults page shows the programs for adults. They follow the same rules.

Card order:

- On the programs page, the groups follow the order of the program types. To change it, drag the terms under **Structure > Taxonomy > Activity type**. Inside a group, programs follow their season, then their **Display order** number, then their name.
- On the sprint team page, the cards follow the season of each program: Fall, Winter, Spring, Summer, then All year. Set **Season** on the program. The season order comes from **Structure > Taxonomy > Season**.
- On the adults page, the cards follow each program's **Display order** number, lowest first.
- A program with no type, season or number shows last.

To put program cards on another page, edit the page and use the **Insert cards or block** button in the editor toolbar. Pick the cards you want from the **Program cards** list, for example "Summer camps" or "Programs with a sale price", then choose **Insert**. To change them later, select the cards and click the button again.

On the French site, a program that isn't translated yet still shows, in English, until it gets its French translation. If no camps are on sale, the summer camps page shows a message about when registration opens instead of cards. That message is the custom block "Camps: before registration opens". A content editor changes it under **Content > Blocks**.
