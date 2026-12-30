<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the Canadian dollar shows as "$" on French pages, not "$CA".
 */
#[Group('picc_ext')]
class CurrencyConfigTest extends UnitTestCase {

  /**
   * The French translation of the currency keeps the "$" symbol.
   */
  public function testFrenchSymbol(): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $this->assertSame('$', Yaml::decode(file_get_contents("$sync/commerce_price.commerce_currency.CAD.yml"))['symbol']);
    $this->assertSame('$', Yaml::decode(file_get_contents("$sync/language/fr/commerce_price.commerce_currency.CAD.yml"))['symbol']);
  }

}
