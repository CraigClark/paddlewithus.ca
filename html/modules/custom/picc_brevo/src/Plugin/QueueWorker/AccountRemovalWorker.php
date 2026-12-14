<?php

namespace Drupal\picc_brevo\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\picc_brevo\ContactSync;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Takes deleted accounts off Brevo when their only consent was implied.
 *
 * Not run by Drupal's cron. The server's crontab runs
 * drush queue:run picc_brevo_account.
 *
 * @QueueWorker(
 *   id = "picc_brevo_account",
 *   title = @Translation("Brevo removals for deleted accounts"),
 * )
 */
class AccountRemovalWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly ContactSync $contactSync,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get('picc_brevo.contact_sync'));
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data) {
    if (!$this->contactSync->isEnabled()) {
      throw new SuspendQueueException('Sending to Brevo is switched off.');
    }
    try {
      $this->contactSync->removeIfImplied((string) ($data['email'] ?? ''));
    }
    catch (\Throwable $e) {
      throw new SuspendQueueException($e->getMessage(), 0, $e);
    }
  }

}
