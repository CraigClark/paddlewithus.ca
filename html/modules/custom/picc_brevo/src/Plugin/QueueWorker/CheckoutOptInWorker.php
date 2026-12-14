<?php

namespace Drupal\picc_brevo\Plugin\QueueWorker;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\picc_brevo\ContactSync;
use Drupal\picc_brevo\Plugin\Commerce\CheckoutPane\NewsletterOptIn;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends people who ticked the checkout box to Brevo.
 *
 * Not run by Drupal's cron. The server's crontab runs
 * drush queue:run picc_brevo_checkout.
 *
 * @QueueWorker(
 *   id = "picc_brevo_checkout",
 *   title = @Translation("Brevo checkout opt-ins"),
 * )
 */
class CheckoutOptInWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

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
    /** @var \Drupal\commerce_order\Entity\OrderInterface|null $order */
    $order = $this->entityTypeManager->getStorage('commerce_order')->load($data['order_id'] ?? 0);
    $customer = $order?->getCustomer();
    $answer = $order?->getData(NewsletterOptIn::ORDER_DATA_KEY);
    if (!$order || !$customer || $customer->isAnonymous() || empty($answer['text'])) {
      return;
    }

    $name = $customer->hasField('field_name') ? $customer->get('field_name')->first() : NULL;
    $contact = [
      'email' => $customer->getEmail(),
      'first_name' => $name?->given,
      'last_name' => $name?->family,
      'language' => in_array($answer['langcode'] ?? '', ['en', 'fr'], TRUE) ? $answer['langcode'] : 'en',
      'source' => 'checkout',
      'consent_text' => $answer['text'],
      'consent_time' => $order->getPlacedTime() ?: $this->time->getRequestTime(),
      'lists' => ['newsletter', 'promotions'],
    ];

    try {
      $result = $this->contactSync->addWithExpressConsent($contact);
    }
    catch (\Throwable $e) {
      throw new SuspendQueueException($e->getMessage(), 0, $e);
    }
    if ($result === ContactSync::DISABLED) {
      throw new SuspendQueueException('Sending to Brevo is switched off.');
    }
    if ($result === ContactSync::BLOCKLISTED) {
      $since = (int) $order->getPlacedTime();
      if ($this->time->getRequestTime() - $since < WebformSignupWorker::BLOCKLISTED_RETRY_FOR) {
        throw new DelayedRequeueException(3600);
      }
      $this->logger->warning('Gave up on a checkout opt-in for order @id: Brevo still has the contact blocklisted after 3 days. Check that the daily cleanup is running.', ['@id' => $order->id()]);
    }
  }

}
