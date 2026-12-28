<?php

namespace Drupal\picc_notices\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Url;
use Drupal\picc_notices\Audience;
use Drupal\picc_notices\NoticeText;
use Drupal\picc_notices\Sender;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The program's welcome email fields, and nothing else of the program.
 *
 * A normal content entity form on the "welcome" form mode, so the fields,
 * widgets and translation are Drupal's own. The form edits the language of
 * the page: /fr/... edits the French text.
 */
class WelcomeForm extends ContentEntityForm {

  /**
   * The notice sender.
   */
  protected Sender $sender;

  /**
   * The audience.
   */
  protected Audience $audience;

  /**
   * The language manager.
   */
  protected LanguageManagerInterface $languages;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $form = parent::create($container);
    $form->sender = $container->get('picc_notices.sender');
    $form->audience = $container->get('picc_notices.audience');
    $form->languages = $container->get('language_manager');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state) {
    $form = parent::form($form, $form_state);
    /** @var \Drupal\commerce_product\Entity\ProductInterface $product */
    $product = $this->entity;
    $langcode = $product->language()->getId();
    $other = $langcode === 'fr' ? 'en' : 'fr';
    $other_url = Url::fromRoute('picc_notices.welcome_edit', ['commerce_product' => $product->id()], ['language' => $this->languages->getLanguage($other)]);
    $form['language_note'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#weight' => -50,
      '#value' => ($langcode === 'fr'
        ? $this->t('You are editing the French text. Families who chose French get it. If it\'s empty, they get the English.')
        : $this->t('You are editing the English text.')) . ' <a href="' . $other_url->toString() . '">' . ($other === 'fr' ? $this->t('Edit the French text') : $this->t('Edit the English text')) . '</a>',
    ];
    $items = [];
    foreach (NoticeText::PLACEHOLDERS as $placeholder => $meaning) {
      $items[] = $placeholder . ': ' . $this->t($meaning);
    }
    $form['placeholders'] = [
      '#type' => 'details',
      '#title' => $this->t('Placeholders you can use'),
      '#weight' => 50,
      'list' => ['#theme' => 'item_list', '#items' => $items],
      'note' => ['#markup' => '<p>' . $this->t('Place, schedule and what to bring come from the program page, so you don\'t have to type them twice.') . '</p>'],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  protected function actions(array $form, FormStateInterface $form_state) {
    $actions = parent::actions($form, $form_state);
    unset($actions['delete']);
    $actions['test'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save and send me a test'),
      '#submit' => ['::submitForm', '::save', '::sendTest'],
    ];
    return $actions;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state) {
    $result = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->entity->get('field_welcome_enabled')->value
      ? $this->t('Saved. The welcome email for @program is on.', ['@program' => $this->entity->label()])
      : $this->t('Saved. The welcome email for @program is off, so nothing goes to families.', ['@program' => $this->entity->label()]));
    $form_state->setRedirect('picc_notices.welcome');
    return $result;
  }

  /**
   * Sends a test of the saved text, with the next session's details.
   */
  public function sendTest(array $form, FormStateInterface $form_state): void {
    $sender = $this->sender;
    $audience = $this->audience;
    $product = $this->entityTypeManager->getStorage('commerce_product')->loadUnchanged($this->entity->id());
    $ids = $audience->startingBetween([(int) $product->id()], $audience->today(), '9999-12-31');
    $variations = $this->entityTypeManager->getStorage('commerce_product_variation')->loadMultiple(array_slice($ids, 0, 1));
    $sent = $sender->sendTest($sender->welcomeTexts($product), $this->currentUser(), $variations);
    $this->messenger()->addStatus($this->formatPlural($sent, 'A test went to @mail. Nothing went to families.', '@count tests went to @mail (English and French). Nothing went to families.', ['@mail' => $this->currentUser()->getEmail()]));
    $form_state->setRedirect('picc_notices.welcome_edit', ['commerce_product' => $product->id()]);
  }

}
