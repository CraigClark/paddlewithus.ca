<?php

namespace Drupal\picc_brevo;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\user\UserDataInterface;

/**
 * Remembers each account holder's answer to the checkout newsletter box.
 *
 * Stored with the user data service, so it goes when the account goes.
 *
 * - accepted: they ticked the box. Express consent, sent to Brevo.
 * - declined: they left it unticked. The backfill and any future sync must
 *   not add them on implied consent.
 * - no answer: they registered before the box existed. The backfill may add
 *   them on implied consent.
 */
class NewsletterChoice {

  const ACCEPTED = 'accepted';
  const DECLINED = 'declined';

  public function __construct(
    protected readonly UserDataInterface $userData,
    protected readonly TimeInterface $time,
  ) {}

  /**
   * The account's answer, or NULL if they never saw the box.
   */
  public function get(int $uid): ?string {
    $value = $this->userData->get('picc_brevo', $uid, 'newsletter_choice');
    return is_array($value) ? ($value['choice'] ?? NULL) : NULL;
  }

  /**
   * Records an answer.
   */
  public function set(int $uid, string $choice): void {
    $this->userData->set('picc_brevo', $uid, 'newsletter_choice', [
      'choice' => $choice,
      'time' => $this->time->getRequestTime(),
    ]);
  }

}
