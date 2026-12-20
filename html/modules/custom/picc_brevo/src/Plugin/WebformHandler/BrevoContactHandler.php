<?php

namespace Drupal\picc_brevo\Plugin\WebformHandler;

use Drupal\Core\Form\FormStateInterface;
use Drupal\picc_brevo\ContactSync;
use Drupal\webform\Plugin\WebformHandlerBase;
use Drupal\webform\WebformSubmissionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends the person to Brevo when they agree to hear from us.
 *
 * The push happens right after the submission is saved. If Brevo is down,
 * a queue retries on cron. When "Delete the submission" is on, the
 * submission is deleted on cron once Brevo has the contact, so Brevo holds
 * the only copy.
 *
 * @WebformHandler(
 *   id = "picc_brevo_contact",
 *   label = @Translation("Send contact to Brevo"),
 *   category = @Translation("PICC"),
 *   description = @Translation("Adds the person to the Brevo mailing lists with their consent details."),
 *   cardinality = \Drupal\webform\Plugin\WebformHandlerInterface::CARDINALITY_SINGLE,
 *   results = \Drupal\webform\Plugin\WebformHandlerInterface::RESULTS_PROCESSED,
 *   submission = \Drupal\webform\Plugin\WebformHandlerInterface::SUBMISSION_REQUIRED,
 * )
 */
class BrevoContactHandler extends WebformHandlerBase {

  /**
   * The contact sync service.
   */
  protected ContactSync $contactSync;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->contactSync = $container->get('picc_brevo.contact_sync');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'email_key' => 'email',
      'first_name_key' => 'first_name',
      'last_name_key' => '',
      'language_key' => '',
      'interests_key' => '',
      'fixed_interests' => '',
      'consent_key' => 'consent',
      'source' => '',
      'lists' => ['newsletter', 'promotions'],
      'delete_submission' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getSummary() {
    $c = $this->configuration;
    return [
      '#markup' => $this->t('Source: @source. Lists: @lists. @delete', [
        '@source' => $c['source'] ?: '-',
        '@lists' => implode(', ', $c['lists']),
        '@delete' => $c['delete_submission'] ? $this->t('Deletes the submission once Brevo has it.') : $this->t('Keeps the submission.'),
      ]),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $options = ['' => $this->t('- None -')];
    foreach ($this->getWebform()->getElementsInitializedFlattenedAndHasValue() as $key => $element) {
      $options[$key] = ($element['#title'] ?? $key) . " ($key)";
    }
    $c = $this->configuration;
    $form['email_key'] = [
      '#type' => 'select',
      '#title' => $this->t('Email element'),
      '#options' => $options,
      '#required' => TRUE,
      '#default_value' => $c['email_key'],
    ];
    $form['first_name_key'] = [
      '#type' => 'select',
      '#title' => $this->t('First name element'),
      '#options' => $options,
      '#default_value' => $c['first_name_key'],
    ];
    $form['last_name_key'] = [
      '#type' => 'select',
      '#title' => $this->t('Last name element'),
      '#options' => $options,
      '#default_value' => $c['last_name_key'],
    ];
    $form['language_key'] = [
      '#type' => 'select',
      '#title' => $this->t('Language element'),
      '#description' => $this->t('Values must be en or fr. With no element, the language the form was filled in is used.'),
      '#options' => $options,
      '#default_value' => $c['language_key'],
    ];
    $form['interests_key'] = [
      '#type' => 'select',
      '#title' => $this->t('Interests element'),
      '#options' => $options,
      '#default_value' => $c['interests_key'],
    ];
    $form['fixed_interests'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Interests always added'),
      '#description' => $this->t('Comma-separated, such as volunteering.'),
      '#default_value' => $c['fixed_interests'],
    ];
    $form['consent_key'] = [
      '#type' => 'select',
      '#title' => $this->t('Consent element'),
      '#description' => $this->t('A checkbox. The person goes to Brevo only if it is ticked. Its label is saved in Brevo as proof of consent.'),
      '#options' => $options,
      '#required' => TRUE,
      '#default_value' => $c['consent_key'],
    ];
    $form['source'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Consent source'),
      '#description' => $this->t('Saved in Brevo, such as newsletter_form or volunteer_form.'),
      '#required' => TRUE,
      '#default_value' => $c['source'],
    ];
    $form['lists'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Lists'),
      '#options' => [
        'newsletter' => $this->t('Newsletter'),
        'promotions' => $this->t('Promotions'),
      ],
      '#default_value' => $c['lists'],
    ];
    $form['delete_submission'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Delete the submission once Brevo has it'),
      '#default_value' => $c['delete_submission'],
    ];
    return $this->setSettingsParents($form);
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    parent::submitConfigurationForm($form, $form_state);
    $this->applyFormStateToConfiguration($form_state);
    $this->configuration['lists'] = array_values(array_filter($this->configuration['lists']));
    $this->configuration['delete_submission'] = (bool) $this->configuration['delete_submission'];
  }

  /**
   * Submission IDs that were drafts before this save.
   *
   * @var bool[]
   */
  protected array $wasDraft = [];

  /**
   * {@inheritdoc}
   */
  public function preSave(WebformSubmissionInterface $webform_submission) {
    if (!$webform_submission->isNew()) {
      $unchanged = \Drupal::entityTypeManager()->getStorage('webform_submission')->loadUnchanged($webform_submission->id());
      $this->wasDraft[$webform_submission->id()] = $unchanged && $unchanged->isDraft();
    }
  }

  /**
   * {@inheritdoc}
   */
  public function postSave(WebformSubmissionInterface $webform_submission, $update = TRUE) {
    if (!$webform_submission->isCompleted()) {
      return;
    }
    // An edited submission (the volunteer form allows this) only counts when
    // the box was just ticked. A box left ticked from last time isn't new
    // consent, and pushing it could re-add someone who unsubscribed since.
    // A draft being completed now counts as new.
    $was_draft = $this->wasDraft[$webform_submission->id()] ?? FALSE;
    unset($this->wasDraft[$webform_submission->id()]);
    if ($update && !$was_draft) {
      $key = $this->configuration['consent_key'];
      if (!empty($webform_submission->getOriginalData()[$key] ?? NULL)) {
        return;
      }
    }
    $contact = $this->buildContact($webform_submission);
    if ($contact === NULL || !$this->contactSync->isEnabled()) {
      return;
    }

    $item = [
      'sid' => $webform_submission->id(),
      'delete' => $this->configuration['delete_submission'],
      'contact' => $contact,
      'since' => \Drupal::time()->getRequestTime(),
    ];
    $queue = \Drupal::queue('picc_brevo_webform');
    try {
      $result = $this->contactSync->addWithExpressConsent($contact);
      if ($result === ContactSync::BLOCKLISTED) {
        // They left everything and signed up again before the daily cleanup
        // removed the old contact. Retry after the cleanup, keeping the
        // submission until then.
        $queue->createItem($item);
      }
      elseif ($item['delete'] && in_array($result, [ContactSync::CREATED, ContactSync::UPDATED], TRUE)) {
        // Delete on cron, not now: the confirmation page still needs it.
        unset($item['contact']);
        $queue->createItem($item);
      }
    }
    catch (\Throwable $e) {
      $this->getLogger('picc_brevo')->warning('Brevo push failed, will retry on cron: @message', ['@message' => $e->getMessage()]);
      $queue->createItem($item);
    }
  }

  /**
   * Builds the contact from a submission.
   *
   * @return array|null
   *   The contact for ContactSync, or NULL when consent wasn't given.
   */
  public function buildContact(WebformSubmissionInterface $submission): ?array {
    $c = $this->configuration;
    $data = $submission->getData();

    if (empty($data[$c['consent_key']]) || empty($data[$c['email_key']])) {
      return NULL;
    }

    $value = fn(string $key) => $key !== '' ? ($data[$key] ?? NULL) : NULL;

    $language = $value($c['language_key']) ?: $submission->language()->getId();
    $interests = (array) ($value($c['interests_key']) ?? []);
    foreach (explode(',', $c['fixed_interests']) as $fixed) {
      $interests[] = trim($fixed);
    }
    $consent_element = $this->getWebform()->getElement($c['consent_key']);

    return [
      'email' => $data[$c['email_key']],
      'first_name' => $value($c['first_name_key']),
      'last_name' => $value($c['last_name_key']),
      'language' => in_array($language, ['en', 'fr'], TRUE) ? $language : 'en',
      'interests' => array_values(array_unique(array_filter($interests))),
      'source' => $c['source'],
      // Replace tokens so the record holds the exact wording the person saw,
      // for example the club address from [site:contact-mail].
      'consent_text' => isset($consent_element['#title']) ? strip_tags((string) $this->replaceTokens($consent_element['#title'], $submission)) : NULL,
      'lists' => $c['lists'],
    ];
  }

}
