<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the sign-up steps: page title, message and return to the program.
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class AccountSignUpTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'options', 'path', 'picc_ext'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user']);
    // picc_ext's module file holds the form submit functions.
    $this->container->get('module_handler')->loadInclude('picc_ext', 'module');
  }

  /**
   * Only paths on this site count as a place to return to.
   */
  public function testReturnPath(): void {
    $this->assertSame('/en/program/summer-sprint', _picc_ext_return_path('/en/program/summer-sprint'));
    $this->assertNull(_picc_ext_return_path('https://example.com/'));
    $this->assertNull(_picc_ext_return_path('//example.com/'));
    $this->assertNull(_picc_ext_return_path('program'));
    $this->assertNull(_picc_ext_return_path('/\\evil.com'));
    $this->assertNull(_picc_ext_return_path('/%5Cevil.com'));
    $this->assertNull(_picc_ext_return_path('/%5cevil.com'));
    $this->assertNull(_picc_ext_return_path("/en/program\nLocation: x"));
    $this->assertNull(_picc_ext_return_path('/en/user/register'));
    $this->assertNull(_picc_ext_return_path(NULL));
    $this->assertNull(_picc_ext_return_path(['/en/program']));
  }

  /**
   * The sign-up page is called "Create an account".
   */
  public function testTitle(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('user.register');
    $this->assertSame('Create an account', $route->getDefault('_title'));
  }

  /**
   * Core's welcome message is swapped for the next step. Others stay.
   */
  public function testWelcomeMessage(): void {
    $messenger = $this->container->get('messenger');
    $messenger->addStatus('Something else.');
    $messenger->addStatus(t('A welcome message with further instructions has been sent to your email address.'));
    _picc_ext_replace_welcome_message();
    $this->assertSame([
      'Something else.',
      'Check your email for a link to set your password. Then come back to finish registering.',
    ], array_map('strval', $messenger->messagesByType('status')));

    // With no core message, nothing is added.
    $messenger->deleteAll();
    $messenger->addStatus('Saved.');
    _picc_ext_replace_welcome_message();
    $this->assertSame(['Saved.'], array_map('strval', $messenger->messagesByType('status')));
  }

  /**
   * A new account goes back to its program after setting a password, once.
   */
  public function testReturnToProgram(): void {
    $account = $this->createUser();
    $this->pushRequest('/en/user/register', ['destination' => '/en/program/summer-sprint']);
    $form_state = $this->formState($account);
    $form = [];
    picc_ext_register_set_first_login_flag_submit($form, $form_state);
    $data = $this->container->get('user.data');
    $this->assertSame('/en/program/summer-sprint', $data->get('picc_ext', $account->id(), 'return_to'));

    // The one-time link: the first save sends them back to the program.
    $this->pushRequest('/en/user/' . $account->id() . '/edit', ['pass-reset-token' => 'x']);
    $form_state = $this->formState($account);
    picc_ext_user_form_first_login_redirect_submit($form, $form_state);
    $this->assertSame('/en/program/summer-sprint', $form_state->getRedirect()->toString());
    $this->assertContains('Your password is set. You can now finish registering.', array_map('strval', $this->container->get('messenger')->messagesByType('status')));
    $this->assertNull($data->get('picc_ext', $account->id(), 'return_to'));
    $this->assertSame(0, (int) $data->get('picc_ext', $account->id(), 'first_login_pending'));

    // Later saves don't redirect.
    $form_state = $this->formState($account);
    picc_ext_user_form_first_login_redirect_submit($form, $form_state);
    $this->assertNull($form_state->getRedirect());
  }

  /**
   * Without a program to return to, a new account goes to the program list.
   */
  public function testNoProgram(): void {
    $account = $this->createUser();
    $this->pushRequest('/en/user/register', ['destination' => 'https://example.com/']);
    $form = [];
    picc_ext_register_set_first_login_flag_submit($form, $this->formState($account));
    $this->assertNull($this->container->get('user.data')->get('picc_ext', $account->id(), 'return_to'));

    $this->pushRequest('/en/user/' . $account->id() . '/edit', ['pass-reset-token' => 'x']);
    $form_state = $this->formState($account);
    picc_ext_user_form_first_login_redirect_submit($form, $form_state);
    $this->assertStringEndsWith('/program', $form_state->getRedirect()->toString());
  }

  /**
   * A form state for the account's form.
   */
  protected function formState($account): FormState {
    $form_object = $this->container->get('entity_type.manager')->getFormObject('user', 'default');
    $form_object->setEntity($account);
    return (new FormState())->setFormObject($form_object);
  }

  /**
   * Makes a request with a query the current one.
   */
  protected function pushRequest(string $path, array $query): void {
    $request = Request::create($path, 'GET', $query);
    $request->setSession($this->container->get('session'));
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Sign-up asks for both names, explains the email, and allows autofill.
   */
  public function testRegisterFields(): void {
    $form = [
      'account' => ['mail' => ['#type' => 'email']],
      'field_name' => ['widget' => [0 => ['#type' => 'name']]],
    ];
    _picc_ext_register_form_fields($form);
    $this->assertSame("We'll send your password link and registration emails here.", (string) $form['account']['mail']['#description']);
    $this->assertSame('email', $form['account']['mail']['#attributes']['autocomplete']);
    $this->assertTrue($form['field_name']['widget'][0]['#required']);
    $this->assertContains('_picc_ext_register_name_after_build', $form['field_name']['widget'][0]['#after_build']);

    $element = _picc_ext_register_name_after_build(['given' => [], 'family' => []]);
    $this->assertSame('given-name', $element['given']['#attributes']['autocomplete']);
    $this->assertSame('family-name', $element['family']['#attributes']['autocomplete']);
    $this->assertTrue($element['given']['#required']);
    $this->assertTrue($element['family']['#required']);
  }

}
