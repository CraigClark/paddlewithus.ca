# Sending a campaign in Brevo

This guide is for the communications manager. It covers the day-to-day work of writing and sending the newsletter and promotions in Brevo.

>[!CAUTION]
>**Never upload a spreadsheet (CSV) to Brevo, and never add a person to Brevo by hand.**

Read [Website email and Brevo](communications.md) first. It explains how people get on and off the lists, and the rules you must follow.

## What's already set up

- **2 templates:** "Club email (English)" and "Club email (French)". They have the club logo, the club greens, the mailing address and the footer links. Start every campaign from one of them.
- **Preferences pages:** the "Update your preferences" link in each template opens a page where people choose Newsletter, Promotions or both. The English template links to the English page and the French template to the French page.
- **Unsubscribe page:** the "Unsubscribe" link opens a page in both languages. After someone unsubscribes, Brevo asks them why in a short survey. The survey is in English only, and Brevo doesn't let us change that.
- **4 segments:** "Newsletter, English", "Newsletter, French", "Promotions, English" and "Promotions, French". A segment is a saved filter. Brevo keeps it up to date by itself, so new subscribers are in the right one as soon as they join.
- **Sender:** campaigns come from Petrie Island Canoe Club at communications@petriecanoe.ca. Replies go to the same address.
- **Mailing address:** 679 Farmbrook Cres., Orléans, ON K4A 2L3. The law (CASL) says every campaign must show it. It's in the template footers already, so don't remove it.

## Send a campaign

>[!CAUTION]
>**Every campaign needs a French version, sent at the same time. English and French subscribers are separate lists. If you only send the English campaign, French-speaking members get nothing.**

1. Go to **Marketing > Campaigns** and select **Create campaign**. Choose **Email**.
2. Name it so you can find it later, like "Newsletter January 2027 (EN)".
3. **Recipients:** choose one of the 4 segments, like "Newsletter, English". Never choose the Test list.
4. **Subject:** keep it short and say what's inside.
5. **Design:** choose **Templates** and pick "Club email (English)" or "Club email (French)".
6. Edit the text. See [Editing the template](#editing-the-template) below.
7. Select **Preview & Test** and send a test to yourself. Check it on your phone and on a computer. Click every link.
8. Send it or schedule it.
9. Do steps 1 to 8 again for the French campaign. Send or schedule it for the same time as the English one.

### English and French

English and French subscribers are separate lists. Each contact in Brevo has a **LANGUAGE** of en or fr, and the segments sort them for you. Each person is in only one language's segments.

So every time, make 2 campaigns, one in each language, and send them at the same time. Prepare the French campaign before you send the English one. If you send only the English campaign, French-speaking members get nothing, not even an English copy.

| Campaign | Template | Send to |
|---|---|---|
| English newsletter | Club email (English) | Newsletter, English |
| French newsletter | Club email (French) | Newsletter, French |
| English promotion | Club email (English) | Promotions, English |
| French promotion | Club email (French) | Promotions, French |

Always use the French template for the French campaign. It has the French footer and links to the French preferences page.

For the French campaign, also change the sender name. Select **Manage sender** and change the name to "Club de canoë-kayak de l'île Petrie". Brevo doesn't take it from the template, so French emails show the English name unless you change it.

Don't send to the whole Newsletter or Promotions list. That sends one language to everyone. Don't change the segments' filters either. The English segments include everyone who isn't French, so nobody gets missed.

### Newsletter or Promotions

- **Newsletter:** club news, once a month.
- **Promotions:** registration opening, gift card sales, camp pushes and fundraising.

People choose which lists they're on. Don't send a promotion to the Newsletter list to reach more people. It goes against what they asked for, and it leads to unsubscribes and spam complaints.

## Editing the template

The templates are built in code so they look right in every email program. When you open one, you see HTML. Only change the text between the tags. Leave everything in the angle brackets `< >` alone.

| Change this | Where it is |
|---|---|
| The headline | "Write your headline here" |
| The message | "Write your message here..." Copy the whole `<p>...</p>` line to add another paragraph. |
| The button text | "Say what the button does". Say what happens, like "Register for summer camp". |
| Where the button goes | The `href="https://petriecanoe.ca/en"` just before the button text. Put the full page address between the quotes. |

Don't change:

- the greeting line with `{{ contact.FIRSTNAME ... }}`. It puts in the person's first name, or "there" if we don't have it.
- the footer. It has the mailing address and the links the law requires.
- `{{ update_profile }}` and `{{ unsubscribe }}`. Brevo replaces them with each person's own links.

Keep the layout simple: one column, text and a button. Most people read these emails on their phone. Columns, tables and side-by-side images often break or shrink on a small screen.

If you need a new layout, make a copy of the template and change the copy. Keep the footer.

## Writing tips

- Put the most important information first.
- Short sentences, short paragraphs.
- One main action per email. If you need 2, make one of them a plain link.
- Make link and button text say what happens. Don't write "Click here".
- Don't put text in images. Screen readers can't read it, and many email programs don't show images until the reader allows them, to block tracking. Write the text in the email itself.
- If you add an image, describe it in the alt text.

## Limits

- The free plan sends up to **300 emails a day**. Each contact in a segment gets 1 email. Before you send, add up the contacts in the English and French segments you're sending to. If the total is more than 300, don't send. Ask the website team about moving to a paid plan. Never send one language today and the other tomorrow.
- Each email shows a "Sent with Brevo" line until we move to a paid plan.

## Never do these

- Don't send an English campaign without its French version, sent at the same time.
- Don't upload a spreadsheet (CSV) or add people by hand. People only join through the website. [Website email and Brevo](communications.md) explains why.
- Don't rename or delete the Newsletter, Promotions or Test lists.
- Don't edit the consent fields on a contact.
- Don't change the list choices on the preferences pages. The website depends on them. Ask the website team first.
- Don't send anything to the Test list. It's for the website team.

Removing someone who asks to stop is fine. Unsubscribe them or add them to the blocklist in Brevo.

## Getting help

Ask the website team about anything to do with the lists, the forms, the templates' code or how people get added.
