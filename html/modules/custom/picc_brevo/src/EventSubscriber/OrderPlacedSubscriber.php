<?php

namespace Drupal\picc_brevo\EventSubscriber;

use Drupal\Core\Queue\QueueFactory;
use Drupal\picc_brevo\NewsletterChoice;
use Drupal\picc_brevo\Plugin\Commerce\CheckoutPane\NewsletterOptIn;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Records the checkout newsletter answer when an order is placed.
 *
 * A ticked box is queued for Brevo, never sent during checkout, so a Brevo
 * outage can't slow or break an order. An unticked box is remembered on the
 * account so nobody adds them on implied consent, unless they ticked it on
 * an earlier order.
 */
class OrderPlacedSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected readonly NewsletterChoice $newsletterChoice,
    protected readonly QueueFactory $queueFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return ['commerce_order.place.post_transition' => 'onPlace'];
  }

  /**
   * Records the answer and queues a ticked box.
   */
  public function onPlace(WorkflowTransitionEvent $event): void {
    /** @var \Drupal\commerce_order\Entity\OrderInterface $order */
    $order = $event->getEntity();
    $answer = $order->getData(NewsletterOptIn::ORDER_DATA_KEY);
    $uid = (int) $order->getCustomerId();
    if (!$uid || empty($answer['choice'])) {
      return;
    }
    if ($answer['choice'] === NewsletterChoice::ACCEPTED) {
      $this->newsletterChoice->set($uid, NewsletterChoice::ACCEPTED);
      $this->queueFactory->get('picc_brevo_checkout')->createItem(['order_id' => $order->id()]);
    }
    elseif ($this->newsletterChoice->get($uid) !== NewsletterChoice::ACCEPTED) {
      $this->newsletterChoice->set($uid, NewsletterChoice::DECLINED);
    }
  }

}
