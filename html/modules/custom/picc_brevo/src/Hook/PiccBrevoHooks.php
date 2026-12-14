<?php

namespace Drupal\picc_brevo\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueFactory;
use Drupal\user\UserInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\picc_brevo\Cleanup;
use Drupal\picc_brevo\ContactSync;

/**
 * Hooks for PICC Brevo.
 */
class PiccBrevoHooks {

  use StringTranslationTrait;

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly StateInterface $state,
    protected readonly DateFormatterInterface $dateFormatter,
    protected readonly TimeInterface $time,
    protected readonly QueueFactory $queueFactory,
  ) {}

  /**
   * Implements hook_user_predelete().
   *
   * A deleted account comes off Brevo if its only consent was implied
   * (from registering). Queued, so the delete never waits on Brevo.
   */
  #[Hook('user_predelete')]
  public function userPredelete(UserInterface $account): void {
    $this->queueRemoval($account);
  }

  /**
   * Implements hook_user_cancel().
   *
   * The site cancels accounts by blocking them (user_cancel_block), so a
   * cancelled account counts as deleted for Brevo (decided December 14,
   * 2026). Simply blocking an account, for example a spam account, doesn't
   * cancel it and changes nothing. The delete methods are left to
   * hook_user_predelete(), so each account is queued once.
   */
  #[Hook('user_cancel')]
  public function userCancel(array $edit, UserInterface $account, string $method): void {
    if (in_array($method, ['user_cancel_block', 'user_cancel_block_unpublish'], TRUE)) {
      $this->queueRemoval($account);
    }
  }

  /**
   * Queues the account's email for removal from Brevo if implied only.
   */
  protected function queueRemoval(UserInterface $account): void {
    if ($account->getEmail()) {
      $this->queueFactory->get('picc_brevo_account')->createItem(['email' => $account->getEmail()]);
    }
  }

  /**
   * Implements hook_runtime_requirements().
   *
   * Shows on the status report whether contacts reach Brevo, and flags a
   * rejected API key.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $config = $this->configFactory->get('picc_brevo.settings');
    $live = $config->get('mode') === 'live';
    $enabled = (bool) $config->get('enabled');
    $has_key = (string) $this->configFactory->get('brevo.settings')->get('api_key') !== '';
    $failed = $this->state->get(ContactSync::AUTH_FAILED_STATE);

    $requirement = [
      'title' => $this->t('PICC mailing lists (Brevo)'),
      'value' => $live ? $this->t('Live') : $this->t('Test mode: only the test list and test emails'),
      'severity' => RequirementSeverity::Info,
    ];

    if ($failed) {
      $requirement['severity'] = RequirementSeverity::Error;
      $requirement['description'] = $this->t('Brevo rejected the API key on @date. Signups are not reaching Brevo. Put a working key in settings.local.php. Brevo keys expire after 90 days without use.', [
        '@date' => $this->dateFormatter->format($failed, 'short'),
      ]);
    }
    elseif ($enabled && $this->cleanupOverdue()) {
      $last = $this->state->get(Cleanup::LAST_RUN_STATE);
      $requirement['severity'] = RequirementSeverity::Warning;
      $requirement['description'] = $last
        ? $this->t('The daily Brevo cleanup last ran on @date. Check the server crontab runs drush picc-brevo:cleanup.', ['@date' => $this->dateFormatter->format($last, 'short')])
        : $this->t('The daily Brevo cleanup has never run. Add drush picc-brevo:cleanup to the server crontab.');
    }
    elseif ($enabled && !$has_key) {
      $requirement['severity'] = RequirementSeverity::Warning;
      $requirement['description'] = $this->t('Sending to Brevo is on, but there is no API key. Add it to settings.local.php.');
    }
    elseif (!$enabled) {
      $requirement['description'] = $this->t('Sending to Brevo is off. Signups stay in Drupal.');
    }

    return ['picc_brevo' => $requirement];
  }

  /**
   * Whether the daily cleanup is more than 36 hours late.
   */
  protected function cleanupOverdue(): bool {
    $last = (int) $this->state->get(Cleanup::LAST_RUN_STATE, 0);
    return $this->time->getRequestTime() - $last > 36 * 3600;
  }

}
