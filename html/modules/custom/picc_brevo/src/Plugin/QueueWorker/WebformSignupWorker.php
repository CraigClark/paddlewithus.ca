<?php

namespace Drupal\picc_brevo\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\picc_brevo\ContactSync;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Retries failed Brevo pushes and deletes submissions Brevo now holds.
 *
 * @QueueWorker(
 *   id = "picc_brevo_webform",
 *   title = @Translation("Brevo webform signups"),
 *   cron = {"time" = 30}
 * )
 */
class WebformSignupWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly ContactSync $contactSync,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('picc_brevo.contact_sync'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data) {
    if (!empty($data['contact'])) {
      try {
        $result = $this->contactSync->addWithExpressConsent($data['contact']);
      }
      catch (\Throwable $e) {
        // Brevo is down or refusing us. Stop for this cron run and try the
        // whole queue again next time.
        throw new SuspendQueueException($e->getMessage(), 0, $e);
      }
      if ($result === ContactSync::DISABLED) {
        throw new SuspendQueueException('Sending to Brevo is switched off.');
      }
      // Test mode: Brevo doesn't have it, so keep the submission.
      if ($result === ContactSync::SKIPPED_TEST) {
        return;
      }
    }

    if (!empty($data['delete']) && !empty($data['sid'])) {
      $this->entityTypeManager->getStorage('webform_submission')->load($data['sid'])?->delete();
    }
  }

}
