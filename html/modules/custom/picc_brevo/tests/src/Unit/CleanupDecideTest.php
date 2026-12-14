<?php

namespace Drupal\Tests\picc_brevo\Unit;

use Drupal\picc_brevo\Cleanup;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what the daily cleanup decides for each kind of contact.
 */
#[Group('picc_brevo')]
class CleanupDecideTest extends UnitTestCase {

  /**
   * Now: noon UTC, December 14, 2026.
   */
  const NOW = 1797249600;

  /**
   * A contact Drupal created, on the newsletter list, express consent.
   */
  protected function contact(array $overrides = [], array $attributes = []): array {
    return $overrides + [
      'email' => 'parent@example.com',
      'emailBlacklisted' => FALSE,
      'listIds' => [3],
      'listUnsubscribed' => [],
      'attributes' => $attributes + ['CONSENT_TYPE' => 'express'],
    ];
  }

  /**
   * Decides in live mode.
   */
  protected function live(array $contact): string {
    return Cleanup::decide($contact, TRUE, [3, 4], 5, [3, 4], fn() => TRUE, self::NOW)['reason'];
  }

  /**
   * Decides in test mode, where only tester@example.com is allowed.
   */
  protected function test(array $contact): string {
    return Cleanup::decide($contact, FALSE, [5], 5, [3, 4], fn($e) => $e === 'tester@example.com', self::NOW)['reason'];
  }

  /**
   * Live mode.
   */
  public function testLive(): void {
    $this->assertSame('subscribed', $this->live($this->contact()));
    $this->assertSame('subscribed', $this->live($this->contact(['listIds' => [4], 'listUnsubscribed' => [3]])));
    $this->assertSame('blocklisted', $this->live($this->contact(['emailBlacklisted' => TRUE])));
    $this->assertSame('left_all_lists', $this->live($this->contact(['listIds' => [], 'listUnsubscribed' => [3, 4]])));
    // Not made by Drupal: never touched, even blocklisted.
    $this->assertSame('not_ours', $this->live($this->contact(['emailBlacklisted' => TRUE, 'attributes' => []])));
    // Test contacts are left alone by prod, even after leaving list 5.
    $this->assertSame('test_contact', $this->live($this->contact(['listIds' => [5]])));
    $this->assertSame('test_contact', $this->live($this->contact(['listIds' => [], 'listUnsubscribed' => [5]])));
  }

  /**
   * Implied consent expires 24 months after the last registration.
   */
  public function testImpliedExpiry(): void {
    $implied = fn($date) => $this->contact([], ['CONSENT_TYPE' => 'implied', 'LAST_REGISTRATION' => $date]);
    $this->assertSame('subscribed', $this->live($implied('2025-06-01')));
    $this->assertSame('subscribed', $this->live($implied('2024-12-15')));
    $this->assertSame('implied_expired', $this->live($implied('2024-12-13')));
    $this->assertSame('implied_no_date', $this->live($this->contact([], ['CONSENT_TYPE' => 'implied'])));
    // Express consent never expires.
    $this->assertSame('subscribed', $this->live($this->contact([], ['LAST_REGISTRATION' => '2020-01-01'])));
    // Expiry deletes without recording an opt-out. Leaving records one.
    $this->assertSame(Cleanup::DELETE, Cleanup::decide($implied('2023-01-01'), TRUE, [3, 4], 5, [3, 4], fn() => TRUE, self::NOW)['action']);
    $this->assertSame(Cleanup::SUPPRESS_DELETE, Cleanup::decide($this->contact(['emailBlacklisted' => TRUE]), TRUE, [3, 4], 5, [3, 4], fn() => TRUE, self::NOW)['action']);
  }

  /**
   * Test mode only touches allowlisted addresses, judged by the test list.
   */
  public function testTestMode(): void {
    $tester = fn(array $o) => $this->contact(['email' => 'tester@example.com'] + $o);
    // A real contact is never touched from dev or local.
    $this->assertSame('not_allowed_here', $this->test($this->contact(['emailBlacklisted' => TRUE])));
    $this->assertSame('not_allowed_here', $this->test($this->contact(['listIds' => []])));
    $this->assertSame('subscribed', $this->test($tester(['listIds' => [5]])));
    $this->assertSame('left_all_lists', $this->test($tester(['listIds' => [], 'listUnsubscribed' => [5]])));
    $this->assertSame('blocklisted', $this->test($tester(['listIds' => [5], 'emailBlacklisted' => TRUE])));
    // A test address that is also a real subscriber, or left a real list,
    // is never touched from dev or local.
    $this->assertSame('real_contact', $this->test($tester(['listIds' => [3, 5]])));
    $this->assertSame('real_contact', $this->test($tester(['listIds' => [3], 'emailBlacklisted' => TRUE])));
    $this->assertSame('real_contact', $this->test($tester(['listIds' => [], 'listUnsubscribed' => [4, 5]])));
  }

}
