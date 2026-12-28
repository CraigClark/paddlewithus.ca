# Content patterns

The HTML that page content uses in **Full HTML** body fields and custom blocks to get the 2027 layouts: heroes, cards, bands, FAQs and so on. It's for whoever edits page content and for developers changing the styles.

The styles are in the `daisyui_ext` theme:

- `html/themes/custom/daisyui_ext/css/base/content-patterns.pcss`: every pattern on this page
- `html/themes/custom/daisyui_ext/css/base/home.pcss`: home page variants (see [Home page](home-page.md))

Both are built into `dist/css/app.css`. After you change a `.pcss` file, run `npm run build` in the theme folder and commit `dist/css/app.css` with it. See the theme's [README](../../html/themes/custom/daisyui_ext/README.md). Changing content needs no rebuild.

## Rules for entering content

- **Use Source mode.** Paste or type the HTML in CKEditor's Source view. When you paste into the normal editing view, the Full HTML paste filter removes `class` and `style` attributes, and the patterns lose their classes.
- **No inline styles.** The paste filter strips `style="..."`. Everything on this page works with classes alone.
- **Use only the `picc-` classes and the DaisyUI button classes on this page.** Tailwind utility classes such as `mt-4` only work if the theme already uses them somewhere, so don't rely on them in body text.
- **Images go in as media embeds,** not `<img>` tags: `<drupal-media data-entity-type="media" data-entity-uuid="UUID" data-view-mode="MODE"></drupal-media>`. Alt text comes from the media item, so set it there. The view modes allowed in Full HTML (`config/sync/filter.format.full_html.yml`) are:
  - `hero` for heroes
  - `card_3x2` for cards and image with text
  - `card_4x3` for 4:3 slots
  - the `responsive_image_*` modes, such as `responsive_image_landscape` for an image with a caption
- **Buttons:** `<a class="btn btn-primary" href="...">` (green), `btn btn-secondary` (amber, only for Register), `btn btn-outline` (outlined). Button text says what happens ("Book a swim test"), not "Learn more".
- **Headings:** the hero holds the page's only H1. Sections start with H2. Cards and FAQ groups use H3. Don't skip levels.
- **Page title:** when a node's body contains a `picc-hero`, the theme hides the regular page title so there's only 1 H1 (`daisyui_ext_preprocess_page_title()` in `daisyui_ext.theme`). Pages without a hero keep the regular title.
- **No empty boxes.** A callout, band, strip or "what changed" box must contain at least 1 `<p>` or other element. The theme hides a box with no elements inside, so text typed straight into the box with no `<p>` won't show.
- **Paths:** use the real page aliases in links. The paths below are examples.
- **French:** same markup, translated text. Keep the classes and `id`s the same in both languages.

## Patterns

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
  <a class="btn btn-sm" href="/form/newsletter-signup?interests[]=camps">Get camp news by email</a>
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

The camp and adult program cards on the camps and adults pages aren't hand-written. They're the `programs` view blocks `block_camps` and `block_adults`, embedded in the page body.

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

### Table of contents

For long pages such as the camp parent guide. The menu sticks to the side on desktop and sits on top on phones. Each section needs an `id` that matches its link. Use short lowercase ids with hyphens, the same in English and French.

```html
<div class="picc-with-toc">
  <nav class="picc-toc" aria-label="On this page">
    <p>On this page</p>
    <ul>
      <li><a href="#before-camp">Before camp</a></li>
      <li><a href="#swim-test">The swim test</a></li>
    </ul>
  </nav>
  <div class="picc-toc-content">
    <section id="before-camp">
      <h2>Before camp</h2>
      <p>...</p>
    </section>
    <section id="swim-test">
      <h2>The swim test</h2>
      <p>...</p>
    </section>
  </div>
</div>
```

In French, translate the `aria-label` ("Sur cette page") and the "On this page" line.

### Eyebrow

A short label above a heading or at the top of a card, in amber capitals.

```html
<p class="picc-eyebrow">Ages 7 to 12</p>
```

### Card that is 1 link

For cards where the whole card goes to 1 page. Use `<a class="picc-card">` in place of `<div class="picc-card">`, and don't put other links inside. Add `picc-cards--path` to the row for 6 narrow cards with 4:3 photos, as on the home page. It shows 3 across on desktop (from 56rem), 2 on tablets, and compact rows with the photo on the left on phones (under 40rem). Use 6 cards so none sits alone.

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
