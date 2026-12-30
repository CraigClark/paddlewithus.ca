<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the try-it evening waiver form.
 */
#[Group('picc_ext')]
class TryItWaiverConfigTest extends UnitTestCase {

  /**
   * Decoded elements of a webform in config/sync.
   */
  protected function elements(string $id): array {
    $config = Yaml::decode(file_get_contents(dirname(__DIR__, 7) . "/config/sync/webform.webform.$id.yml"));
    return Yaml::decode($config['elements']);
  }

  /**
   * The signer's phone is optional. The emergency contact's is required.
   */
  public function testPhones(): void {
    $elements = $this->elements('try_it_waiver');
    $this->assertFalse($elements['signer']['phone']['#required']);
    $this->assertTrue($elements['emergency']['emergency_phone']['#required']);
  }

  /**
   * The signer confirms their authority in the registration form's words.
   */
  public function testAuthorityMatchesRegistration(): void {
    $waiver = $this->elements('try_it_waiver')['agreements']['waiver_agreement_authority']['#title'];
    $registration = $this->elements('program_registration')['waiver_agreement_authority']['#title'];
    $shared = 'I confirm that I am at least 18 years of age and have the legal authority to agree to this waiver on behalf of myself and ';
    $this->assertStringStartsWith($shared, $registration);
    $this->assertSame($shared . 'the children listed above.', $waiver);
  }

  /**
   * Families see the version in their copy, so it stays a short label.
   */
  public function testVersionIsShort(): void {
    $version = $this->elements('try_it_waiver')['waiver_version']['#value'];
    $this->assertMatchesRegularExpression('/^Family form v\d+ \([A-Z][a-z]+ \d{1,2}, \d{4}\)$/', $version);
  }

  /**
   * Browsers can fill in the adult's own details (WCAG 1.3.5).
   */
  public function testAutocomplete(): void {
    $signer = $this->elements('try_it_waiver')['signer'];
    $this->assertSame('name', $signer['signer_name']['#autocomplete'] ?? NULL);
    $this->assertSame('email', $signer['email']['#autocomplete'] ?? NULL);
    $this->assertSame('bday', $signer['birth_date']['#autocomplete'] ?? NULL);
    $this->assertSame('tel', $signer['phone']['#autocomplete'] ?? NULL);
  }

}
