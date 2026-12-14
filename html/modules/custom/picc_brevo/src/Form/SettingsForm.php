<?php

namespace Drupal\picc_brevo\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/**
 * Settings for sending contacts to Brevo.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'picc_brevo_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['picc_brevo.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('picc_brevo.settings');
    $has_key = (string) $this->configFactory->get('brevo.settings')->get('api_key') !== '';

    $form['api_key'] = [
      '#type' => 'item',
      '#title' => $this->t('API key'),
      '#markup' => $has_key
        ? $this->t('Set.')
        : $this->t('Not set. Add it to settings.local.php for this site, not the <a href=":url">Brevo settings form</a>, so it never ends up in the code repository.', [
          ':url' => Url::fromRoute('brevo.admin_settings_form')->toString(),
        ]),
    ];
    $form['mode'] = [
      '#type' => 'item',
      '#title' => $this->t('Mode'),
      // Read with overrides: prod sets live in settings.local.php.
      '#markup' => $this->configFactory->get('picc_brevo.settings')->get('mode') === 'live'
        ? $this->t('Live. This site writes to the real lists.')
        : $this->t('Test. This site only writes to the test list, and only for the test emails below. Only prod is set to live, in settings.local.php.'),
    ];
    $form['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Send contacts to Brevo'),
      '#description' => $this->t('While this is off, signups stay in Drupal and nothing goes to Brevo.'),
      '#default_value' => $config->get('enabled'),
    ];
    $form['newsletter_list_id'] = [
      '#type' => 'number',
      '#title' => $this->t('Newsletter list ID'),
      '#description' => $this->t('From Brevo, under Contacts, then Lists. Run <code>drush picc-brevo:lists</code> to see them.'),
      '#min' => 0,
      '#default_value' => $config->get('newsletter_list_id'),
    ];
    $form['promotions_list_id'] = [
      '#type' => 'number',
      '#title' => $this->t('Promotions list ID'),
      '#min' => 0,
      '#default_value' => $config->get('promotions_list_id'),
    ];
    $form['test_list_id'] = [
      '#type' => 'number',
      '#title' => $this->t('Test list ID'),
      '#min' => 0,
      '#default_value' => $config->get('test_list_id'),
    ];
    $form['test_emails'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Test emails'),
      '#description' => $this->t('In test mode, only these emails go to Brevo. One per line. A line starting with @ allows a whole domain. Saved on this site only, never exported to the code repository.'),
      '#default_value' => $config->get('test_emails'),
    ];
    $this->flagOverrides($form);
    return parent::buildForm($form, $form_state);
  }

  /**
   * Marks fields a settings file overrides on this site.
   *
   * The form shows the saved value, but a line in settings.php or
   * settings.local.php wins. Without this, a change here looks saved and
   * silently does nothing.
   */
  protected function flagOverrides(array &$form): void {
    $saved = $this->config('picc_brevo.settings');
    $effective = $this->configFactory->get('picc_brevo.settings');
    foreach (['enabled', 'newsletter_list_id', 'promotions_list_id', 'test_list_id', 'test_emails'] as $key) {
      if (!isset($form[$key]) || $saved->get($key) == $effective->get($key)) {
        continue;
      }
      $value = $effective->get($key);
      $shown = is_bool($value) ? ($value ? $this->t('on') : $this->t('off')) : (string) $value;
      if ($key === 'test_emails') {
        $shown = $this->formatPlural(count(array_filter(preg_split('/\R/', (string) $value))), '1 line', '@count lines');
      }
      $form[$key]['#disabled'] = TRUE;
      $form[$key]['#default_value'] = $value;
      $form[$key]['#description'] = $this->t('Set in a settings file (settings.php or settings.local.php) on this site, so it can\'t be changed here. This site uses: @value.', ['@value' => $shown]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('picc_brevo.settings');
    $values = [
      'enabled' => (bool) $form_state->getValue('enabled'),
      'newsletter_list_id' => (int) $form_state->getValue('newsletter_list_id'),
      'promotions_list_id' => (int) $form_state->getValue('promotions_list_id'),
      'test_list_id' => (int) $form_state->getValue('test_list_id'),
      'test_emails' => trim((string) $form_state->getValue('test_emails')),
    ];
    foreach ($values as $key => $value) {
      // An overridden field shows the settings file's value. Saving it would
      // copy that value into config, and from there into the code repository.
      if (!empty($form[$key]['#disabled'])) {
        continue;
      }
      $config->set($key, $value);
    }
    $config->save();
    parent::submitForm($form, $form_state);
  }


}
