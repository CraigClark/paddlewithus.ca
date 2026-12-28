<?php

namespace Drupal\picc_notices;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Utility\Token;
use Drupal\symfony_mailer\EmailInterface;
use Drupal\symfony_mailer\MailerPlusInterface;

/**
 * Sends one notice email to one family.
 */
class NoticeMailer {

  /**
   * The symfony_mailer tag. The mail log counts emails with this tag as notices.
   */
  const TAG = 'picc_notices.notice';

  public function __construct(
    protected readonly MailerPlusInterface $mailer,
    protected readonly Token $token,
    protected readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Sends the email.
   *
   * @param string $to
   *   The family's email address.
   * @param string $langcode
   *   en or fr.
   * @param string $subject
   *   Plain text.
   * @param string $body
   *   Filtered HTML.
   */
  public function send(string $to, string $langcode, string $subject, string $body): bool {
    $reply_to = $this->contactMail();
    // symfony_mailer 2.x: "to" is set in the init phase, everything else
    // (reply-to included) in the build phase.
    $email = $this->mailer->newEmail(self::TAG)->setTo($to);
    $email->addCallback(function (EmailInterface $email) use ($subject, $body, $reply_to) {
      $email->setSubject($subject)->setBody(['#markup' => Markup::create($body)]);
      if ($reply_to) {
        $email->setReplyTo($reply_to);
      }
    });
    return $email->send();
  }

  /**
   * The club contact email, or the site email if it isn't set.
   */
  public function contactMail(): string {
    $mail = trim($this->token->replace('[site:contact-mail]', [], ['clear' => TRUE]));
    if ($mail === '' || !str_contains($mail, '@')) {
      $mail = (string) $this->configFactory->get('system.site')->get('mail');
    }
    return $mail;
  }

}
