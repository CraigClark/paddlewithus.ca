<?php

namespace Drupal\Tests\picc_registration\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the swim test confirmation email says where to go and what to bring.
 */
#[Group('picc_registration')]
class SwimTestEmailConfigTest extends UnitTestCase {

  /**
   * English and French name the pool, its address and what to bring.
   */
  public function testPlaceAndWhatToBring(): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $expected = [
      'commerce_email.commerce_email.swim_test_receipt.yml' => ['Ray Friel Recreation Complex', '1585 Tenth Line Road', 'Bring a swimsuit, a towel'],
      'language/fr/commerce_email.commerce_email.swim_test_receipt.yml' => ['Complexe récréatif Ray-Friel', '1585, chemin Tenth Line', 'Apportez un maillot de bain'],
    ];
    foreach ($expected as $file => $texts) {
      $body = Yaml::decode(file_get_contents("$sync/$file"))['body']['value'];
      foreach ($texts as $text) {
        $this->assertStringContainsString($text, $body, "$file is missing: $text");
      }
      // The old beach address must not come back as the place.
      $this->assertStringNotContainsString('Tweddle', $body, "$file names the beach");
    }
  }

}
