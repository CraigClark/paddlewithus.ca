<?php

namespace Drupal\picc_notices_test;

use Drupal\picc_notices\NoticeMailer;

/**
 * Stands in for the notice mailer and records what it was asked to send.
 */
class RecordingMailer extends NoticeMailer {

  /**
   * Each email: to, langcode, subject, body.
   */
  public array $sent = [];

  /**
   * When TRUE, every send fails.
   */
  public bool $fail = FALSE;

  public function __construct() {}

  /**
   * {@inheritdoc}
   */
  public function send(string $to, string $langcode, string $subject, string $body): bool {
    if ($this->fail) {
      return FALSE;
    }
    $this->sent[] = ['to' => $to, 'langcode' => $langcode, 'subject' => $subject, 'body' => $body];
    // Real sends are counted by hook_mailer_post_send(). Count these too.
    \Drupal::service('picc_notices.store')->logMail(TRUE);
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function contactMail(): string {
    return 'club@example.com';
  }

}
