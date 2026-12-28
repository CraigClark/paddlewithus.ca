# Participant roster

The participant roster lists everyone registered for activity sessions. Coaches and the commerce manager use it.

## Opening the roster

- In the main menu, open **Participants** (`/participants/roster`).
- Roles that can see it: coach and commerce manager.

## What's shown

The roster is grouped by program and session. Each row shows:

- The participant's name, linked to their profile.
- Status icons:
  - Pool icon: meets the swim requirements (passed the test, attested or exempt).
  - Health and safety icon: the participant has allergies or other medical information on their profile. Open the profile to see the details.
  - Camera icon: photo consent given.
- A **View profile** link.

## Filtering

Use the filters at the top:

- **Program**: one program.
- **Session**: one session.
- **Name**: part of a participant's name.

## CSV download

The roster can be downloaded as a CSV for offline lists and printouts. Use the CSV link at the bottom of the roster, or go to `/participants/roster/export.csv`. The file name has today's date in it.

The CSV holds personal information: allergies and medical notes, emergency contacts, phone numbers and email addresses. Keep it private. Don't email it around or leave it on a shared computer, and delete it when you're done.

## Who appears

- Only activity registrations. Swim tests have their own roster.
- Only completed (paid) orders. Draft and cancelled orders don't appear.

When the commerce manager cancels an order, the participant drops off the roster by itself.

## Need another filter?

To filter by something else, such as activity type or date, ask a developer to add a filter to the `registration` view.
