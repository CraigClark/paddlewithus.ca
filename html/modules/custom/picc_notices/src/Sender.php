<?php

namespace Drupal\picc_notices;

use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\webform\WebformSubmissionInterface;
use Psr\Log\LoggerInterface;

/**
 * Queues welcome emails and messages, and sends them under the hourly and daily limits.
 */
class Sender {

  /**
   * The webform people use to write messages.
   */
  const WEBFORM = 'program_notice';

  public function __construct(
    protected readonly NoticeStore $store,
    protected readonly Audience $audience,
    protected readonly NoticeMailer $mailer,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly DateFormatterInterface $dateFormatter,
    protected readonly LoggerInterface $logger,
    protected readonly LockBackendInterface $lock,
  ) {}

  /**
   * Adds a welcome email for each family in a session starting soon.
   *
   * "Soon" is within the program's number of days, and not started yet. A
   * family that registers late is picked up on the next run, and a missed run
   * catches up. A family gets one welcome email per session, ever.
   *
   * @param string|null $today
   *   Y-m-d. Defaults to today in the club's time zone.
   *
   * @return int
   *   How many welcome emails were added.
   */
  public function queueWelcomes(?string $today = NULL): int {
    $today ??= $this->audience->today();
    $added = 0;
    $storage = $this->entityTypeManager->getStorage('commerce_product');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'activity')
      ->condition('field_welcome_enabled', 1)
      ->execute();
    foreach ($storage->loadMultiple($ids) as $product) {
      $texts = $this->welcomeTexts($product);
      if (trim($texts['subject_en']) === '' || trim(strip_tags($texts['body_en'])) === '') {
        continue;
      }
      $days = max(1, (int) ($product->get('field_welcome_days')->value ?: 7));
      $last = (new \DateTimeImmutable($today))->modify("+$days days")->format('Y-m-d');
      foreach ($this->audience->startingBetween([(int) $product->id()], $today, $last) as $variation_id) {
        foreach (array_keys($this->audience->families([$variation_id])) as $uid) {
          $added += (int) $this->store->addRecipient('welcome', 0, $variation_id, $uid);
        }
      }
    }
    return $added;
  }

  /**
   * Queues one email per family for a message.
   *
   * @return int
   *   How many families.
   */
  public function queueMessage(WebformSubmissionInterface $submission): int {
    $texts = $this->messageTexts($submission);
    $queued = 0;
    foreach (array_keys($this->audience->families($texts['sessions'])) as $uid) {
      $queued += (int) $this->store->addRecipient('message', (int) $submission->id(), 0, $uid);
    }
    $this->logger->notice('Message @sid queued for @count families.', ['@sid' => $submission->id(), '@count' => $queued]);
    return $queued;
  }

  /**
   * How many notices can go out right now.
   */
  public function budget(): int {
    $config = $this->configFactory->get('picc_notices.settings');
    if ($config->get('paused')) {
      return 0;
    }
    $hour = $this->store->lastHour();
    return NoticeText::budget((int) $config->get('per_run'), (int) $config->get('hourly_notice_cap'), (int) $config->get('hourly_ceiling'), $hour['notice'], $hour['all'], (int) $config->get('daily_ceiling'), $this->store->lastDay()['all']);
  }

  /**
   * Roughly how many minutes until $count waiting notices are all out.
   */
  public function minutes(int $count): int {
    $config = $this->configFactory->get('picc_notices.settings');
    return NoticeText::minutes($count, (int) $config->get('hourly_notice_cap'), (int) $config->get('daily_ceiling'), $this->store->lastDay()['all']);
  }

  /**
   * Sends waiting notices, as many as the budget allows.
   *
   * @return array
   *   Counts: sent, failed, skipped, and budget.
   */
  public function run(): array {
    // One run at a time. Two runs at once would each read the same hourly
    // count and could send twice the budget between them.
    if (!$this->lock->acquire('picc_notices_sender', 600)) {
      return ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'budget' => 0, 'locked' => TRUE];
    }
    try {
      return $this->send();
    }
    finally {
      $this->lock->release('picc_notices_sender');
    }
  }

  /**
   * Sends waiting notices. Only called by run(), which holds the lock.
   */
  protected function send(): array {
    $this->store->releaseStuck();
    $budget = $this->budget();
    $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'budget' => $budget];
    // Skipped rows don't use up the budget, so look a bit further.
    foreach ($this->store->pending($budget * 3) as $row) {
      if ($result['sent'] + $result['failed'] >= $budget) {
        break;
      }
      if (!$this->store->claim((int) $row['rid'])) {
        continue;
      }
      $email = $this->build($row);
      if (isset($email['skip'])) {
        $this->store->finish((int) $row['rid'], NoticeStore::SKIPPED, $email['skip']);
        $result['skipped']++;
        continue;
      }
      try {
        $ok = $this->mailer->send($email['to'], $email['langcode'], $email['subject'], $email['body']);
      }
      catch (\Throwable $e) {
        $ok = FALSE;
        $this->logger->error('Notice @rid failed: @message', ['@rid' => $row['rid'], '@message' => $e->getMessage()]);
      }
      $this->store->finish((int) $row['rid'], $ok ? NoticeStore::SENT : NoticeStore::FAILED);
      $result[$ok ? 'sent' : 'failed']++;
    }
    return $result;
  }

  /**
   * Builds the email for a send record, checking it should still go out.
   *
   * @return array
   *   ['to', 'langcode', 'subject', 'body'], or ['skip' => reason].
   */
  public function build(array $row): array {
    $variations = $this->entityTypeManager->getStorage('commerce_product_variation');
    if ($row['kind'] === 'welcome') {
      $variation = $variations->load($row['variation_id']);
      $product = $variation?->getProduct();
      if (!$variation || !$product) {
        return ['skip' => 'The session was deleted.'];
      }
      if (!$product->get('field_welcome_enabled')->value) {
        return ['skip' => 'The welcome email was turned off.'];
      }
      if ((string) $variation->get('field_date_range')->value <= $this->audience->today()) {
        return ['skip' => 'The session already started.'];
      }
      $family = $this->audience->isInSessions((int) $row['uid'], [(int) $row['variation_id']]);
      if (!$family) {
        return ['skip' => 'No longer registered.'];
      }
      return $this->compose($this->welcomeTexts($product), $family, [$variation]);
    }

    $submission = $this->entityTypeManager->getStorage('webform_submission')->load($row['sid']);
    if (!$submission) {
      return ['skip' => 'The message was deleted.'];
    }
    $texts = $this->messageTexts($submission);
    $family = $this->audience->isInSessions((int) $row['uid'], $texts['sessions']);
    if (!$family) {
      return ['skip' => 'No longer registered.'];
    }
    return $this->compose($texts, $family, $variations->loadMultiple(array_keys($family['sessions'])));
  }

  /**
   * The welcome texts of a program, in English and French.
   */
  public function welcomeTexts(ProductInterface $product): array {
    $en = $product->hasTranslation('en') ? $product->getTranslation('en') : $product;
    $fr = $product->hasTranslation('fr') ? $product->getTranslation('fr') : NULL;
    $body_en = $en->get('field_welcome_body');
    return [
      'subject_en' => (string) $en->get('field_welcome_subject')->value,
      'body_en' => (string) $body_en->value,
      'subject_fr' => $fr ? (string) $fr->get('field_welcome_subject')->value : '',
      'body_fr' => $fr ? (string) $fr->get('field_welcome_body')->value : '',
      'format' => $body_en->format ?: 'basic_html',
    ];
  }

  /**
   * The texts and sessions of a message, from its webform submission.
   */
  public function messageTexts(WebformSubmissionInterface $submission): array {
    $data = $submission->getData();
    $text = function ($value): array {
      // The text_format element saves ['value' => ..., 'format' => ...].
      return is_array($value) ? [(string) ($value['value'] ?? ''), (string) ($value['format'] ?? 'basic_html')] : [(string) $value, 'basic_html'];
    };
    [$body_en, $format] = $text($data['body_en'] ?? '');
    [$body_fr] = $text($data['body_fr'] ?? '');
    return [
      'subject_en' => trim((string) ($data['subject_en'] ?? '')),
      'body_en' => $body_en,
      'subject_fr' => trim((string) ($data['subject_fr'] ?? '')),
      'body_fr' => $body_fr,
      'format' => $format,
      'sessions' => $this->messageSessions($data),
    ];
  }

  /**
   * The sessions a message goes to, from the webform values.
   *
   * @return int[]
   *   Session IDs.
   */
  public function messageSessions(array $data): array {
    if (($data['audience'] ?? '') === 'dates') {
      $from = (string) ($data['date_from'] ?? '');
      return $from === '' ? [] : $this->audience->sessionsOnDates($from, (string) ($data['date_to'] ?? '') ?: $from);
    }
    return array_values(array_filter(array_map('intval', (array) ($data['sessions'] ?? []))));
  }

  /**
   * Sends a test to the person writing it, with made-up children's names.
   *
   * Session details come from the first session given, if any. French is
   * sent too when there's French text.
   *
   * @return int
   *   How many test emails went out.
   */
  public function sendTest(array $texts, AccountInterface $account, array $variations): int {
    $sent = 0;
    $langcodes = NoticeText::language('fr', (string) $texts['subject_fr'], (string) $texts['body_fr']) === 'fr' ? ['en', 'fr'] : ['en'];
    $variations = array_slice(array_values($variations), 0, 1);
    foreach ($langcodes as $langcode) {
      $family = [
        'mail' => $account->getEmail(),
        'langcode' => $langcode,
        'sessions' => [($variations ? (int) $variations[0]->id() : 0) => ['Alex', 'Sam']],
      ];
      $email = $this->compose($texts, $family, $variations);
      $sent += (int) $this->mailer->send($family['mail'], $email['langcode'], '[TEST] ' . $email['subject'], $email['body']);
    }
    return $sent;
  }

  /**
   * Fills in a welcome email or message for one family.
   *
   * @param array $texts
   *   subject_en, body_en, subject_fr, body_fr, format.
   * @param array $family
   *   From Audience::families().
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface[] $variations
   *   The family's sessions in this email.
   */
  public function compose(array $texts, array $family, array $variations): array {
    $langcode = NoticeText::language($family['langcode'] ?? 'en', (string) ($texts['subject_fr'] ?? ''), (string) ($texts['body_fr'] ?? ''));
    $children = [];
    foreach ($family['sessions'] as $names) {
      $children = array_merge($children, $names);
    }
    $values = ['{children}' => NoticeText::names($children, $langcode), '{contact_email}' => $this->mailer->contactMail()];
    $variation = reset($variations) ?: NULL;
    if ($variation instanceof ProductVariationInterface) {
      $values += $this->sessionValues($variation, $langcode);
    }
    $subject = NoticeText::replace((string) $texts['subject_' . $langcode], $values, FALSE);
    $body = (string) check_markup(NoticeText::replace((string) $texts['body_' . $langcode], $values, TRUE), $texts['format'] ?? 'basic_html', $langcode);
    return [
      'to' => $family['mail'],
      'langcode' => $langcode,
      'subject' => trim(preg_replace('/\s+/', ' ', $subject)),
      'body' => $body,
    ];
  }

  /**
   * Placeholder values from a session and its program.
   */
  protected function sessionValues(ProductVariationInterface $variation, string $langcode): array {
    if ($variation->hasTranslation($langcode)) {
      $variation = $variation->getTranslation($langcode);
    }
    $product = $variation->getProduct();
    if ($product && $product->hasTranslation($langcode)) {
      $product = $product->getTranslation($langcode);
    }
    $values = [
      '{program}' => $product ? (string) $product->label() : '',
      '{session}' => (string) $variation->label(),
    ];
    if ($variation->hasField('field_date_range') && !$variation->get('field_date_range')->isEmpty()) {
      $values['{start_date}'] = $this->formatDate((string) $variation->get('field_date_range')->value, $langcode);
      $values['{end_date}'] = $this->formatDate((string) $variation->get('field_date_range')->end_value, $langcode);
    }
    elseif ($variation->hasField('field_date') && !$variation->get('field_date')->isEmpty()) {
      $values['{start_date}'] = $values['{end_date}'] = $this->formatDate((string) $variation->get('field_date')->value, $langcode);
    }
    foreach (['{location}' => 'field_location', '{schedule}' => 'field_schedule', '{what_to_bring}' => 'field_what_to_bring'] as $placeholder => $field) {
      if (!$product || !$product->hasField($field)) {
        continue;
      }
      // A French page with no French text for this field uses the English.
      $source = $product->get($field)->isEmpty() ? $product->getUntranslated() : $product;
      if (!$source->get($field)->isEmpty()) {
        $text = preg_replace('#<(br|/p|/li|/div)[^>]*>#i', "\n", (string) $source->get($field)->value);
        $values[$placeholder] = trim(html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'));
      }
    }
    return $values;
  }

  /**
   * Formats a Y-m-d date as "July 6, 2027" or "6 juillet 2027".
   */
  protected function formatDate(string $date, string $langcode): string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
      return '';
    }
    // Noon, so the day can't shift in any time zone.
    $timestamp = (new \DateTimeImmutable(substr($date, 0, 10) . ' 12:00:00', new \DateTimeZone('UTC')))->getTimestamp();
    return $this->dateFormatter->format($timestamp, 'custom', $langcode === 'fr' ? 'j F Y' : 'F j, Y', 'UTC', $langcode);
  }

}
