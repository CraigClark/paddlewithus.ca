<?php

namespace Drupal\Tests\picc_brevo\Kernel;

use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\picc_brevo\ContactSync;
use Drupal\picc_brevo\Plugin\QueueWorker\WebformSignupWorker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;

/**
 * Tests the retry of signups for contacts Brevo still has blocklisted.
 */
#[Group('picc_brevo')]
#[RunTestsInSeparateProcesses]
class WebformSignupWorkerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'brevo', 'picc_brevo'];

  /**
   * Builds the worker with a sync that always answers $result.
   */
  protected function worker(string $result): WebformSignupWorker {
    $sync = $this->createMock(ContactSync::class);
    $sync->method('addWithExpressConsent')->willReturn($result);
    return new WebformSignupWorker([], 'picc_brevo_webform', [], $sync,
      $this->container->get('entity_type.manager'),
      $this->container->get('datetime.time'),
      new NullLogger());
  }

  /**
   * A recent blocklisted signup is retried later.
   */
  public function testRecentBlocklistedIsRetried(): void {
    $this->expectException(DelayedRequeueException::class);
    $this->worker(ContactSync::BLOCKLISTED)->processItem([
      'contact' => ['email' => 'someone@example.com'],
      'since' => \Drupal::time()->getRequestTime() - 3600,
    ]);
  }

  /**
   * After 3 days the worker gives up without an exception.
   */
  public function testOldBlocklistedGivesUp(): void {
    $this->worker(ContactSync::BLOCKLISTED)->processItem([
      'contact' => ['email' => 'someone@example.com'],
      'since' => \Drupal::time()->getRequestTime() - 4 * 86400,
    ]);
    $this->addToAssertionCount(1);
  }

}
