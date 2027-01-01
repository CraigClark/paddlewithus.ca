# Communications: website email and Brevo

This guide is for the people who send club email. It covers which emails the website sends, which ones you send from Brevo, how people get on and off the mailing lists, and the rules that keep the club within Canada's anti-spam law (CASL) and privacy law.

>[!CAUTION]
>**Never upload a spreadsheet (CSV) to Brevo, and never add a person to Brevo by hand.**

Keep this guide up to date. Whenever a feature that sends email or touches the mailing lists changes, update this page.

## The 2 places email comes from

### The website sends admin email

The website sends these by itself. Nobody writes or sends them in Brevo.

| Email | Who gets it | When |
|---|---|---|
| Receipt for activity | The parent who registered | When they register for a program |
| Registration package (waiver and other info) | The parent who registered | When they register for a program |
| Notification of an activity order | The club | When someone registers for a program |
| Swim test confirmation | The parent who registered | When they register for a swim test. The subject is "Your swim test is booked". It lists who is booked, where (Ray Friel Recreation Complex, 1585 Tenth Line Road) and what to bring (a swimsuit, a towel, and goggles if the child likes them). Under "Before you go", it asks them to arrive on time and to email the club to cancel if they can't come. It says a $20 fee per participant applies to the next booking after a no-show. Replies to it aren't read, and it says so. In English and French. |
| Notification of a swim test registration | The club | When someone registers for a swim test |
| Gift card email with the printable card | The buyer | When they buy a gift card. It has the order details and a PDF of each card, and it's the buyer's only receipt. |
| Gift card email sent by staff | Any address staff enter | When a commerce manager uses **Send email** on a card, for example when someone lost the email or for a complimentary card. In English or French. |
| Notification of a gift card order | The club | When someone buys a gift card |
| Swim attestation confirmation | The parent | When they attest a participant can swim |
| Notification of a swim attestation | The club | When a parent attests |
| Volunteer form confirmation | The volunteer | When they fill in the volunteer form |
| Notification of a volunteer form | The club | When someone fills in the volunteer form |
| Contact form notification | The club (the contact email), with reply-to set to the person | When someone uses the contact form at /form/contact |
| Contact form confirmation ("We got your message") | The person | When someone uses the contact form. It's fixed text and never repeats what they typed, so nobody can use the form to send their own text from the club's address. |
| Website feedback notification ("Support request: …") | support@petriecanoe.ca, with reply-to set to the person | When someone uses the website feedback form at /form/website-feedback |
| Website feedback confirmation | The person | When someone uses the website feedback form. Fixed text. Submissions are deleted after 90 days. |
| Leadership program application | The club (the contact email), with reply-to set to the applicant | When a teen applies at /form/leadership-application |
| Leadership application confirmation | The applicant | When a teen applies. Fixed text. Applications are deleted after 1 year. |
| Try paddling waiver copy | The adult who signed | When someone signs the try-it evening waiver at /try-paddling-waiver. It's fixed text: the date signed, the date the waiver is valid until (December 31 of that year), the waiver version and links to the 3 policies. It never repeats names typed into the form. Coaches see this year's signed waivers under **Try-it waivers** in the main menu. See [Try-it evening waivers](try-it-waivers.md). |
| Try paddling waiver, club copy | The site contact address, with a copy to the club's main inbox. The copy is set in the waiver form itself, so it keeps going to the main inbox even if the contact email setting changes. | When someone signs the try-it evening waiver. It has everything on the form, including the children and the emergency contact. Reply goes to the adult who signed. Signed waivers are kept 7 years on the site, then deleted automatically. The email copies stay in the club mailbox until someone deletes them. |
| Video consent copy | The person, with a blind copy to the contact email. Replies go to the contact email. | When someone fills in the video consent form for the Save the club campaign. The form closes on December 31, 2026. |
| Program welcome email | Each family with a child in the session, 1 email naming each child. Replies go to the contact email. | The set number of days before each session starts (7 by default), if the program's welcome email is on. Families who register later get it within a few hours, until the session starts. In French when the family's account is French and the French text is filled in. See [Emailing families](notices.md). |
| Message to families | Each family with a child in the sessions or days a notice sender picks, 1 email naming each child. Replies go to the contact email. | When a notice sender sends one from **Notices > Write a message**. It goes out slowly, about 40 an hour. Messages are kept 2 years. See [Emailing families](notices.md). |
| Notice test email | The notice sender only, with made-up names | When they tick **Send only a test to me** on a message, or select **Save and send me a test** on a welcome email. Nothing goes to families. |
| Reset your password | The account holder | When someone asks to reset the password on the sign-in page. The subject is "Reset your password for [site name]". It has a one-time link to set a new password, which expires after 1 day. It says that if they didn't ask for this, they can ignore the email and their password won't change. It says to sign in with their email address and password. |
| Other account emails: account activated and the link to confirm cancelling an account | The account holder | When those things happen. The site doesn't send an email when an account is blocked or cancelled. The wording is set at **Configuration > People > Account settings**, in English and French. |
| Set your password (new account) | The person who created the account | When someone creates an account. The subject is "Set your password for [site name]". It has a one-time link to set a password, which expires after 1 day. It tells them to go back to the program they picked and finish registering, and that the registration isn't done until they check out. If the link expires, they use "Reset your password" on the sign-in page. It says to sign in with their email address and password. It doesn't show a username. |
| We created an account for you | The account holder | When a club volunteer creates an account for someone. The subject is "We created an account for you at [site name]". It has the same one-time link, 1-day expiry, "Reset your password" note and sign-in advice as the new account email. |

Completed program registration forms are kept on the website for 7 years, then deleted automatically.

The old site-wide contact form is turned off. Its address, /contact/feedback, sends people to the contact page at /contact-us.

These go only to the people they're about. Someone with no child registered this season never gets a program email.

The website sends through the club's Google Workspace account. We work with a limit of 2,000 emails in 24 hours in total, for the website and everyone's club accounts together. Google hasn't confirmed the number for our nonprofit plan. Going over can block email for up to 24 hours. Brevo emails don't count. One program registration sends 3 emails: 2 to the parent and 1 to the club.

Welcome emails and messages to families wait their turn, so they never push the site past 80 emails an hour or 1,500 in 24 hours, receipts included. They also go to families who unsubscribed from the newsletter, so they must never contain a promotion. For anything urgent or same-day, use the emergency list in Brevo. Receipts and waiver emails aren't held back, so about 666 registrations in 24 hours would use up 2,000 emails. On registration day, an administrator can pause notices at **Configuration > PICC > Notice sending**.

### The club's contact email

The website uses 2 addresses:

- **noreply@petriecanoe.ca** sends all admin email. Nobody reads replies to it.
- **The contact email** is where people write to the club. It's set in the site settings (below).

To change the contact email, go to **Configuration > System > Basic site settings** and edit **Contact email**. The change applies right away to every "Notification of..." email in the table above, the contact form, gift cards, the "Questions? Contact" line on activity pages, and the receipts, confirmations and forms that show the address.

When you write a page or an email template, type `[site:contact-mail]` instead of the address. The website fills it in. In pages this works only with the **Full HTML** text format.

Admin email stays plain. Never add a promotion to it, such as "Register for camp!" or "Buy a gift card". Under CASL, a promotion turns it into a marketing email, and then it can't go to people who unsubscribed.

### Brevo sends newsletters and promotions

You write and send these in Brevo.

- **Newsletter list:** the monthly club newsletter.
- **Promotions list:** registration opening, gift card sales, camp pushes and fundraising.

Every Brevo email has an unsubscribe link. The club's templates have it in the footer. To write and send a campaign, see [Sending a campaign in Brevo](brevo-sending-campaigns.md).

## Brevo account

- Sign in at brevo.com with the club's shared Brevo login. It's shared privately and never written in the website's code or docs.
- Campaigns go out from communications@petriecanoe.ca.
- The signup forms tell people they can contact the club at the site contact email. It's set in Basic site settings and comes in through the `[site:contact-mail]` token, so changing the setting changes the forms. Brevo's CONSENT_TEXT records the wording with the real address filled in.
- The club is on the free plan for now. It allows 300 emails a day and puts a "Sent with Brevo" footer on every email. We'll move to the Standard plan later. Standard allows 500 contacts. Going over moves the account to a more expensive tier on its own.
- Lists:
  - **Newsletter** (list 3)
  - **Promotions** (list 4)
  - **Test, development only** (list 5). The website's test copies write here. Never send a real campaign to it.
- Each contact has a **LANGUAGE** of en or fr. Send the English version to people with en and the French version to people with fr.

## The most important rule

**Never upload a spreadsheet (CSV) to Brevo, and never add a person to Brevo by hand.**

Here's why, in plain terms:

1. **We can only email people who agreed to it.** That's the law (CASL). When someone joins through the website, the website records how and when they agreed and the exact words they agreed to, and sends that to Brevo with them. A person you type in or upload has no record. If anyone complains, the club can't prove they agreed.
2. **The website keeps the list of people who said no.** To save money, we delete people from Brevo once they unsubscribe. When we delete someone, Brevo forgets they ever unsubscribed. The website remembers instead, and it won't add them back. A spreadsheet upload goes around the website. It can quietly put back someone who asked us to stop. That's a CASL violation, and it's exactly the kind of thing people complain about.
3. **Every extra contact costs money** on the paid plan.

If someone asks to join the list, send them the "Stay in the loop!" page, which has the signup form:

- English: https://petriecanoe.ca/en/stay-loop
- French: https://petriecanoe.ca/fr/restez-laffut

## Other rules

- **Removing people by hand is fine. Adding them is not.** If someone calls or emails to say "stop emailing me", unsubscribe them in Brevo or add them to Brevo's blocklist. The website picks that up overnight and remembers it.
- **Don't edit or delete the consent fields** on a contact: CONSENT_TYPE, CONSENT_SOURCE, CONSENT_DATE and CONSENT_TEXT. They're the club's proof that the person agreed.
- **Don't delete or rename the Newsletter, Promotions or Test lists.** The website uses their numbers.
- **Don't share contact exports.** If you export contacts from Brevo, the file holds real people's personal information. Keep it somewhere secure and delete it when you're done.

## How people get on the lists

People only get on the lists through the website.

| How | Lists | How long they stay |
|---|---|---|
| Newsletter signup form | Newsletter and Promotions | Until they unsubscribe |
| "Also send me club news" box on the volunteer form | Newsletter and Promotions | Until they unsubscribe |
| "Send me club news" box at checkout, when registering or buying a gift card | Newsletter and Promotions | Until they unsubscribe |
| Registered for a program or bought a gift card before the checkout box existed | Newsletter and Promotions | 2 years after their last registration or purchase, unless they also signed up |

A few things to know:

- **Where the signup form is promoted.** The home page has a newsletter section, the footer has "Get club news by email" on every page (it goes to the "Stay in the loop!" page), and program pages link to the "Stay in the loop!" page before registration opens ("Get an email when registration opens") and when no sessions are open ("Get an email when new sessions are posted."). On summer camp program pages those links have Camps already ticked. Before camp registration opens, the Summer camps page and its "before registration opens" box link to the same page with Camps ticked (/stay-loop?interests[0]=camps). Every sign-up link on the site goes to the "Stay in the loop!" page. The old blue signup banner across the top of every page is turned off. It's the "Newsletter" block in Block layout if you want it back.
- **Checkout asks.** When someone registers or buys a gift card, the checkout step with their billing details has a "Send me club news" box. The review page shows their answer. It starts unticked. Ticking it adds them for good. Leaving it unticked means we don't add them, even though the law would allow it. People who already ticked it don't see it again.
- **Earlier registrants get 2 years.** Under CASL, buying something from the club lets us email that person for 2 years from the purchase. People who registered or bought a gift card before the checkout box existed were added on that rule, once, on December 15, 2026. Opening our emails doesn't extend it.
- **Signing up never runs out.** Someone who ticked a box or used the signup form asked to hear from us. They stay until they leave.
- **The signup form's answers don't stay on the website.** Once Brevo has the person, the website deletes the form submission. Brevo is the only copy. The volunteer form is different: the club keeps those answers for 3 years so a coordinator can follow up.

## How people come off the lists

| What happens | Result |
|---|---|
| They unsubscribe from one list | They stay on the other list |
| They unsubscribe from everything, mark us as spam, or their address bounces | Deleted from Brevo the next day. The website remembers, so they're never added back by accident. |
| 2 years pass since their last registration, and they never signed up | Deleted from Brevo |
| They sign up again later | They're back. Signing up again is new permission. If they sign up again the same day they unsubscribed, it can take up to a day to go through. |
| They delete or cancel their website account | If they only got email because they registered, they're removed from Brevo. If they signed up on a form or ticked a box, they stay until they unsubscribe. |
| They untick the newsletter box when editing their volunteer form | Nothing changes. They leave with the unsubscribe link in any email. |

A daily cleanup on the website does the removing, overnight.

People who stop opening our emails aren't removed. If the contact count ever gets close to 400, ask the website team about clearing out people who haven't opened or clicked in 2 years.

## Unsubscribe links in campaigns

Brevo's standard unsubscribe link takes people off every list. To let people leave one list and keep the other, the club's templates have 2 links in the footer, in English or French to match the template:

- **Update your preferences:** a Brevo page where people choose Newsletter, Promotions or both. Unticking both takes them off both lists, and the website's daily cleanup then removes them from Brevo.
- **Unsubscribe:** takes them off everything. The unsubscribe page is in English and French.
