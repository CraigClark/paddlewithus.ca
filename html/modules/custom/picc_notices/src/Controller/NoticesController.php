<?php

namespace Drupal\picc_notices\Controller;

use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\picc_notices\Audience;
use Drupal\picc_notices\NoticeStore;
use Drupal\picc_notices\NoticeText;
use Drupal\picc_notices\Sender;
use Drupal\webform\WebformSubmissionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The message history, one message, and the list of welcome emails.
 *
 * Messages are program_notice webform submissions. These pages add what
 * webform's own results page can't show: how the sending is going.
 */
class NoticesController extends ControllerBase {

  public function __construct(
    protected readonly NoticeStore $store,
    protected readonly Audience $audience,
    protected readonly Sender $sender,
    protected readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('picc_notices.store'),
      $container->get('picc_notices.audience'),
      $container->get('picc_notices.sender'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Lists the messages, newest first.
   */
  public function history(): array {
    $build['status'] = $this->queueStatus();
    $storage = $this->entityTypeManager()->getStorage('webform_submission');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('webform_id', Sender::WEBFORM)
      ->condition('in_draft', 0)
      ->sort('sid', 'DESC')
      ->range(0, 100)
      ->execute();
    $rows = [];
    foreach ($storage->loadMultiple($ids) as $sid => $submission) {
      $rows[] = [
        $this->dateFormatter->format($submission->getCreatedTime(), 'custom', 'F j, Y g:i a'),
        Link::createFromRoute($submission->getElementData('subject_en') ?: $this->t('(no subject)'), 'picc_notices.message', ['sid' => $sid]),
        $this->audienceText($submission),
        $submission->getOwner()?->getDisplayName() ?? '',
        $this->summary($submission),
      ];
    }
    $build['table'] = [
      '#type' => 'table',
      '#header' => [$this->t('Date'), $this->t('Subject'), $this->t('Sent to'), $this->t('From'), $this->t('Status')],
      '#rows' => $rows,
      '#empty' => $this->t('No messages yet.'),
    ];
    $build['#cache']['max-age'] = 0;
    return $build;
  }

  /**
   * Shows one message and how its sending is going.
   */
  public function message(int $sid): array {
    $submission = $this->entityTypeManager()->getStorage('webform_submission')->load($sid);
    if (!$submission || $submission->getWebform()->id() !== Sender::WEBFORM) {
      throw new NotFoundHttpException();
    }
    $counts = $this->store->counts('message', $sid);
    $build['#title'] = $submission->getElementData('subject_en');
    $build['facts'] = [
      '#theme' => 'item_list',
      '#items' => [
        $this->t('Sent to: @who', ['@who' => $this->audienceText($submission)]),
        $this->t('Written by @name on @date', [
          '@name' => $submission->getOwner()?->getDisplayName() ?? '',
          '@date' => $this->dateFormatter->format($submission->getCreatedTime(), 'custom', 'F j, Y g:i a'),
        ]),
        $this->t('Status: @status', ['@status' => $this->summary($submission)]),
      ],
    ];
    if ($counts[NoticeStore::PENDING] > 0) {
      $build['cancel'] = Link::createFromRoute($this->t('Stop the emails that haven\'t gone out'), 'picc_notices.cancel', ['sid' => $sid], ['attributes' => ['class' => ['btn', 'btn-error', 'button']]])->toRenderable();
    }
    $build['text'] = $this->entityTypeManager()->getViewBuilder('webform_submission')->view($submission, 'html');
    $build['back'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      'link' => Link::createFromRoute($this->t('Back to messages'), 'picc_notices.history')->toRenderable(),
    ];
    $build['#cache']['max-age'] = 0;
    return $build;
  }

  /**
   * Lists programs with sessions coming up, and their welcome email.
   */
  public function welcome(): array {
    $build['intro'] = [
      '#markup' => '<p>' . $this->t('Each program can send families a welcome email before their session starts. It goes out the set number of days before. Anyone who registers later gets it within a few hours, until the session starts. A family gets it once per session.') . '</p>',
    ];
    $today = $this->audience->today();
    $variations = $this->entityTypeManager()->getStorage('commerce_product_variation');
    $ids = $variations->getQuery()->accessCheck(FALSE)
      ->condition('type', 'activity')
      ->condition('field_date_range.value', $today, '>')
      ->sort('field_date_range.value')
      ->execute();
    $next = [];
    foreach ($variations->loadMultiple($ids) as $variation) {
      $next[(int) $variation->getProductId()] ??= (string) $variation->get('field_date_range')->value;
    }
    $rows = [];
    foreach ($this->entityTypeManager()->getStorage('commerce_product')->loadMultiple(array_keys($next)) as $product_id => $product) {
      $on = (bool) $product->get('field_welcome_enabled')->value;
      $days = (int) ($product->get('field_welcome_days')->value ?: 7);
      $start = new \DateTimeImmutable($next[$product_id]);
      $goes = $start->modify("-$days days");
      if (!$on) {
        $when = '';
      }
      elseif ($goes->format('Y-m-d') <= $today) {
        $when = $this->t('Now: @days days before. Families who register now get it within a few hours.', ['@days' => $days]);
      }
      else {
        $when = $this->t('@days days before, around @date', ['@days' => $days, '@date' => $goes->format('F j, Y')]);
      }
      $rows[] = [
        $product->label(),
        $on ? $this->t('On') : $this->t('Off'),
        $start->format('F j, Y'),
        $when,
        Link::fromTextAndUrl($this->t('Edit'), Url::fromRoute('picc_notices.welcome_edit', ['commerce_product' => $product_id])),
      ];
    }
    $build['table'] = [
      '#type' => 'table',
      '#header' => [$this->t('Program'), $this->t('Welcome email'), $this->t('Next session starts'), $this->t('Goes out'), ''],
      '#rows' => $rows,
      '#empty' => $this->t('No program has a session coming up.'),
    ];
    $build['#cache']['max-age'] = 0;
    return $build;
  }

  /**
   * Only paddling programs have welcome emails.
   */
  public function welcomeAccess(ProductInterface $commerce_product): AccessResult {
    return AccessResult::allowedIf($commerce_product->bundle() === 'activity' && $commerce_product->hasField('field_welcome_enabled'))->addCacheableDependency($commerce_product);
  }

  /**
   * "Welcome email: Summer camp".
   */
  public function welcomeTitle(ProductInterface $commerce_product): string {
    return (string) $this->t('Welcome email: @program', ['@program' => $commerce_product->label()]);
  }

  /**
   * A line about waiting emails and the hourly limit.
   */
  protected function queueStatus(): array {
    $config = $this->config('picc_notices.settings');
    $pending = $this->store->pendingCount();
    if ($config->get('paused')) {
      $text = $this->t('Sending is paused. @count emails are waiting.', ['@count' => $pending]);
    }
    elseif ($pending) {
      $text = $this->t('@count emails are waiting. They should all be out in about @time.', [
        '@count' => $pending,
        '@time' => $this->duration(NoticeText::minutes($pending, (int) $config->get('hourly_notice_cap'))),
      ]);
    }
    else {
      $text = $this->t('No emails are waiting.');
    }
    return ['#markup' => '<p>' . $text . '</p>'];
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

  /**
   * Who a message went to, in a few words.
   */
  protected function audienceText(WebformSubmissionInterface $submission): string {
    $data = $submission->getData();
    if (!empty($data['test_only'])) {
      return (string) $this->t('Test to the writer only');
    }
    if (($data['audience'] ?? '') === 'dates') {
      $to = ($data['date_to'] ?? '') ?: $data['date_from'];
      return $to === $data['date_from']
        ? (string) $this->t('Sessions on @date', ['@date' => $data['date_from']])
        : (string) $this->t('Sessions from @from to @to', ['@from' => $data['date_from'], '@to' => $to]);
    }
    $labels = [];
    foreach ($this->entityTypeManager()->getStorage('commerce_product_variation')->loadMultiple($this->sender->messageSessions($data)) as $variation) {
      $labels[] = $variation->label();
    }
    return implode('; ', $labels);
  }

  /**
   * "12 sent, 3 waiting" and so on.
   */
  protected function summary(WebformSubmissionInterface $submission): string {
    if ($submission->getElementData('test_only')) {
      return (string) $this->t('Test sent');
    }
    $counts = $this->store->counts('message', (int) $submission->id());
    $labels = [
      NoticeStore::SENT => $this->t('sent'),
      NoticeStore::PENDING => $this->t('waiting'),
      NoticeStore::SENDING => $this->t('sending'),
      NoticeStore::FAILED => $this->t('failed'),
      NoticeStore::SKIPPED => $this->t('skipped (no longer registered)'),
      NoticeStore::CANCELLED => $this->t('stopped'),
    ];
    $parts = [];
    foreach ($labels as $key => $label) {
      if (!empty($counts[$key])) {
        $parts[] = $counts[$key] . ' ' . $label;
      }
    }
    return implode(', ', $parts) ?: (string) $this->t('No families');
  }

}
