<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the exported mail settings for leftover test text.
 *
 * A test subject ("TEST PW MAIL") once sat in the password reset mail
 * setting and reached families on the live site.
 */
#[Group('picc_ext')]
class MailerPolicyConfigTest extends UnitTestCase {

  /**
   * Text that only a test would put in an email.
   *
   * Not the bare word "test": the club sends swim test emails.
   */
  protected const TEST_TEXT = ['test pw mail', 'test mail', 'i am the body', 'list item', 'forgot your pw'];

  /**
   * No exported mail setting, in any language, has test text.
   */
  public function testNoTestText(): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $this->assertDirectoryExists($sync);
    $files = array_merge(
      glob($sync . '/mailer_policy.mailer_policy.*.yml'),
      glob($sync . '/language/*/mailer_policy.mailer_policy.*.yml'),
    );
    foreach ($files as $file) {
      $config = Yaml::decode(file_get_contents($file))['configuration'] ?? [];
      $subject = strtolower(trim($config['email_subject']['value'] ?? ''));
      $this->assertNotSame('test', $subject, basename($file) . ' has the subject "Test"');
      $text = strtolower(strip_tags($subject . ' ' . ($config['email_body']['content']['value'] ?? '')));
      foreach (static::TEST_TEXT as $needle) {
        $this->assertDoesNotMatchRegularExpression('/\b' . preg_quote($needle, '/') . '\b/', $text, basename($file) . " has test text: $needle");
      }
    }
  }

}
