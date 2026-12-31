# daisyui_ext

This starterkit serves as a foundation for building your own theme based on DaisyUI. It utilizes Vite for CSS compilation and provides best practices for organizing your CSS files.

## Usage

See the [Starterkit documentation on Drupal.org](https://www.drupal.org/docs/core-modules-and-themes/core-themes/starterkit-theme).

Example command to generate your theme from your `web` folder

```bash
php core/scripts/drupal generate-theme my_daisyui_theme --starterkit daisyui_ext --path themes/custom
```

Then go to the new theme and run these commands to generate the CSS files:
- `npm install`
- `npm run build`

After that you can enable your theme under: `/admin/appearance` in the Drupal UI.

## CSS structure:

### File Types
* `.pcss files`: These are source files that are imported into other files. They are not directly processed by Vite to create standalone CSS files.
* `.pcss.css files under css`: These files are processed by Vite to generate the final CSS output. They are included in the build process and result in standalone CSS files.
* `.pcss.css files within the components directory` are automatically loaded by SDC, ensuring that the resulting CSS is available for use in your theme.
```
# Example Card component CSS file.
@reference '../../css/app.pcss';

.card-title {
  @apply text-2xl;
}
```
### Configure TailwindCSS and DaisyUI
Tailwind CSS can be configured under `tailwind.config.pcss` and DaisyUI can be configured under `css/plugins/daisyui.config.pcss`.
Additional Tailwind CSS plugins should included in the app.pcss as Tailwind Typography plugin that is already in the starterkit under `css/plugins/tailwindcss.typography.config.pcss`.

### DaisyUI themes
DaisyUI themes are placed under css/themes/theme.pcss.css and must included in `daisyui_ext.libraries.yml`.

For a detailed documentation on how to deal with DaisyUI themes, please refer to the _Working with DaisyUI themes_ section below.

### Using NPM

#### Setup NPM
- `npm install`

#### Build CSS (uses Vite)
- ``
```
❯ npm run build

> build
> NODE_ENV=production  vite build --emptyOutDir
```

#### Development (with watching, without mimyifing/compressing CSS)
- ```npm run dev``` to build both a CSS file and rebuild when a file is updated
```
❯ npm run dev
```

## Update DaisyUI and/or TailwindCSS

- ```npm update```
- ```npm run build```

### Clear cache
- ```drush cache:rebuild```

## Working with DaisyUI themes

### Updating an existing theme

Let's focus on the DaiysUI Dark theme override already there in the starterkit, provided as an example.

#### Updating new .pcss.css file

In the `css/themes/dark.pcss.css` file the primary color of the theme has been overriden as follows:

```
/**
 * Use this file to override DaisyUI dark theme,
 * Or add your own themes.
 */

@plugin "daisyui/theme" {
  name: "dark";
  --color-primary: oklch(55% 0.3 240);
}
```

#### Building the new DiasyUI package

`npm run build` has been already run for this change and has generated the `dist/css/themes/dark.css` file.

#### Updating the DaisyUI library

In order for the theme to be aware of this theme, the `my_daisyui_theme.libraries.yml` declares the library as follows:
```
daisyui:
  css:
    theme:
      ...
      "dist/css/themes/dark.css": { minified: true }
```

#### About UI Skins awarness

As the UI Skins definition of this theme is already present in the parent theme, nothing has to be updated on this part.

The Dark DaisyUI theme is available under `/admin/appearance/settings/my_daisyui_theme` in the theme section.

### Adding a new (random) theme

#### Adding new .pcss.css file

To add a new (random) theme, a new `css/themes/random.pcss.css` file must be created:
```
/**
 * Use this file to add DaisyUI random theme,
 * Or add your own themes.
 */
@plugin "daisyui/theme" {
  name: "random";
  default: false;
  prefersdark: false;
  color-scheme: "random";
  --color-base-100: oklch(98% 0.026 102.212);
  --color-base-200: oklch(97% 0.071 103.193);
  --color-base-300: oklch(94% 0.129 101.54);
  --color-base-content: oklch(42% 0.095 57.708);
  --color-primary: oklch(75% 0.183 55.934);
  --color-primary-content: oklch(26% 0.079 36.259);
  --color-secondary: oklch(70% 0.015 286.067);
  --color-secondary-content: oklch(14% 0.005 285.823);
  --color-accent: oklch(79% 0.209 151.711);
  --color-accent-content: oklch(26% 0.065 152.934);
  --color-neutral: oklch(47% 0.114 61.907);
  --color-neutral-content: oklch(98% 0.026 102.212);
  --color-info: oklch(74% 0.16 232.661);
  --color-info-content: oklch(29% 0.066 243.157);
  --color-success: oklch(84% 0.238 128.85);
  --color-success-content: oklch(27% 0.072 132.109);
  --color-warning: oklch(85% 0.199 91.936);
  --color-warning-content: oklch(28% 0.066 53.813);
  --color-error: oklch(71% 0.194 13.428);
  --color-error-content: oklch(27% 0.105 12.094);
  --radius-selector: 0rem;
  --radius-field: 0.5rem;
  --radius-box: 0rem;
  --size-selector: 0.25rem;
  --size-field: 0.25rem;
  --border: 1px;
  --depth: 1;
  --noise: 1;
}
```

#### Building the new DiasyUI package

Run the `npm run build` command to generate  the `dist/css/themes/random.css` file.

#### Updating the DaisyUI library

In order for the theme to be aware of this theme, the `my_daisyui_theme.libraries.yml` declares the library as follows:
```
daisyui:
  css:
    theme:
      ...
      "dist/css/themes/random.css": { minified: true }
```

#### Adding or updating the ui_skins.themes.yml file

If `my_daisyui_theme.ui_skins.themes.yml` file doesn't exist in your theme, just create it.

In order to use this new DaisyUI theme as configuration thanks to UI Skins modules, add a new definition to the `my_daisyui_theme.ui_skins.themes.yml` file as follows:

```
random:
  label: "Random"
  label_context: "color"
  key: "data-theme"
  target: html
```

Clear cache: ```drush cache:rebuild```

The new Random DaisyUI theme will be available under `/admin/appearance/settings/my_daisyui_theme` in the `theme` section.

## Tests

`tests/src/Kernel/DaisyuiExtPreprocessTest.php` covers the theme's PHP hooks in `daisyui_ext.theme` and the session card template:

- `daisyui_ext_preprocess_field()`: embedded photos get no hidden "Image" label, and other fields still get their changes.
- `daisyui_ext_preprocess_block()`: only the phone menu block is renamed "Menu". The desktop one stays "Main navigation".
- `daisyui_ext_preprocess_commerce_product()`: on activity products, `signup_url` is the link to the sign-up page (node 156) for "Get an email when registration opens" and "Get an email when new sessions are posted", with `?interests[0]=camps` on summer camp products. `session_count` is set. The `user.roles:authenticated` cache context stays.
- `daisyui_ext_preprocess_views_view_fields()` on session cards: `session_label` is the session title without the program name. On a French page, a session with no French version gets French dates from `_picc_registration_session_title()`. Before registration opens, `registration_opens` is set, and the card's cache gets the product's tags and a max-age that ends at the opening time.
- `daisyui_ext_form_alter()` on the family member form: the birth date input is named "Birth date", not "Date" (`_daisyui_ext_datetime_date_title()`).
- `daisyui_ext_preprocess_views_view_unformatted()` on `/program`: each group heading is the program type in the page's language, also when the group's first program isn't translated. On program pages, `family_discounts` is the set of family discounts most sessions share, printed once above the session cards. Session cards that differ get `session_discounts` or `no_family_discount`.
- `templates/forms/form-element.html.twig`: a single field is wrapped in a div, even where the base theme asks for a fieldset, because a field has a label, not a legend. Groups of radios and checkboxes keep their fieldset and legend (`fieldset.html.twig`).
- Prices on program cards and session cards use `picc_ext_format_price()` (Commerce's currency formatter, no cents on whole dollars): "$325" and "325 $". Card dates use `_picc_registration_date_range()`, like the session titles. On the swim test page, `swim_test` gives the closed box its own text until times are posted.
- `daisyui_ext_preprocess_form_element()`: vertical tabs print no "Vertical Tabs" label.
- `daisyui_ext_preprocess_field()` on a page's body: when **Show 'On this page' list** is ticked, `_daisyui_ext_body_toc()` wraps the body in `.picc-with-toc` with a `nav.picc-toc` list of its Heading 2s. It reads the ids from the filtered body with picc_ext's `HeadingAnchors::headings()`, the same rules as the `picc_heading_ids` filter, so every link has a target. A `p.picc-lead` at the top stays above the list. Tested in picc_ext's Kernel `HeadingAnchorsTest::testBodyToc`.
- `daisyui_ext_form_views_form_commerce_cart_form_default_alter()`: on the cart, **Checkout** is the primary button and "Register for more activities" is an outline button.

- The session card template (`views-view-fields--variant-session--block-session.html.twig`): a full session shows the disabled "Session full" button, or "Full for now" plus "Some places are in carts that haven't been checked out yet. Check back tomorrow." when `spots_held` is set. Before registration opens, a card shows "Opens @date" and no register link.
- `tests/src/Unit/ProgramsViewConfigTest.php` checks the `programs` view: every display falls back to the program's original language and renders in the page's language, the camp cards take type 107, the sprint cards take type 108 without adults, and the card orders (season, program type and display order, with empty values last). It also checks that Season and Display order are on the program form and hidden on program pages.
- `tests/src/Unit/HomeBlocksConfigTest.php` checks the order of the home page blocks, with "Why families choose us" after the stories feed.
- `tests/src/Unit/LinkListCssTest.php` checks the link list in the built CSS: the short line's style is on the link, the `<strong>` title overrides it, and there's no `.picc-links span` rule.
- `tests/src/Unit/VariantSessionViewConfigTest.php` checks the `variant_session` view config: no filter on the page's language, `default_langcode = 1` on the session and its program, and `rendering_language` set to the interface language on every display.
- The activity product template: the "Registration opens" box with the **Get an email when registration opens** button, and the "No sessions are open right now" box.

Run it with:

```
ddev exec "SIMPLETEST_DB=sqlite://localhost//tmp/daisyui-ext-test.sqlite SIMPLETEST_BASE_URL=http://localhost vendor/bin/phpunit -c html/core html/themes/custom/daisyui_ext/tests"
```
