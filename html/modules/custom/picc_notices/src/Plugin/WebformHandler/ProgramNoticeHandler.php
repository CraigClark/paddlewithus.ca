<?php

namespace Drupal\picc_notices\Plugin\WebformHandler;

use Drupal\Core\Form\FormStateInterface;
use Drupal\picc_notices\NoticeText;
use Drupal\webform\Plugin\WebformHandlerBase;
use Drupal\webform\WebformInterface;
use Drupal\webform\WebformSubmissionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Turns a program_notice submission into one email per family.
 *
 * The webform holds the text and the picked sessions. This handler checks
 * that some sessions match, shows the family count and delivery time on the
 * preview page, and queues the emails when the message is sent. The emails
 * go out later, slowly, from "drush picc-notices:send".
 *
 * @WebformHandler(
 *   id = "picc_program_notice",
 *   label = @Translation("PICC program notice"),
 *   category = @Translation("PICC"),
 *   description = @Translation("Emails the families in the picked sessions, under the hourly limit."),
 *   cardinality = \Drupal\webform\Plugin\WebformHandlerInterface::CARDINALITY_SINGLE,
 *   results = \Drupal\webform\Plugin\WebformHandlerInterface::RESULTS_PROCESSED,
 *   submission = \Drupal\webform\Plugin\WebformHandlerInterface::SUBMISSION_REQUIRED,
 * )
 */
class ProgramNoticeHandler extends WebformHandlerBase {

  /**
   * An estimated delivery longer than this gets the "urgent? use Brevo" warning.
   */
  const SLOW_MINUTES = 60;

  /**
   * The notice sender.
   *
   * @var \Drupal\picc_notices\Sender
   */
  protected $sender;

  /**
   * The send records.
   *
   * @var \Drupal\picc_notices\NoticeStore
   */
  protected $store;

  /**
   * The audience.
   *
   * @var \Drupal\picc_notices\Audience
   */
  protected $audience;

  /**
   * The person writing the message.
   *
   * @var \Drupal\Core\Session\AccountInterface
   */
  protected $account;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->sender = $container->get('picc_notices.sender');
    $instance->store = $container->get('picc_notices.store');
    $instance->audience = $container->get('picc_notices.audience');
    $instance->account = $container->get('current_user');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state, WebformSubmissionInterface $webform_submission) {
    $data = $webform_submission->getData();
    if (($data['audience'] ?? '') === 'dates' && empty($data['date_from'])) {
      $form_state->setErrorByName('date_from', $this->t('Enter the first day.'));
      return;
    }
    if (!$this->sender->messageSessions($data)) {
      $form_state->setErrorByName(($data['audience'] ?? '') === 'dates' ? 'date_from' : 'sessions', $this->t('No sessions match. Pick other sessions or days.'));
    }
  }

  /**
   * {@inheritdoc}
   *
   * On the preview page, says how many families get it and when.
   */
  public function alterForm(array &$form, FormStateInterface $form_state, WebformSubmissionInterface $webform_submission) {
    if ($form_state->get('current_page') !== WebformInterface::PAGE_PREVIEW) {
      return;
    }
    $data = $webform_submission->getData();
    $sessions = $this->sender->messageSessions($data);
    $count = count($this->audience->families($sessions));
    $config = $this->configFactory->get('picc_notices.settings');
    $lines = [];
    if (!empty($data['test_only'])) {
      $lines[] = $this->t('This is a test. It goes only to you, @mail, with made-up names. Nothing goes to families.', ['@mail' => $this->account->getEmail()]);
    }
    else {
      $lines[] = $this->formatPlural($count, 'This goes to 1 family, in @sessions.', 'This goes to @count families, in @sessions.', [
        '@sessions' => $this->formatPlural(count($sessions), '1 session', '@count sessions'),
      ]);
      $minutes = NoticeText::minutes($this->store->pendingCount() + $count, (int) $config->get('hourly_notice_cap'));
      if ($config->get('paused')) {
        $lines[] = $this->t('Sending is paused right now. Your message will wait until it starts again.');
      }
      elseif ($count) {
        $lines[] = $this->t('The last of them should go out in about @time.', ['@time' => $this->duration($minutes)]);
        if ($minutes > self::SLOW_MINUTES) {
          $lines[] = $this->t('That\'s more than an hour. If families need this today, use the emergency list in Brevo instead.');
        }
      }
    }
    $form['picc_notice_summary'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#attributes' => ['class' => ['alert', $count || !empty($data['test_only']) ? 'alert-info' : 'alert-warning']],
      '#value' => implode('<br>', array_map('strval', $lines)),
      '#weight' => -100,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function postSave(WebformSubmissionInterface $webform_submission, $update = TRUE) {
    if ($update || !$webform_submission->isCompleted()) {
      return;
    }
    if ($webform_submission->getElementData('test_only')) {
      $texts = $this->sender->messageTexts($webform_submission);
      $variations = $this->entityTypeManager->getStorage('commerce_product_variation')->loadMultiple(array_slice($texts['sessions'], 0, 1));
      $sent = $this->sender->sendTest($texts, $this->account, $variations);
      $this->messenger()->addStatus($this->formatPlural($sent, 'A test went to @mail. Nothing went to families.', '@count tests went to @mail (English and French). Nothing went to families.', ['@mail' => $this->account->getEmail()]));
      return;
    }
    $queued = $this->sender->queueMessage($webform_submission);
    $this->messenger()->addStatus($this->formatPlural($queued, 'Your message is queued for 1 family.', 'Your message is queued for @count families.'));
  }

  /**
   * {@inheritdoc}
   */
  public function confirmForm(array &$form, FormStateInterface $form_state, WebformSubmissionInterface $webform_submission) {
    $form_state->setRedirect('picc_notices.message', ['sid' => $webform_submission->id()]);
  }

  /**
   * "30 minutes" or "3 hours".
   */
  protected function duration(int $minutes): string {
    if ($minutes >= 120) {
      return (string) $this->formatPlural((int) ceil($minutes / 60), '1 hour', '@count hours');
    }
    return (string) $this->formatPlural($minutes, '1 minute', '@count minutes');
  }

}
