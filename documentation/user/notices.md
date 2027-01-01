# Emailing families about their programs

The website can email the families in a program for you. There are 2 kinds of email:

- **Messages**: you write a message and pick who gets it. Use it for things like a change of meeting spot or a reminder about a field trip.
- **Welcome emails**: each program can send families a welcome email before their session starts.

Content editors, coach managers and anyone with the **Notice sender** role can send. Ask an administrator if you don't see **Notices** in the menu.

## Before you write

These emails go to every family in the sessions, even families who unsubscribed from the newsletter. That's allowed because they're about the program the family paid for. It also means the rules are strict:

- **Never add a promotion.** No "Register for camp", "Buy a gift card" or "Donate". Keep it to program information.
- **Don't use it for anything urgent or same-day.** Emails go out slowly, about 40 an hour. For a cancellation, heat, smoke or anything families need right away, use the emergency list in Brevo.

## Write a message

1. Go to **Notices** and select **Write a message** (`/participants/notices/new`).
2. Under **Who gets it**, choose 1 of these:
   - **Families in the sessions I pick**: tick the sessions. You can pick sessions from different programs, including swim tests. Sessions that ended more than 30 days ago aren't listed.
   - **Families in every session running on certain days**: enter the **From** day, and a **To** day if it's more than 1 day. Every paddling session running on those days is included, and swim tests on those days.
3. Write the **Subject** and **Message** in English.
4. If you can, fill in the French **Subject** and **Message** too. Families who chose French on their account get the French only when both are filled in. Otherwise they get the English.
5. Select **Check who gets it**.

### Placeholders

You can put these in the subject or message. The site fills them in for each family:

- `{children}`: the first names of the family's children in these sessions
- `{program}` and `{session}`: the program and session name
- `{start_date}` and `{end_date}`: the session's first and last day
- `{location}`, `{schedule}` and `{what_to_bring}`: from the program page
- `{contact_email}`: the club contact email

If a family has children in more than 1 of the sessions, the program, session, dates and place come from the first of them.

### Check and send

The check page shows your message and tells you:

- how many families get it, and in how many sessions
- about when the last email should go out

If it says the emails will take more than an hour, and families need the news today, use Brevo instead.

Select **Back to the message** to change something, or **Send** to send it. Nothing goes out until you select **Send**.

Each family gets 1 email, even with 2 or more children in the sessions. The email names each child.

### Send a test first

Tick **Send only a test to me. Nothing goes to families.** before you select **Check who gets it**. The test comes to your own email, with made-up names. Check it, then write the message again without the box ticked.

## See what went out, or stop a message

**Notices > Messages** (`/participants/notices`) lists every message, newest first, with the date, subject, who it went to, who wrote it and how far it got. The top of the page says how many emails are still waiting.

Select a subject to see that message. Its status counts the emails that were sent, are waiting, failed, were stopped, or were skipped because the family is no longer registered.

To stop a message, open it and select **Stop the emails that haven't gone out**, then **Stop the message**. Emails that already went out can't be taken back.

Messages are kept for 2 years, then deleted.

## Welcome emails

Go to **Notices > Welcome emails** (`/participants/notices/welcome`). The page lists each program with a session coming up: whether its welcome email is on, when the next session starts, and when the email goes out.

Every program's welcome email starts off. To set one up:

1. Select **Edit** beside the program.
2. Tick **Send a welcome email**.
3. Set **Days before the session starts**. The default is 7.
4. Write the **Subject** and **Message**. Keep it to what families need for the first day. The same placeholders work here. Place, schedule and what to bring come from the program page, so you don't have to type them again.
5. Select **Save**, or **Save and send me a test** to get a copy by email with the next session's details.

You edit the English first. Select **Edit the French text** at the top of the form to write the French. As with messages, French families get the French only when both the French subject and message are filled in.

How the welcome email goes out:

- Each family gets it once per session, the set number of days before the session starts.
- Families who register after that get it within a few hours, until the session starts.
- If you fix the text, emails that haven't gone out yet use the new text.
- If a family cancels before their email goes out, they don't get it.

To stop a program's welcome emails, untick **Send a welcome email** and save.

## For administrators

- **Who can send**: content editors and coach managers can send already. Give the **Notice sender** role to anyone else who should email families, such as the head coach. Plain coaches don't get it.
- **Settings**: **Configuration > PICC > Notice sending** (`/admin/config/picc/notices`). Only administrators can open it.
  - **Pause notices** stops all sending and keeps the waiting emails. Use it on registration day, so receipts and waiver emails have all the room.
  - The limits default to 40 notices an hour, 10 each time the sender runs, and 80 emails an hour for the whole site, receipts included.
  - Notices also wait once the whole site has sent 1,500 emails in 24 hours. We work with a limit of 2,000 a day for the whole club, and going over can block email for up to a day. The other 500 are for receipts, password resets and email people send from their club accounts.
  - You can also set how long messages and send records are kept, and the default days before for a new welcome email.
- **Sending needs the server crontab.** Emails only go out when `drush picc-notices:send` runs, every 15 minutes. The line is in the [picc_notices README](../../html/modules/custom/picc_notices/README.md#deploying).

For how it's built, see the [picc_notices README](../../html/modules/custom/picc_notices/README.md).
