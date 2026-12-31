# French translations

The site is in English and French. English is the source. This page covers the interface text: labels, buttons, messages and emails that come from code and config. Page and program text is content, translated in the editor.

## Where the French lives

- Strings in code (`t()`, `|t` and `{% trans %}` in Twig, constraint messages): `html/modules/custom/picc_registration/translations/fr.po`. It holds every custom module and the theme, grouped by `#` section comments, except picc_attendance. picc_attendance has its own `translations/fr.po`, import helper and update hooks: see [attendance deployment](attendance-deployment.md).
- Config text (field labels and help, webform labels and emails, view labels, block titles): config translation files in `config/sync/language/fr/`, 1 per config item.

Don't translate in the locale UI, and never INSERT rows into `locales_target`. Those rows aren't in git, they never reach another site, and they get in the way of fr.po.

## Adding a string

1. Write the English with `t()` or `|t`. Keep it stable: a changed English string is a new string, and its French is lost.
2. Check that core or contrib doesn't already translate it the way you want: look the source up in `locales_source` and `locales_target`.
3. Add the `msgid` and `msgstr` to fr.po, under the section it belongs to. An attendance string goes in picc_attendance's fr.po instead, with a picc_attendance update hook.
4. Add the next `picc_registration_update_100NN()` in `picc_registration.install`. Its body only calls `_picc_registration_import_translations()`. The latest are `picc_registration_update_10029()` (the 2027 refresh strings) and `10030()` (below).
5. Run `drush updb`. On prod, the deploy's `drush updb` does it.

The import overwrites rows that came from a .po file (`customized = 0`). It never overwrites a row someone changed in the locale UI (`customized = 1`). Those rows win over fr.po until someone resets them.

`picc_registration_update_10030()` reset 5 old hand-made rows ("Gift cards" and "Gift card" in English, "S’inscrire à cette séance", an older log-in line and "État"). It resets a row only while its French is exactly the value it had locally (`_picc_registration_stale_customized()`). A different value, a deliberate fix on prod, is kept and logged. Then it re-imports.

## Context

When the same English word means 2 things, give it a context, so each gets its own French:

- `Coaching language`: "English", "French", "English and French" and "Mostly English" on the program cards. Without it, "French" gets the language switcher's "FR".
- `Program page`: the "Sessions" headings on program pages. Without it, they get a contrib "Session".
- `Validation`: the banner heading link constraint label.

In Twig: `'French'|t({}, {'context': 'Coaching language'})`. In fr.po, put `msgctxt "Coaching language"` above the `msgid`.

## Links in strings

Don't put a path in a translated string. Pass the URL as a `:placeholder` from the entity or a route, so each language gets its own prefix and alias. Find a refresh page by UUID, not id: the content deploy gives new pages the next id on prod. For example, the program page's "Please contact us" line gets `contact_url` from `daisyui_ext_preprocess_commerce_product()`, which loads "Contact us" by `DAISYUI_EXT_CONTACT_UUID`. If the page is missing, the sentence shows without a link.

## Wording

- The club: Club de Canoë-Kayak de l'Île Petrie.
- A program period is a "session" (as in "session d'hiver"), never a "séance".
- When a string names the checkout button, use its label, "Passer la commande". In other sentences, "payer" or "le paiement".
- Canadian French and Canada.ca style: sentence case, "courriel", a space before a colon, none before a question mark.

## Tests

`picc_registration/tests/src/Kernel/RefreshTranslationsTest.php` imports fr.po and checks the contexts, a plural, a link placeholder, the banner message quoting the field's French label, and that no `msgstr` says "séance". It also checks the 10030 reset: an unchanged row gets fr.po's French, a changed one is kept. And it checks the footer address, and that every placed menu block has a French label: menu blocks print their label as a hidden heading for screen readers.
