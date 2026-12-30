# Try-it evening waivers

Anyone who comes to a try-it evening signs a waiver online first. Coaches check the list of signed waivers at the dock.

## How people sign

The form is at `/try-paddling-waiver`. Anyone can fill it in. They don't need an account.

- 1 adult signs for themselves and for their own children under 18. They can add up to 5 children, each with their full name and date of birth.
- Every other adult who paddles signs their own form.
- The adult gives their name, date of birth, email and, if they want, a phone number. They say whether they're paddling too, and give an emergency contact with a phone number, which is required.
- They confirm "I confirm that I am at least 18 years of age and have the legal authority to agree to this waiver on behalf of myself and the children listed above." It's worded like the one on the program registration form, with "the children listed above" in place of the people being registered.
- They agree to the waiver, the concussion code of conduct and the code of conduct.

A waiver covers every try-it evening until December 31 of the year it's signed.

When someone signs:

- They get an email with the date they signed, the date the waiver is valid until, the waiver version and links to the 3 policies. It doesn't repeat the names they typed.
- The club gets a full copy by email, with everything on the form.

See [Website email and Brevo](communications.md) for who gets each email.

## Checking waivers at the dock

Coaches, coach managers and board members can see the list. Open **Try-it waivers** in the main menu (`/participants/try-it-waivers`).

The list shows this year's waivers only. For each waiver:

- When it was signed
- Who signed it
- Whether the adult is paddling
- The children, with their age when the waiver was signed
- The emergency contact and phone

Use the **Name** filter to find someone by the name of the adult who signed. It doesn't search children's names, so to find a child, search for their parent.

If a person isn't on the list, they haven't signed this year. Ask them to sign at `/try-paddling-waiver` on their phone before they go on the water.

## How long waivers are kept

Signed waivers are kept on the website for 7 years, then deleted automatically. The club's email copies stay in the club mailbox until someone deletes them.

## Waiver versions

Each signed waiver stores only a short version label, such as "Family form v4 (December 30, 2026)". The signer sees that label in their email copy. This list is the record of what each version covers. When the waiver, the concussion code, the code of conduct or the form's agreement wording changes, give the form a new version in its **Waiver version** field and add it here.

- **Family form v4 (December 30, 2026):** the first version for the live site. It links to the waiver (node 130), the concussion code of conduct (node 123) and the code of conduct (node 122), as they read in December 2026. The phone of the person signing is optional. The emergency contact's phone is required. The agreement reads "I confirm that I am at least 18 years of age and have the legal authority to agree to this waiver on behalf of myself and the children listed above.", worded like the program registration form. Valid until December 31 of the year signed.
  - Live site revision ids, to fill in after deploy:
    - Waiver (node 130): English ____, French ____
    - Concussion code of conduct (node 123): English ____, French ____
    - Code of conduct (node 122): English ____, French ____
- **Before December 30, 2026:** test versions on the 2027 refresh branch, never used on the live site.
