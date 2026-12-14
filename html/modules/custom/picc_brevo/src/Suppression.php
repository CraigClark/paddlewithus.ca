<?php

namespace Drupal\picc_brevo;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Remembers who left our mailing lists.
 *
 * Brevo forgets an opt-out when a contact is deleted, and we delete contacts
 * to stay under the plan's contact limit. This table is the record that
 * survives, so no sync from Drupal adds those people back. It holds a hash of
 * the email, never the address itself.
 *
 * New express consent (a signup form, the checkout box) clears the record.
 */
class Suppression {

  public function __construct(
    protected readonly Connection $database,
    protected readonly TimeInterface $time,
  ) {}

  /**
   * Trims and lowercases an email so the same address always matches.
   */
  public static function normalize(string $email): string {
    return mb_strtolower(trim($email));
  }

  /**
   * Hashes a normalized email.
   */
  public static function hash(string $email): string {
    return hash('sha256', self::normalize($email));
  }

  /**
   * Whether this email is on the opt-out record.
   */
  public function isSuppressed(string $email): bool {
    return (bool) $this->database->select('picc_brevo_suppression', 's')
      ->fields('s', ['email_hash'])
      ->condition('email_hash', self::hash($email))
      ->execute()
      ->fetchField();
  }

  /**
   * Adds an email to the opt-out record. Keeps the first reason recorded.
   */
  public function add(string $email, string $reason): void {
    // insertFields() before key(): the other way round, insertFields()
    // replaces the key column and the insert fails.
    $this->database->merge('picc_brevo_suppression')
      ->insertFields([
        'reason' => $reason,
        'created' => $this->time->getRequestTime(),
      ])
      ->key('email_hash', self::hash($email))
      ->execute();
  }

  /**
   * Removes an email from the opt-out record, after new express consent.
   */
  public function remove(string $email): void {
    $this->database->delete('picc_brevo_suppression')
      ->condition('email_hash', self::hash($email))
      ->execute();
  }

}
