# Home page

How the home page is put together, and where to go to change each part.

## The short version

The home page is a Views page at `/home`, set as the front page in **Configuration > Basic site settings** (`system.site:page.front`). The view itself only lists stories. Everything else on the page is a custom block placed in the theme's Content region, shown only on `<front>`.

From top to bottom:

| Order | What you see | What it is | Edit it at |
|---|---|---|---|
| 1 | Hero: eyebrow, H1, lead, 2 buttons, photo | Banner block "Home hero" (block content 19, UUID `857d617e-d7f0-41b9-b726-ef4bf311006e`), block `daisyui_ext_home_hero` | Content > Blocks |
| 2 | Registration strip | Custom block "Home registration strip" (12), block `daisyui_ext_home_registration_strip` | Content > Blocks |
| 3 | "Start at camp. Go as far as you want." and 5 program cards | Custom block "Home program path" (13), block `daisyui_ext_home_program_path` | Content > Blocks |
| 4 | "What's happening at the club": 1 large story and up to 2 small ones | The `front_page_feed` view (page display `page_1`), printed by the Main page content block | Content (story nodes) |
| 5 | "Why families choose us" | Custom block "Home why families choose us" (17), block `daisyui_ext_home_why_families` | Content > Blocks |
| 6 | "Not racing? Paddle with us anyway." | Custom block "Home not racing" (14), block `daisyui_ext_home_not_racing` | Content > Blocks |
| 7 | Thank you band | Custom block "Home thank you" (15), block `daisyui_ext_home_thank_you` | Content > Blocks |
| 8 | Newsletter callout | Custom block "Home newsletter" (16), block `daisyui_ext_home_newsletter` | Content > Blocks |

The order comes from the block weights in **Structure > Block layout > DaisyUI Ext**, Content region. The Main page content block (`daisyui_ext_content`, weight 5) sits between the program path (3) and Why families choose us (6). Not racing is 7, Thank you 8 and Newsletter 9. Every home block has its own weight. That's where the stories appear.

## Custom blocks

The hero is a `banner` custom block: fields, not HTML (see [The hero](#the-hero) below). The others are `basic` custom blocks with one body field in the Full HTML format. Their layout comes from `picc-*` classes in that HTML, not from a template. The hero used to be one of them, and its HTML was:

```html
<section class="picc-hero">
  <div class="picc-hero__body">
    <p class="picc-eyebrow">...</p>
    <h1>...</h1>
    <p class="picc-lead">...</p>
    <p class="picc-actions"><a class="btn ...">...</a></p>
  </div>
  <!-- media embed -->
</section>
```

The classes are styled in `css/base/content-patterns.pcss` (shared with other pages) and `css/base/home.pcss` (home only). [Content patterns](content-patterns.md) lists every class, with examples.

After you change a `.pcss` file, rebuild the theme so `dist/css/app.css` updates: run `npm run build` in `html/themes/custom/daisyui_ext` (see the theme's [README](../../html/themes/custom/daisyui_ext/README.md)). `dist/css/app.css` is committed, so commit it with the `.pcss` change. Editing block text needs no rebuild.

To add a new section, create a `basic` custom block, place it in the Content region with **Pages: `<front>`**, and give it a weight that puts it where you want. Copy the markup of an existing block so it picks up the same styles.

The custom blocks and their text are content, not config. A config import moves the block placements (`config/sync/block.block.daisyui_ext_home_*.yml`), but not the HTML inside them. Carry the block content separately when you deploy. Each block placement points at its custom block by UUID (`plugin: 'block_content:<uuid>'`), so the custom blocks must already exist on the target site with the same UUIDs before you import the config. If they don't, the placements show nothing.

## The hero

The hero is a Banner block (block type `banner`), so editors fill in fields: Line above the title, Title, Text, Photo, Primary button and Secondary button. The theme renders it with the same `daisyui_ext:banner` component as the page banners: `daisyui_ext_preprocess_block()` swaps the block's content for the component when the block is a banner, and `_daisyui_ext_banner_build()` (shared with the page title banner) builds the props in the page language with the block, photo and photo access cacheability. The Title field is the H1. The block description ("Home hero") is only an admin label. If the photo is missing or unpublished, the block shows nothing.

Block 11, the old `basic` hero, was moved into it with `drush picc-ext:home-banner-migrate` (`HomeBannerMigrator` in picc_ext). The script lists what it would do, and only saves with `--apply`. It reads the hero section from the block the placement shows, creates the Banner block with the fixed UUID in `HomeBannerMigrator::UUID`, points the placement at it, and sends the old block to the Trash. Button links are found by their `data-entity-uuid`, since node IDs differ between sites. It refuses if the hero holds anything no field takes, and it reports languages with no translation. Block 11 had no French, so content adds the French on the Banner block. The script was for the local move only (December 30, 2026). Prod gets the Banner block, with its fixed UUID, from the content deploy after the config import (the type and fields have to exist first), then a cache rebuild. Block 11 never goes there and the script never runs there.

## The H1

The hero block holds the page's only H1. The theme hides the normal page title on the front page so there aren't 2:

- `daisyui_ext_preprocess_page_title()` in `daisyui_ext.theme` sets the title to nothing when `path.matcher` says it's the front page.
- The Page title block (`daisyui_ext_page_title`) is also set to hide on `<front>`.

If you remove the hero, put an H1 somewhere else on the page.

The hero uses the same `picc-hero` styles as the page banners (content-patterns.md). On phones, `home.pcss` makes its title smaller and puts the 2 buttons side by side, scoped to `#block-daisyui-ext-home-hero`. The buttons are at least 44px tall. Below 380px the button text is a little smaller so they still fit side by side. Both buttons end above the fixed Register bar on 390x780 (at 642) and 360x740 (at 652) screens. If they ever wrap, each one takes the full width.

## Stories

The stories section is the `front_page_feed` view:

- Published `story` nodes in the current interface language
- Hidden once the story's "Remove from home on" date (`field_date_control`) has passed
- Sorted sticky first, then newest first
- 3 stories, shown with the `teaser` view mode

Templates:

- `templates/view/views-view-unformatted--front-page-feed.html.twig` prints the section heading ("What's happening at the club"). It makes the first story large and the rest compact.
- `templates/node/node--story--teaser.html.twig` prints each card. The whole card links to the story. If the story has "Redirect to a different page" turned on, the card links to the redirect destination instead.

Story fields used on the home page:

| Field | Label | Used for |
|---|---|---|
| `field_page_primary_image` | Primary image | The card image |
| `field_summary` | Summary | The card text |
| `field_link_text` | Link text | The card's link text |
| `field_date_control` | Remove from home on | When the story drops off the home page |
| `field_redirect`, `field_redirect_destination` | Redirect to a different page, Redirect destination | Where the card links to. `picc_ext`'s `NodeRedirectSubscriber` also sends visitors there from the story's own page. |

To put a story at the top, make it sticky. To take one off the home page without unpublishing it, set "Remove from home on".

Admins with the "skip node redirect" permission see the story itself when they open a redirected story. Everyone else is sent to the destination.

## Other blocks that can show on the home page

- **Evening program status** (`evening_prog`, Highlighted region): the "tonight's program" banner. It's turned off (`status: false`), since commit 6816565 (October 5, 2026). When it's on, it's served through a cached JavaScript hole-punch, so the page cache still works. See commits 840f63c and c4b1ad9.

## French

The home custom blocks (11 to 17) are English only for now. On `/fr` they show in English until the translation pass adds French translations of each block. The stories view filters by interface language, so French stories show on `/fr`.

## Metatags

The front page has its own metatag defaults: `config/sync/metatag.metatag_defaults.front.yml`.
