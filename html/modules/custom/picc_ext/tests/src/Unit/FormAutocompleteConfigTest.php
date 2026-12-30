<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks that browsers can fill in personal details on public forms.
 *
 * WCAG 1.3.5: fields asking for the person's own details say what they are.
 */
#[Group('picc_ext')]
class FormAutocompleteConfigTest extends UnitTestCase {

  /**
   * The Stay in the loop form marks email and first name.
   */
  public function testNewsletterSignup(): void {
    $config = Yaml::decode(file_get_contents(dirname(__DIR__, 7) . '/config/sync/webform.webform.newsletter_signup.yml'));
    $elements = Yaml::decode($config['elements']);
    $this->assertSame('email', $elements['email']['#autocomplete'] ?? NULL);
    $this->assertSame('given-name', $elements['first_name']['#autocomplete'] ?? NULL);
  }

}
