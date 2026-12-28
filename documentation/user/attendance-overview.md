# Attendance tracking: overview

The club uses attendance tracking to know who was present each day of a paddling program and who picked them up.

Attendance applies only to **paddling programs**, where we need to account for kids from arrival to pickup. It doesn't apply to swim tests.

## Who does what

- **Commerce manager and admin:** turn on attendance tracking for a program, review history, handle corrections, export records.
- **Coach:** checks participants in and out on the day of the session. See [How coaches record attendance](attendance-coaches.md).
- **Parent or member:** no direct part. They enter emergency contacts on the participant profile and mark which ones can pick up. Those names make up the coach's check-out list.

## What gets recorded

Every day, for every registered participant in a program with attendance tracking on:

- Whether they were checked in, by which coach and at what time.
- Whether they were checked out, by which coach and at what time.
- Who picked them up: one of the participant's emergency contacts, the participant themselves (self checkout), or another person whose name the coach typed in.
- Notes on arrival and pickup. A note is required when someone not on the list picks up.
- Whether the check-out was recorded with no check-in (flagged for review).

Every change, including resets, stays in the record's history. Records are deleted automatically after 3 years.

## Turning on attendance for a program

Attendance is off by default. A commerce manager turns it on in the product edit form:

1. Go to **Commerce > Products** and edit the program.
2. Tick **Track attendance**. It's a checkbox of its own, outside the "Who is this activity for" and "About this activity" sections.
3. Save.

The program's current sessions then appear on the coaches' attendance page.

## Where to find records

- **Coach:** today's attendance only, at **Participants > Attendance** (`/participants/attendance`).
- **Commerce manager:** the same attendance page as coaches, to check participants in and out, plus every day's records at **People > Attendance history** (`/admin/people/attendance/history`). You can filter by date, program and name, and show only flagged records. You can also download the list as a CSV. The download uses the same filters as the page.
- **Admin:** all of the above, plus **People > Attendance records** (`/admin/people/attendance`) to edit or delete a record, and **Configuration > PICC > Attendance** (`/admin/config/picc/attendance`) to change retention and run a purge.

## Retention

Attendance records are deleted automatically 3 years after the attendance date. An admin can change this at `/admin/config/picc/attendance`. The default is 1,095 days (3 years).

The purge runs once a day with cron. The site log records how many records each run removed.

## What it isn't

- A live view of who's at the dock right now. It's a record for each day.
- A billing tool. Attendance doesn't change what anyone pays.
- A progress report. It records presence and pickup only.
- A replacement for coaches' judgment. Coaches still make safety decisions in person.
