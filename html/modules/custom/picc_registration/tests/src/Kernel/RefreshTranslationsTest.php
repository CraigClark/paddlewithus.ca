<?php

namespace Drupal\Tests\picc_registration\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks the 2027 refresh French strings import from fr.po and are used.
 */
#[Group('picc_registration')]
#[RunTestsInSeparateProcesses]
class RefreshTranslationsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'language', 'locale'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['language', 'locale']);
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    require_once $this->root . '/modules/custom/picc_registration/picc_registration.install';
    _picc_registration_import_translations();
  }

  /**
   * Translates in French.
   */
  protected function fr(string $source, array $args = [], string $context = ''): string {
    return (string) t($source, $args, ['langcode' => 'fr', 'context' => $context]);
  }

  /**
   * The coaching language and sessions labels have their own context.
   *
   * Without it, 'French' gets the language switcher's "FR" and 'Sessions'
   * gets a contrib "Session".
   */
  public function testContexts(): void {
    $locale = $this->container->get('locale.storage');
    $source = $locale->createString(['source' => 'French'])->save();
    $locale->createTranslation(['lid' => $source->lid, 'language' => 'fr', 'translation' => 'FR'])->save();

    $this->assertSame('FR', $this->fr('French'));
    $this->assertSame('En français', $this->fr('French', [], 'Coaching language'));
    $this->assertSame('En anglais', $this->fr('English', [], 'Coaching language'));
    $this->assertSame('Sessions', $this->fr('Sessions', [], 'Program page'));

    $theme = $this->root . '/themes/custom/daisyui_ext/templates';
    $cards = file_get_contents("$theme/view/views-view-fields--programs.html.twig");
    foreach (['English and French', 'French', 'English', 'Mostly English'] as $label) {
      $this->assertStringContainsString("'$label'|t({}, {'context': 'Coaching language'})", $cards);
    }
    // The program page hero tags use the same labels and context.
    $hero = file_get_contents($this->root . '/themes/custom/daisyui_ext/daisyui_ext.theme');
    $this->assertStringContainsString("\$context = ['context' => 'Coaching language'];", $hero);
    foreach (['English and French', 'French', 'English', 'Mostly English'] as $label) {
      $this->assertStringContainsString("t('$label', [], \$context)", $hero);
      $this->assertStringNotContainsString("t('$label')", $hero);
    }
    $this->assertSame('En anglais et en français', $this->fr('English and French', [], 'Coaching language'));
    $this->assertSame('Surtout en anglais', $this->fr('Mostly English', [], 'Coaching language'));
    $product = file_get_contents("$theme/commerce/commerce-product--activity--full.html.twig");
    $this->assertStringNotContainsString("'Sessions'|t }}", $product);
    $this->assertStringNotContainsString('/contact-us', $product);
  }

  /**
   * Placeholders and plurals come through.
   */
  public function testPlaceholdersAndPlurals(): void {
    $this->assertSame('Pour en savoir plus, <a href="/fr/node/162">écrivez-nous</a>.', $this->fr('Please <a href=":contact">contact us</a> for more information.', [':contact' => '/fr/node/162']));
    $this->assertSame('Pour en savoir plus, écrivez-nous.', $this->fr('Please contact us for more information.'));
    $this->assertSame('Inscription à Canoe Kids', $this->fr('You’re registering for @program', ['@program' => 'Canoe Kids']));
    $this->assertSame('3 sessions', (string) $this->container->get('string_translation')->formatPlural(3, '1 session', '@count sessions', [], ['langcode' => 'fr']));
    $this->assertSame('Sur cette page', $this->fr('On this page'));
    $this->assertSame('Lien d’un bouton de bannière vers un titre', $this->fr('Banner button heading link', [], 'Validation'));
  }

  /**
   * A program period is a "session" in French, never a "séance".
   */
  public function testSessionWording(): void {
    $po = file_get_contents($this->root . '/modules/custom/picc_registration/translations/fr.po');
    $this->assertDoesNotMatchRegularExpression('/^msgstr.*séance/im', $po);
    $this->assertSame('Session complète', $this->fr('Session full'));
  }

  /**
   * The banner message quotes the field's French label.
   */
  public function testBannerLabel(): void {
    $field = Yaml::decode(file_get_contents(dirname($this->root) . '/config/sync/language/fr/field.field.node.page.field_banner.yml'));
    $this->assertStringContainsString('« ' . $field['label'] . ' »', $this->fr('Add a primary image to show a banner, or turn off "Show a banner at the top of the page".'));
  }

  /**
   * Old hand-made rows give way to fr.po, unless they changed since.
   *
   * picc_registration_update_10030() resets a customized row only while it
   * has the value it had locally. A different hand fix on prod is kept.
   */
  public function testResetCustomized(): void {
    $storage = $this->container->get('locale.storage');
    $customize = function (string $source, string $value) use ($storage) {
      $translation = $storage->findTranslation(['source' => $source, 'context' => '', 'language' => 'fr']);
      $translation->setString($value)->setCustomized(TRUE)->save();
    };
    // As on the local site: still the old value.
    $customize('Gift cards', 'Gift cards');
    // A deliberate fix made since.
    $customize('Status', 'Statut de la commande');

    $this->assertSame(['Gift cards'], _picc_registration_reset_customized(_picc_registration_stale_customized()));
    _picc_registration_import_translations();

    $gift = $storage->findTranslation(['source' => 'Gift cards', 'context' => '', 'language' => 'fr']);
    $this->assertSame('Cartes-cadeaux', $gift->getString());
    $this->assertFalse((bool) $gift->customized);
    $status = $storage->findTranslation(['source' => 'Status', 'context' => '', 'language' => 'fr']);
    $this->assertSame('Statut de la commande', $status->getString());
    $this->assertTrue((bool) $status->customized);
  }

  /**
   * The footer address is translated. The schema.org address stays English.
   */
  public function testFooterAddress(): void {
    $source = '795 Tweddle Road<br>Orléans, ON K4A 3P4';
    $this->assertSame('795, chemin Tweddle<br>Orléans (Ontario) K4A 3P4', $this->fr($source));
    $footer = file_get_contents($this->root . '/themes/custom/daisyui_ext/templates/system/menu--footer.html.twig');
    $this->assertStringContainsString("{{ '$source'|t }}", $footer);
  }

  /**
   * Menu blocks print their label as a hidden heading, so each has French.
   */
  public function testMenuBlockLabels(): void {
    $sync = dirname($this->root) . '/config/sync';
    $checked = 0;
    foreach (glob("$sync/block.block.daisyui_ext_*.yml") as $file) {
      $block = Yaml::decode(file_get_contents($file));
      if (!$block['status'] || !str_starts_with($block['plugin'], 'system_menu_block:')) {
        continue;
      }
      $name = basename($file);
      $this->assertFileExists("$sync/language/fr/$name");
      $french = Yaml::decode(file_get_contents("$sync/language/fr/$name"));
      $this->assertNotSame($block['settings']['label'], $french['settings']['label'] ?? $block['settings']['label'], "$name has no French label.");
      $checked++;
    }
    $this->assertGreaterThanOrEqual(3, $checked);
    $footer = Yaml::decode(file_get_contents("$sync/language/fr/block.block.daisyui_ext_footer.yml"));
    $this->assertSame('Pied de page', $footer['settings']['label']);
  }

}
