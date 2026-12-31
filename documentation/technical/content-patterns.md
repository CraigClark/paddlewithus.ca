# Content patterns

The HTML that page content uses in **Full HTML** body fields and custom blocks to get the 2027 layouts: heroes, cards, bands, FAQs and so on. It's for whoever edits page content and for developers changing the styles.

The styles are in the `daisyui_ext` theme:

- `html/themes/custom/daisyui_ext/css/base/content-patterns.pcss`: every pattern on this page
- `html/themes/custom/daisyui_ext/css/base/home.pcss`: home page variants (see [Home page](home-page.md))

Both are built into `dist/css/app.css`. After you change a `.pcss` file, run `npm run build` in the theme folder and commit `dist/css/app.css` with it. See the theme's [README](../../html/themes/custom/daisyui_ext/README.md). Changing content needs no rebuild.

## Rules for entering content

- **Copy a section to reuse it.** To reuse a band, callout, FAQ or other pattern, select it on another page's edit form, copy it, and paste it into the normal editing view. The Full HTML paste filter keeps the `picc-` and `btn` classes and strips other classes, such as Word's `MsoNormal`. `PastePatternsConfigTest` checks this. Pasting drops review marks (`picc-unconfirmed`). Add them again in Source.
- **To type a pattern from this page, use Source mode.** HTML pasted or typed as text in the normal view shows as text. Switch to **Source**, paste it, then switch back to edit the words.
- **No inline styles.** The paste filter strips `style="..."`. Everything on this page works with classes alone.
- **Use only the `picc-` classes and the DaisyUI button classes on this page.** Tailwind utility classes such as `mt-4` only work if the theme already uses them somewhere, so don't rely on them in body text.
- **Images go in as media embeds,** not `<img>` tags: `<drupal-media data-entity-type="media" data-entity-uuid="UUID" data-view-mode="MODE"></drupal-media>`. Alt text comes from the media item, so set it there. The view modes allowed in Full HTML (`config/sync/filter.format.full_html.yml`) are:
  - `hero` for heroes
  - `card_3x2` for cards and image with text
  - `card_4x3` for 4:3 slots
  - the `responsive_image_*` modes, such as `responsive_image_landscape` for an image with a caption
- **Buttons:** `<a class="btn btn-primary" href="...">` (green), `btn btn-secondary` (amber, only for Register), `btn btn-outline` (outlined). Button text says what happens ("Book a swim test"), not "Learn more". In the editor, select a link and pick **Button** or **Button (outline)** from the Style list next to the Link button. That adds `btn btn-primary` or `btn btn-outline btn-primary`, with no Source needed. 2 buttons in 1 paragraph sit side by side with a gap (theme CSS), so a `picc-actions` wrapper isn't needed for new buttons. Existing `picc-actions` paragraphs still work. Both styles are green, so they're for light backgrounds. On a dark background, set the class in Source instead (see below).
- **Headings:** the hero holds the page's only H1. Sections start with H2. Cards and FAQ groups use H3. Don't skip levels.
- **Page title:** a page with "Show a banner at the top of the page" on shows the banner (see Banner page title). Otherwise, when a node's body contains a `picc-hero`, the theme hides the regular page title so there's only 1 H1 (`daisyui_ext_preprocess_page_title()` in `daisyui_ext.theme`). That check goes once a dry run of the hero migration on prod lists nothing to move (see Banner page title). Other pages keep the regular title.
- **No empty boxes.** A callout, band, strip or "what changed" box must contain at least 1 `<p>` or other element. The theme hides a box with no elements inside, so text typed straight into the box with no `<p>` won't show.
- **Paths:** use the real page aliases in links. The paths below are examples.
- **French:** same markup, translated text. Keep the classes and `id`s the same in both languages.

## Patterns

### Banner page title (fields)

A Basic page can show its title on a full-width photo, with text and up to 2 buttons, from fields on the form. Use this for new pages, not the hero HTML below. The 7 pages with a hand-built hero (locally 131, 137, 159, 164, 167, 169, 170, moved December 30, 2026) move to it with `drush picc-ext:banner-migrate` (picc_ext `BannerMigrator`). It finds every page whose body has a hero, so it doesn't depend on node IDs, which differ on prod. Without `--apply` it only lists what it would do per node and language: the image (an existing primary image wins over the hero photo), the banner text from `p.picc-lead`, each `a.btn` as a button, whether the H1 matches the title (it never changes the title), and the body size before and after. With `--apply` it removes the hero section from the body, fills the fields, turns the banner on and saves 1 new revision per node with a log message. `--nids=159,169` limits it to those nodes. If a hero holds anything no field takes (another paragraph, a second image, markup inside the lead or a button, a 3rd button), the script lists it and skips that node. Fix the hero by hand, or add `--force` to move it anyway and drop what's listed. A translation without a hero (the French 131 and 137) gets the shared box and image, and its summary shows as the text. The 7 pages reach prod with the H16 content import. After that import, run `drush picc-ext:banner-migrate` on prod without `--apply`, as a check. It should say "No page has a hero section in its body. Nothing to move." If it lists a page (for example a hero page added or edited on prod after the database copy), check that page, then run it with `--apply` on prod. That's safe because the script finds pages by their hero, not by node ID. Only after a dry run that lists nothing can the theme's `picc-hero` title check go, and the "Older pages" warning in the editor guide (documentation/user/page-banner.md).

- **Show a banner at the top of the page** (`field_banner`): the same in both languages.
- **Primary image** (`field_page_primary_image`): the banner photo. It's also the share and preview image, so it always shows on the form. It's required when the box is checked. The `PiccBannerImageRequired` constraint in picc_ext checks this on every save (form, drush, migrations), and the error shows on the image field. Set the focal point when you upload. The media library form now has the focal point widget.
- **Banner text** (`field_banner_text`): 1 or 2 sentences. Leave it empty to use the summary.
- **Primary button** and **Secondary button** (`field_banner_primary`, `field_banner_secondary`): a link and its text. Under the URL, the form names the page or program a saved button points to. A button can go to a heading on the same page with its id (`#our-camps`), and the form's help says how. See [Headings and the "On this page" list](#headings-and-the-on-this-page-list).

The text and the buttons only show on the form when the box is checked. Unchecking it keeps what you entered. Text and buttons are translated, the box and the image aren't. None of these fields print in the page body or on cards.

How it renders: `daisyui_ext_preprocess_page_title()` calls `_daisyui_ext_banner()` (which hands off to `_daisyui_ext_banner_build()`, shared with the home page's Banner block, see home-page.md), on the page and in Preview (`entity.node.preview`, from the unsaved node). When the box is on and the page has a primary image, it builds the props, and `page-title.html.twig` prints the `daisyui_ext:banner` component (components/banner) in place of the plain H1. The banner holds the page's only H1, the title in the page's language. The photo is the media's `hero` view mode. The primary button is a plain `btn` (white), the secondary is `btn btn-outline` (white outline), and a button only shows with both a link and its text. The component also takes an optional line above the title (`eyebrow`, a `p.picc-eyebrow`), which only the Banner block sets. The component uses the same `.picc-hero` classes and CSS as the hand-built hero, so both look the same. Box off: the regular title, and any stored text or buttons are ignored.

Layout: on desktop the text sits in a narrow block on the left (about 40% of the width) over a dark wash that fades out by 75%, so the right side of the photo stays clear. Pick a photo with the people on the right, or set its focal point there: the hero crop is 2:1, so a wider photo can slide sideways. On tablets the text block is about half the width. On phones the photo (16:9, from the `hero_phone_16x9_720` and `_1200` focal point styles, so the focal point decides the crop) sits on top and the text is on green below it, sized so the title, the text and the button fit above the Register bar on a 390x780 screen.

Don't tick "Show a banner at the top of the page" on a page that still has a hero section in its body: the page would show 2 banners and 2 H1s. The migration (3c) moves those 7 pages.

### Hero

A photo across the full width, with the H1, a lead line and buttons on it. Put it first in the body.

```html
<section class="picc-hero">
  <drupal-media data-entity-type="media" data-entity-uuid="UUID" data-view-mode="hero"></drupal-media>
  <div class="picc-hero__body">
    <h1>Paddling summer camps in Orléans</h1>
    <p class="picc-lead">One or 2 sentences about the page.</p>
    <p class="picc-actions"><a class="btn" href="#camps">See the camps</a></p>
  </div>
</section>
```

On the hero, use `btn` with no colour class for a white button, and `btn btn-outline` for a white outline button.

On desktop the left side of the photo is darkened behind the text, so pick photos whose subject is on the right half. On phones (under 768px) the photo sits on top at 4:3 and the text goes below it on club green.

### Date strip

1 line and a button, for example for the registration date.

```html
<div class="picc-strip">
  <p>Summer registration opens January 11, 2027.</p>
  <a class="btn btn-sm" href="/stay-loop?interests[0]=camps">Get camp news by email</a>
</div>
```

### Sections and background bands

On a page without a hero, a `picc-lead` as the first thing in the body gets 2.5rem of space below it, as a page intro.

A plain section has space above and below. A band adds a colour that runs to the edges of the screen, with the text staying in the page column.

```html
<section class="picc-section">
  <h2>Why families choose us</h2>
  <p class="picc-lead">One line under the heading.</p>
  ...
</section>

<section class="picc-band picc-band--grey">...</section>   <!-- light grey -->
<section class="picc-band picc-band--green">...</section>  <!-- light green -->
<section class="picc-band picc-band--dark">...</section>   <!-- club green with white text -->
```

### Card row

Cards side by side. `picc-cards` fits as many cards as there's room for, each at least 16rem wide, which is 3 in the page column. On phones they stack. `picc-cards picc-cards--2` makes wider cards, 2 across.

A row of exactly 4 cards, link cards included, is 1 column on phones, 2 by 2 from 36rem and 4 across from 56rem, so no card sits alone on a row. The rule counts only `.picc-card` children (`.picc-cards:has(> .picc-card:nth-last-child(1 of .picc-card):nth-child(4 of .picc-card))`), so the `<br>`s CKEditor adds between link cards don't matter.

```html
<div class="picc-cards">
  <div class="picc-card">
    <drupal-media data-entity-type="media" data-entity-uuid="UUID" data-view-mode="card_3x2"></drupal-media>
    <div class="picc-card__body">
      <h3>Nature preserve</h3>
      <p>1 or 2 sentences.</p>
      <p><a href="/en/nature">A nature preserve in Orléans</a></p>
    </div>
  </div>
  ...
</div>
```

A card without a photo works too: leave out the `drupal-media`. Put the button or link last in `picc-card__body` (an `<a>`, a `.btn`, or a `<p>` holding only 1 link). It then sits at the bottom of the card, so cards in a row line up. Anything after it stops this.

### Card with a details list

A card with a list of key facts. The details list also works on its own, outside a card, where it gets a border.

```html
<div class="picc-card">
  <drupal-media data-entity-type="media" data-entity-uuid="UUID" data-view-mode="card_3x2"></drupal-media>
  <div class="picc-card__body">
    <h3>Program name</h3>
    <p>1 sentence about it.</p>
    <dl class="picc-details">
      <dt>Ages</dt><dd>7 to 12</dd>
      <dt>Length</dt><dd>1 week</dd>
      <dt>Language</dt><dd>English and French</dd>
    </dl>
    <p class="picc-small">A small note above the button.</p>
    <a class="btn btn-primary" href="/en/program/...">See sessions and register</a>
  </div>
</div>
```

The camp, sprint and adult program cards on the camps, sprint team and adults pages aren't hand-written. They're the `programs` view blocks, embedded in the page body:

- `block_camps`: summer camps (program type Summer camp) and Mini Canoe.
- `block_sprint`: sprint programs (program type Sprint), without adult sprint (audience Adult).
- `block_adults`: programs for adults (audience Adult).

To add program cards to a page, use the **Insert cards or block** button on the editor toolbar (Full HTML), after Insert Media. It opens a "Program cards" list: Summer camps, Sprint programs (not adult sprint), Programs for adults, Programs with a sale price (`block_sale`: products with an active sale campaign), All programs, grouped by type. Pick one and choose **Insert**. To change the cards later, select them and click the button again. The editor shows the cards, and the body stores a tag like this:

```html
<ck5-block-embed data-plugin-id="view_block" data-plugin-config="{&quot;block_id&quot;:&quot;{\u0022view_id\u0022:\u0022programs\u0022,\u0022display_id\u0022:\u0022block_sprint\u0022}&quot;}"></ck5-block-embed>
```

Don't type the tag in Source. Content editors have the button's permission ("use ck5 block embed button"). The list comes from picc_ext: `picc_ext_ck5_block_embed_info_alter()` turns off the module's content and theme block types, and runs view blocks through `ProgramCards`, which lists only these 5 `programs` displays by plain name. The module calls the button "Embed Block". picc_ext renames it: `BlockEmbedButton` (through `picc_ext_ckeditor5_plugin_info_alter()`) sets the tooltip and dialog title, `RouteSubscriber` sets the dialog page title, and a form alter names the dialog's button "Insert". To offer a new card block, add its display to `ProgramCards::displays()`. `ProgramCards` extends the module's `ViewBlock` and replaces the options its form builds, so a module update that changes that form can break the list. `BlockEmbedPickerTest` checks the list, and a saved value the list doesn't have falls back to the first choice.

### Image and text side by side

```html
<section class="picc-split">
  <drupal-media data-entity-type="media" data-entity-uuid="UUID" data-view-mode="card_3x2"></drupal-media>
  <div>
    <h2>Caring for the island</h2>
    <p>...</p>
  </div>
</section>
```

Add `picc-split--reverse` to put the photo on the right. The photo goes on top whenever the column is narrower than about 46rem, so on tablets too.

### Image with a caption

```html
<figure class="picc-figure">
  <drupal-media data-entity-type="media" data-entity-uuid="UUID" data-view-mode="responsive_image_landscape"></drupal-media>
  <figcaption>What the photo shows.</figcaption>
</figure>
```

### Questions (FAQ)

Each question opens and closes. Keep answers to 1 to 3 sentences and link to a longer page for more.

```html
<section class="picc-section">
  <h2>Questions parents ask</h2>
  <div class="picc-faq">
    <details>
      <summary>The question?</summary>
      <p>The answer.</p>
    </details>
    ...
  </div>
  <p><a href="/en/camp-parent-guide">Read the full camp parent guide</a></p>
</section>
```

### Link list

A few next steps as boxes, each with a short line.

```html
<ul class="picc-links">
  <li><a href="/en/swim-test"><strong>Book a free swim test</strong><span>1 short line about it.</span></a></li>
  <li><a href="/en/how-to-register"><strong>How to register</strong><span>1 short line about it.</span></a></li>
</ul>
```

The short line's style is on the link, and the title in `<strong>` overrides it. The `<span>` is optional: pasting into the editor removes every span (the Full HTML paste filter in `editor.editor.full_html.yml`), and the box looks the same without it.

### Callout

A box that stands out from the page. There are 3 kinds:

```html
<div class="picc-callout">                       <!-- light green -->
  <h2>Loved camp? Try racing</h2>
  <p>...</p>
  <p class="picc-actions"><a class="btn btn-primary" href="...">...</a></p>
</div>

<div class="picc-callout picc-callout--dark">    <!-- club green, white text -->
  ...
</div>

<div class="picc-callout picc-callout--note">    <!-- pale amber: an important notice, such as holidays -->
  <p>...</p>
</div>
```

On a dark callout, use `btn` with no colour class for a white button.

The same goes for every dark background (the hero, `picc-band--dark`, `picc-callout--dark`) and the date strip: a plain `btn` is white and `btn btn-outline` is a white outline. On these, hover and focus fill white with green text, with a white focus ring.

### Checklist

Short items with a check mark, in a grid. A checklist shows at most 3 columns, so a list of 5 doesn't leave 1 item alone on a row. Narrower screens drop to 2 columns or 1. Inside a `picc-split`, a checklist is 1 column of compact rows.

```html
<ul class="picc-checklist">
  <li>Bilingual</li>
  <li>CPR and first aid</li>
</ul>
```

### Timeline

Years on the left, what happened on the right.

```html
<dl class="picc-timeline">
  <dt>2012</dt><dd>What happened that year.</dd>
  <dt>2015</dt><dd>What happened that year.</dd>
</dl>
```

### Headings and the "On this page" list

Every Heading 2 in body text gets an id from its text, so a link can point at it. The `picc_heading_ids` filter (picc_ext, `HeadingAnchors`) adds it at render, in full_html and basic_html. Nothing is stored in the body.

- The id is the heading's text in lowercase with hyphens, with accents and punctuation dropped: "Our camps" is `#our-camps`, "Été à l'île" is `#ete-a-l-ile`.
- Each language has its own headings, so its own ids. A link to a heading on the French page uses the French heading.
- Renaming a heading changes its id, so a link to it stops working. A banner button can't break that way: the `PiccBannerHeadingLink` constraint (picc_ext, next to `PiccBannerImageRequired`) stops the save when a button's `#link` isn't an id in that translation's body, and names the button. It only checks when the banner is on, and only `#` links. Kernel `BannerHeadingLinkTest` covers it. Links in body text aren't checked. It reads the stored body, so a button can't point to a heading inside an embedded block: that heading only gets its id at render, and the save fails. No page does this today (content block embeds are off).
- A jump to a heading lands 1rem below the top, and below the admin toolbar when signed in (`scroll-margin-top` with `--drupal-displace-offset-top` on `h2[id]` and `section[id]`, every screen size). Unit `AnchorScrollCssTest` (theme) checks the built CSS.
- An h2 that already has an id keeps it. An empty heading gets none. The same text twice gets `-2`, `-3`.
- When a wrapper around the heading already has the same id (the sections on the camp parent guide), the heading gets none, so the page has no duplicate id.
- An embedded block's text runs the filter on its own, so its Heading 2s get ids too, and the list shows them. Ids are unique within each text, so 2 texts on 1 page could repeat one. None do today (checked on every published page, December 30, 2026).

For a long page such as the camp parent guide, tick **Show 'On this page' list** on the page. The theme builds the list from the page's Heading 2s, beside the text on a computer and on top on a phone. A lead paragraph at the top of the body stays above it. The list uses the ids above, so there's nothing to write by hand. Its "On this page" label is a new string, on the French translation list.

Don't build the list by hand with `picc-with-toc` and `nav.picc-toc` any more. `drush picc-ext:migrate-markup --pattern=anchors` removed the old one from the guide (refresh H15 row A). It also pointed in-page links at heading ids: `#camps` became `#our-camps` on the summer camps page, and `#programs` became `#find-your-program` for adults. The wrapper ids (`camps`, `programs` and the others) stay until the sections are unwrapped, so old bookmarks still land.

The migrator was for the local move only (December 30, 2026). Prod gets the converted pages from the H16 content import. After that import, run `drush picc-ext:migrate-markup --pattern=anchors` on prod without `--apply`, as a check. It must say "Nothing to change." If it lists changes, the import didn't bring the converted pages, so stop and check. Don't add `--apply` on prod.

Tests:
- Unit `HeadingAnchorsTest` (picc_ext): the slug rules (accents, French, empty headings, -2 and -3, stored ids kept, the wrapper skip), a second pass changes nothing, and `headings()` lists only anchored h2s.
- Unit `HeadingAnchorsConfigTest`: the filter is on in full_html and basic_html, after "Limit allowed HTML" and before the corrector and embeds. The box is a boolean, not translatable, on the page form and hidden on every display.
- Unit `AnchorsConverterTest`: real bodies from the camp parent guide and the summer camps page. The list is removed and unwrapped, links map to heading ids, missing targets are listed, and a second run changes nothing.
- Kernel `HeadingAnchorsTest`: the filter in both kinds of format, the migration (a dry run saves nothing, every translation gets its own heading id, the revision log, a second run changes nothing), and the theme's list (markup, lead above, the body's cache tags, box off).

### Eyebrow

A short label above a heading or at the top of a card, in amber capitals.

```html
<p class="picc-eyebrow">Ages 7 to 12</p>
```

### Card that is 1 link

For cards where the whole card goes to 1 page. Use `<a class="picc-card">` in place of `<div class="picc-card">`, and don't put other links inside. Add `picc-cards--path` to the row for narrow cards with 4:3 photos, as on the home page. It shows 3 across on desktop (from 56rem), 2 on tablets, and compact rows with the photo on the left on phones (under 40rem). Any number of cards works: a short last row sits in the middle (5 cards: 3, then 2 centred on desktop, and 2, 2, then 1 centred on tablets).

Give the photo in a link card an empty alt: put `alt="&quot;&quot;"` on its `<drupal-media>` tag, which is what the CKEditor "decorative image" option saves. The card's title is already the link text, so screen readers shouldn't read the photo too.

```html
<div class="picc-cards picc-cards--path">
  <a class="picc-card" href="...">
    <drupal-media alt="&quot;&quot;" data-entity-type="media" data-entity-uuid="UUID" data-view-mode="card_4x3"></drupal-media>
    <div class="picc-card__body">
      <p class="picc-eyebrow">Ages 4 to 8</p>
      <h3>Program name</h3>
      <p>1 sentence.</p>
    </div>
  </a>
</div>
```

### Chips

A row of short links shown as pills.

```html
<ul class="picc-chips">
  <li><a href="...">Dragon boat</a></li>
  <li><a href="...">Recreational kayaking</a></li>
</ul>
```

### Thank-you band

1 slim line that links to the donors page.

```html
<div class="picc-thanks">
  <h2>Thank you</h2>
  <p>1 sentence.</p>
  <a href="...">See everyone who has given</a>
</div>
```

### Tables

Avoid tables in body text. Body tables get no special styles and don't scroll in their own box, so a wide one makes the page scroll sideways on a phone. Use a `picc-details` list or a `picc-checklist` instead.

Views tables, such as the coaches' try-it waivers list, do scroll inside their own box (`.view-content:has(> table)` in `base.pcss`).

## Marks for review drafts

These marks are for drafts only. Take them all out before a page goes live.

### Unconfirmed facts

Wrap a fact that isn't settled yet, such as a date, an age, a price or a name, in `<span class="picc-unconfirmed">`. It shows with an amber highlight, a dotted underline and a small "To confirm" label ("À confirmer" on French pages), so reviewers can see what still needs an answer. Wrap only the fact, not the whole sentence.

```html
<p>Drop-off starts at <span class="picc-unconfirmed">8:30 am</span>.</p>
```

Once the fact is confirmed, remove the span and keep the text, or fix the text.

### What changed

Shows reviewers what changed on a policy draft.

```html
<div class="picc-changes">
  <p><strong>What changed:</strong> 1 or 2 plain sentences.</p>
</div>

<p>You can pay by credit card<del> or e-transfer</del>.</p>
<p><ins>The new sentence.</ins></p>
```

- `<del>` shows removed text in red with a line through it.
- `<ins>` shows added text in green, underlined.
- `picc-changes` is a pale amber box with an amber bar on the left, for a plain summary at the top. `policy-review-note` is styled the same way and is also a review-only box.

Before go-live, remove the `<del>` text, unwrap the `<ins>` text, and delete every `picc-changes` and `policy-review-note` box and every `picc-unconfirmed` span.
