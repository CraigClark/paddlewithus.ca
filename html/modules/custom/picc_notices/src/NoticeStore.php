<?php

namespace Drupal\picc_notices;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;

/**
 * Reads and writes the send records and the mail log.
 *
 * The texts live elsewhere: welcome emails in fields on the program, and
 * messages in program_notice webform submissions. Only who, when and how it
 * went is kept here, one row per family per email. The unique key makes
 * sure a family never gets the same email twice, and the status lets a
 * waiting email be stopped. Drupal's queue API has neither, which is why
 * this is a table of its own.
 */
class NoticeStore {

  /**
   * Send record statuses.
   */
  const PENDING = 'pending';
  const SENDING = 'sending';
  const SENT = 'sent';
  const FAILED = 'failed';
  const SKIPPED = 'skipped';
  const CANCELLED = 'cancelled';

  public function __construct(
    protected readonly Connection $database,
    protected readonly TimeInterface $time,
  ) {}

  /**
   * Adds a send record unless one exists for the same email.
   *
   * @param string $kind
   *   welcome or message.
   * @param int $sid
   *   The webform submission of a message, or 0 for a welcome email.
   * @param int $variation_id
   *   The session of a welcome email, or 0 for a message.
   * @param int $uid
   *   The family's account.
   *
   * @return bool
   *   TRUE if it was added.
   */
  public function addRecipient(string $kind, int $sid, int $variation_id, int $uid): bool {
    $exists = $this->database->select('picc_notices_recipient', 'r')
      ->fields('r', ['rid'])
      ->condition('kind', $kind)
      ->condition('sid', $sid)
      ->condition('variation_id', $variation_id)
      ->condition('uid', $uid)
      ->execute()
      ->fetchField();
    if ($exists) {
      return FALSE;
    }
    try {
      $this->database->insert('picc_notices_recipient')
        ->fields([
          'kind' => $kind,
          'sid' => $sid,
          'variation_id' => $variation_id,
          'uid' => $uid,
          'status' => self::PENDING,
          'created' => $this->time->getRequestTime(),
        ])
        ->execute();
      return TRUE;
    }
    catch (IntegrityConstraintViolationException) {
      // Another run added it first. The unique key keeps it to one.
      return FALSE;
    }
  }

  /**
   * Returns the oldest waiting send records.
   */
  public function pending(int $limit): array {
    if ($limit <= 0) {
      return [];
    }
    return $this->database->select('picc_notices_recipient', 'r')
      ->fields('r')
      ->condition('status', self::PENDING)
      ->orderBy('rid')
      ->range(0, $limit)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Counts the waiting send records.
   */
  public function pendingCount(): int {
    return (int) $this->database->select('picc_notices_recipient', 'r')
      ->condition('status', self::PENDING)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Claims a waiting record so no other run sends it.
   *
   * @return bool
   *   TRUE if this run got it.
   */
  public function claim(int $rid): bool {
    return (bool) $this->database->update('picc_notices_recipient')
      // Until it finishes, "sent" holds when it was claimed.
      ->fields(['status' => self::SENDING, 'sent' => $this->time->getCurrentTime()])
      ->condition('rid', $rid)
      ->condition('status', self::PENDING)
      ->execute();
  }

  /**
   * Records how a send went.
   */
  public function finish(int $rid, string $status, string $note = ''): void {
    $this->database->update('picc_notices_recipient')
      ->fields([
        'status' => $status,
        'note' => mb_substr($note, 0, 255),
        'sent' => $status === self::SENT ? $this->time->getCurrentTime() : 0,
      ])
      ->condition('rid', $rid)
      ->execute();
  }

  /**
   * Marks records stuck in "sending" as failed.
   *
   * A run that died halfway leaves them there. After an hour it's safe to
   * assume the run is gone. The email may have gone out, so they're marked
   * failed, never sent again.
   */
  public function releaseStuck(): int {
    return $this->database->update('picc_notices_recipient')
      ->fields(['status' => self::FAILED, 'note' => 'The sender stopped before it finished. The email may or may not have gone out.'])
      ->condition('status', self::SENDING)
      ->condition('sent', $this->time->getCurrentTime() - 3600, '<')
      ->execute();
  }

  /**
   * Counts send records by status.
   *
   * @param string $kind
   *   welcome or message.
   * @param int|null $sid
   *   Only this message.
   */
  public function counts(string $kind, ?int $sid = NULL): array {
    $query = $this->database->select('picc_notices_recipient', 'r')
      ->condition('kind', $kind);
    if ($sid !== NULL) {
      $query->condition('sid', $sid);
    }
    $query->addField('r', 'status');
    $query->addExpression('COUNT(*)', 'total');
    $query->groupBy('status');
    return array_map('intval', $query->execute()->fetchAllKeyed()) + array_fill_keys([self::PENDING, self::SENDING, self::SENT, self::FAILED, self::SKIPPED, self::CANCELLED], 0);
  }

  /**
   * Stops the waiting emails of a message.
   *
   * @return int
   *   How many emails were stopped.
   */
  public function cancelMessage(int $sid): int {
    return $this->database->update('picc_notices_recipient')
      ->fields(['status' => self::CANCELLED])
      ->condition('kind', 'message')
      ->condition('sid', $sid)
      ->condition('status', self::PENDING)
      ->execute();
  }

  /**
   * Deletes the send records of a message, when its submission is deleted.
   */
  public function deleteMessage(int $sid): void {
    $this->database->delete('picc_notices_recipient')
      ->condition('kind', 'message')
      ->condition('sid', $sid)
      ->execute();
  }

  /**
   * Records that the site sent an email.
   */
  public function logMail(bool $notice): void {
    $this->database->insert('picc_notices_mail_log')
      ->fields(['sent' => $this->time->getCurrentTime(), 'notice' => (int) $notice])
      ->execute();
  }

  /**
   * Counts emails sent in the last hour.
   *
   * @return int[]
   *   ['all' => every email, 'notice' => notices only].
   */
  public function lastHour(): array {
    return $this->sentWithin(3600);
  }

  /**
   * Counts emails sent in the last 24 hours.
   *
   * Google counts a rolling 24 hours, not a calendar day. purge() keeps the
   * log just as long.
   *
   * @return int[]
   *   ['all' => every email, 'notice' => notices only].
   */
  public function lastDay(): array {
    return $this->sentWithin(86400);
  }

  /**
   * Counts emails sent in the last number of seconds.
   */
  protected function sentWithin(int $seconds): array {
    $since = $this->time->getCurrentTime() - $seconds;
    $all = (int) $this->database->select('picc_notices_mail_log', 'l')
      ->condition('sent', $since, '>')
      ->countQuery()->execute()->fetchField();
    $notice = (int) $this->database->select('picc_notices_mail_log', 'l')
      ->condition('sent', $since, '>')
      ->condition('notice', 1)
      ->countQuery()->execute()->fetchField();
    return ['all' => $all, 'notice' => $notice];
  }

  /**
   * Deletes old welcome records and mail log rows.
   *
   * Message records go when their webform submission is purged, through
   * deleteMessage().
   *
   * @return array
   *   How many welcome records and log rows were deleted.
   */
  public function purge(int $retention_days): array {
    $now = $this->time->getRequestTime();
    $welcome = $this->database->delete('picc_notices_recipient')
      ->condition('kind', 'welcome')
      ->condition('created', $now - max(30, $retention_days) * 86400, '<')
      ->execute();
    $log = $this->database->delete('picc_notices_mail_log')
      ->condition('sent', $now - 86400, '<')
      ->execute();
    return ['welcome' => $welcome, 'log' => $log];
  }

}
