<?php

namespace Drupal\picc_brevo\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\SuspendQueueException;
use Psr\Log\LoggerInterface;
use Drupal\picc_brevo\ContactSync;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Retries failed Brevo pushes and deletes submissions Brevo now holds.
 *
 * Not run by Drupal's cron. The server's crontab runs
 * drush queue:run picc_brevo_webform.
 *
 * @QueueWorker(
 *   id = "picc_brevo_webform",
 *   title = @Translation("Brevo webform signups"),
 * )
 */
class WebformSignupWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * How long to keep retrying a signup Brevo has blocklisted, in seconds.
   */
  const BLOCKLISTED_RETRY_FOR = 3 * 86400;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly ContactSync $contactSync,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly TimeInterface $time,
    protected readonly LoggerInterface $logger,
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
      $container->get('datetime.time'),
      $container->get('logger.channel.picc_brevo'),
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
      // Still blocklisted: the daily cleanup hasn't removed the old contact
      // yet. Try again in an hour. After 3 days, give up and keep the
      // submission, so someone can see it.
      if ($result === ContactSync::BLOCKLISTED) {
        $since = (int) ($data['since'] ?? 0);
        if ($since && $this->time->getRequestTime() - $since < self::BLOCKLISTED_RETRY_FOR) {
          throw new DelayedRequeueException(3600);
        }
        $this->logger->warning('Gave up on a signup for a contact Brevo still has blocklisted after 3 days. Webform submission @sid is kept. Check that the daily cleanup is running.', ['@sid' => $data['sid'] ?? '?']);
        return;
      }
    }

    if (!empty($data['delete']) && !empty($data['sid'])) {
      $this->entityTypeManager->getStorage('webform_submission')->load($data['sid'])?->delete();
    }
  }

}
