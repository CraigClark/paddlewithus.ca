<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\commerce_price\Price;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\commerce\Kernel\CommerceKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Checks Commerce prices read "$400.00" in English and "400,00 $" in French.
 *
 * The cart, the order total, checkout and the receipt email print prices
 * with Commerce's currency formatter, through the commerce_price_format Twig
 * filter. With the site's currency config (a "$" symbol in both languages),
 * French has no "CA".
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class CurrencyFormatTest extends CommerceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['language', 'config_translation', 'locale', 'picc_ext'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    // The site's own currency config, in both languages.
    $sync = dirname($this->root) . '/config/sync';
    $english = Yaml::decode(file_get_contents("$sync/commerce_price.commerce_currency.CAD.yml"));
    $french = Yaml::decode(file_get_contents("$sync/language/fr/commerce_price.commerce_currency.CAD.yml"));
    $this->container->get('commerce_price.currency_importer')->import('CAD')->setSymbol($english['symbol'])->save();
    $this->container->get('language_manager')->getLanguageConfigOverride('fr', 'commerce_price.commerce_currency.CAD')->setData($french)->save();
  }

  /**
   * Switches the request to a language, as a page in it would be.
   */
  protected function useLanguage(string $langcode): void {
    $language = $this->container->get('language_manager')->getLanguage($langcode);
    $this->container->get('language.default')->set($language);
    $this->container->get('language_manager')->reset();
    $this->container->get('language_manager')->setConfigOverrideLanguage($language);
    // The config factory keeps loaded config, overrides included.
    $this->container->get('config.factory')->reset();
    $this->container->get('entity_type.manager')->getStorage('commerce_currency')->resetCache();
    // Commerce keeps the locale per request, and the formatter per locale.
    $this->container->get('request_stack')->push(Request::create('/' . $langcode));
    $this->container->set('commerce_price.currency_formatter', NULL);
  }

  /**
   * Prints a price the way the cart and order templates do.
   */
  protected function twig(Price $price): string {
    return (string) $this->container->get('twig')->createTemplate('{{ price|commerce_price_format }}')->render(['price' => $price]);
  }

  /**
   * English and French cart, order and receipt prices.
   */
  public function testCommercePrices(): void {
    $this->useLanguage('en');
    $this->assertSame('$400.00', $this->container->get('commerce_price.currency_formatter')->format('400', 'CAD'));
    $this->assertSame('$1,820.50', $this->twig(new Price('1820.5', 'CAD')));
    $this->container->get('request_stack')->pop();

    $this->useLanguage('fr');
    $this->assertSame("400,00\u{00A0}$", $this->container->get('commerce_price.currency_formatter')->format('400', 'CAD'));
    $total = $this->twig(new Price('1820.5', 'CAD'));
    $this->assertSame("1\u{202F}820,50\u{00A0}$", $total);
    $this->assertStringNotContainsString('CA', $total);
    // Program cards and sale prices drop whole cents (PriceFormatTest).
    $this->assertSame("400\u{00A0}$", picc_ext_format_price('400'));
    $this->container->get('request_stack')->pop();

    // The French symbol comes from the French config: "$CA" there would show.
    $this->container->get('language_manager')->getLanguageConfigOverride('fr', 'commerce_price.commerce_currency.CAD')->set('symbol', '$CA')->save();
    $this->useLanguage('fr');
    $this->assertSame("400,00\u{00A0}\$CA", $this->container->get('commerce_price.currency_formatter')->format('400', 'CAD'));
    $this->container->get('request_stack')->pop();
  }

}
