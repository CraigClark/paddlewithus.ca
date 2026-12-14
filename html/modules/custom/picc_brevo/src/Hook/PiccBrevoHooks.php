<?php

namespace Drupal\picc_brevo\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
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
  ) {}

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
    elseif ($enabled && !$has_key) {
      $requirement['severity'] = RequirementSeverity::Warning;
      $requirement['description'] = $this->t('Sending to Brevo is on, but there is no API key. Add it to settings.local.php.');
    }
    elseif (!$enabled) {
      $requirement['description'] = $this->t('Sending to Brevo is off. Signups stay in Drupal.');
    }

    return ['picc_brevo' => $requirement];
  }

}
