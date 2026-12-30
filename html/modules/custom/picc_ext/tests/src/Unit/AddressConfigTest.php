<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks that family address forms don't ask for a company.
 */
#[Group('picc_ext')]
class AddressConfigTest extends UnitTestCase {

  /**
   * The billing address at checkout and the account address hide Company.
   */
  public function testNoCompany(): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    foreach (['field.field.profile.customer.address.yml', 'field.field.user.user.field_address.yml'] as $file) {
      $config = Yaml::decode(file_get_contents("$sync/$file"));
      $this->assertSame('hidden', $config['settings']['field_overrides']['organization']['override'] ?? NULL, "$file asks for a company");
    }
  }

}
