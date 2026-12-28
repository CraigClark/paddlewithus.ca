# Setting when registration opens

Each program can have a date and time when registration opens. Before then, people can read about the program but can't register. When the time comes, registration opens by itself. Nobody has to be at a computer.

## Set the opening date

1. Go to **Commerce > Products** and edit the program.
2. Fill in **Registration opens** with the date and time.
3. Save.

Leave **Registration opens** empty to open registration as soon as the program and its sessions are published.

The time is Ottawa time (Eastern). If you set a different time zone in your own account settings, the form uses that time zone instead, so check yours before you enter the time.

## What people see before it opens

On the program page:

- The sessions box says "Registration opens" and the date, for example "Registration opens January 11, 2027".
- Under it: "You can pick a session and register starting" the date, and a link to get club news by email.
- On phones, the button at the top says **See when registration opens**.

The program page shows the date only, not the time. If someone tries to register early anyway, the form refuses with "Registration for this program opens on" the date.

On the programs page, the program cards don't show the opening date yet.

## When it opens

- People who are logged in see the sessions as soon as the time passes. They may have to reload the page.
- Everyone else sees the sessions after the site's next scheduled maintenance run (cron). Cron runs at least once an hour, so this takes up to an hour. The forms already accept registrations at the exact time, so nobody can register early and nobody is blocked late.

## Swim tests

The swim test is also a program. If you set **Registration opens** on it, parents can't book a swim test until then. They see "Swim test booking opens on" the date.

## Before you publish a program

You can publish a program before registration opens so people can read about it. Set **Registration opens** first, then publish.
