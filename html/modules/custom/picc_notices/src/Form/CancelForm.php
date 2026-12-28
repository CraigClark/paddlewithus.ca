<?php

namespace Drupal\picc_notices\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\picc_notices\NoticeStore;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Stops the emails of a message that haven't gone out yet.
 */
class CancelForm extends ConfirmFormBase {

  /**
   * The message: a program_notice webform submission.
   *
   * @var \Drupal\webform\WebformSubmissionInterface
   */
  protected $submission;

  public function __construct(
    protected readonly NoticeStore $store,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('picc_notices.store'), $container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'picc_notices_cancel';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $sid = NULL): array {
    $this->submission = $this->entityTypeManager->getStorage('webform_submission')->load((int) $sid);
    if (!$this->submission || $this->submission->getWebform()->id() !== 'program_notice') {
      throw new NotFoundHttpException();
    }
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Stop "@subject"?', ['@subject' => $this->submission->getElementData('subject_en')]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    $counts = $this->store->counts('message', (int) $this->submission->id());
    return $this->t('@waiting emails haven\'t gone out yet. They won\'t be sent. The @sent that already went out can\'t be taken back.', [
      '@waiting' => $counts[NoticeStore::PENDING],
      '@sent' => $counts[NoticeStore::SENT],
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Stop the message');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('picc_notices.message', ['sid' => $this->submission->id()]);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $stopped = $this->store->cancelMessage((int) $this->submission->id());
    $this->messenger()->addStatus($this->formatPlural($stopped, 'Stopped. 1 email won\'t go out.', 'Stopped. @count emails won\'t go out.'));
    $this->logger('picc_notices')->notice('Message @sid stopped by @user, @count emails not sent.', ['@sid' => $this->submission->id(), '@user' => $this->currentUser()->getAccountName(), '@count' => $stopped]);
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
