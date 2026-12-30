<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\commerce\Kernel\CommerceKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests picc_ext_format_price() in English and French.
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class PriceFormatTest extends CommerceKernelTestBase {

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
  }

  /**
   * Whole dollars have no cents, other amounts have 2 decimals.
   */
  public function testFormat(): void {
    // The site's Canadian dollar has the "$" symbol (CurrencyConfigTest).
    $this->container->get('commerce_price.currency_importer')->import('CAD')->setSymbol('$')->save();
    $this->assertSame('$325', picc_ext_format_price('325.00'));
    $this->assertSame('$307.50', picc_ext_format_price('307.5'));
    $this->assertSame('$1,820', picc_ext_format_price(1820));
    // A sale price: display rounding only.
    $this->assertSame('$276.25', picc_ext_format_price(325 * 0.85));

    // French, with the site's "$" symbol for the Canadian dollar (the
    // currency's French translation).
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->container->get('language_manager')->getLanguageConfigOverride('fr', 'commerce_price.commerce_currency.CAD')->set('symbol', '$')->save();
    $french = $this->container->get('language_manager')->getLanguage('fr');
    $this->container->get('language.default')->set($french);
    $this->container->get('language_manager')->reset();
    $this->container->get('language_manager')->setConfigOverrideLanguage($french);
    $this->container->get('entity_type.manager')->getStorage('commerce_currency')->resetCache();
    // Commerce keeps the locale per request.
    $this->container->get('request_stack')->push(Request::create('/fr'));
    // The formatter takes the locale when it's built, once per request.
    $this->container->set('commerce_price.currency_formatter', NULL);
    $this->assertSame("325\u{00A0}$", picc_ext_format_price('325'));
    $this->assertSame("1\u{202F}820,50\u{00A0}$", picc_ext_format_price('1820.5'));
    $this->container->get('request_stack')->pop();
  }

}
