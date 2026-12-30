<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the exported new-account emails in English and French.
 */
#[Group('picc_ext')]
class AccountEmailConfigTest extends UnitTestCase {

  /**
   * The emails with a link to set a password.
   */
  protected const KEYS = ['register_no_approval_required', 'register_admin_created', 'password_reset'];

  /**
   * Families sign in with their email, and every link in the email works.
   */
  public function testNewAccountEmails(): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    foreach (['user.mail.yml', 'language/fr/user.mail.yml'] as $file) {
      $mail = Yaml::decode(file_get_contents("$sync/$file"));
      foreach (static::KEYS as $key) {
        $body = $mail[$key]['body'];
        $this->assertStringContainsString('[user:one-time-login-url]', $body, "$file $key has the password link");
        $this->assertStringContainsString('[site:login-url]', $body, "$file $key says where to sign in");
        // [site:url] ends in the language prefix with no slash, so
        // "[site:url]user/password" gives a broken link like /enuser/password.
        $this->assertStringNotContainsString('[site:url]user', $body, "$file $key has a broken link");
        // Families sign in with their email address, not a username.
        $this->assertStringNotContainsString('[user:name]', $body, "$file $key shows the username");
        $this->assertStringNotContainsString('[user:account-name]', $body, "$file $key shows the username");
      }
    }
  }

  /**
   * The welcome email gives the club's address and says where families land.
   */
  public function testWelcomeEmail(): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $en = Yaml::decode(file_get_contents("$sync/user.mail.yml"))['register_no_approval_required'];
    $fr = Yaml::decode(file_get_contents("$sync/language/fr/user.mail.yml"))['register_no_approval_required'];
    $this->assertStringContainsString('Questions? Email us at [site:contact-mail].', $en['body']);
    $this->assertStringContainsString('or to our program list', $en['body']);
    $this->assertStringContainsString('Écrivez-nous à [site:contact-mail].', $fr['body']);
    $this->assertSame('Choisissez votre mot de passe pour le [site:name]', $fr['subject']);
  }

}
