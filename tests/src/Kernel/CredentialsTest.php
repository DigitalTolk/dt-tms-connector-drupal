<?php

declare(strict_types=1);

namespace Drupal\Tests\tmgmt_digitaltolk\Kernel;

use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\tmgmt\Kernel\TMGMTKernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\key\Entity\Key;
use Drupal\tmgmt\Entity\Translator;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\tmgmt_digitaltolk\Connection;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
final class CredentialsTest extends TMGMTKernelTestBase {

  use UserCreationTrait;

  protected static $modules = ['file', 'tmgmt_file', 'tmgmt_digitaltolk'];

  private array $history = [];
  private MockHandler $responses;

  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('tmgmt_digitaltolk', []);
    $this->mockHttp();
  }

  protected function tearDown(): void {
    putenv('TMGMT_DIGITALTOLK_TOKEN');
    putenv('TMGMT_DIGITALTOLK_CONNECTION_KEY');
    unset($GLOBALS['config']['tmgmt.translator.digitaltolk']);
    parent::tearDown();
  }

  public function testSendsTheSecretsFromTheProviderForm(): void {
    $translator = $this->translator(['token' => 'form-token', 'connection_key' => 'form-key']);

    $this->ping($translator);

    $this->assertSecrets('form-token', 'form-key');
  }

  public function testSettingsPhpWinsOverTheProviderForm(): void {
    $this->setSetting('tmgmt_digitaltolk', ['token' => 'php-token', 'connection_key' => 'php-key']);
    $translator = $this->translator(['token' => 'form-token', 'connection_key' => 'form-key']);

    $this->ping($translator);

    $this->assertSecrets('php-token', 'php-key');
  }

  public function testTheEnvironmentWinsOverTheProviderForm(): void {
    putenv('TMGMT_DIGITALTOLK_TOKEN=env-token');
    putenv('TMGMT_DIGITALTOLK_CONNECTION_KEY=env-key');
    $translator = $this->translator(['token' => 'form-token', 'connection_key' => 'form-key']);

    $this->ping($translator);

    $this->assertSecrets('env-token', 'env-key');
  }

  public function testTheKeyModuleWinsOverTheProviderForm(): void {
    $this->enableKeys();
    $translator = $this->translator([
      'token' => 'form-token',
      'connection_key' => 'form-key',
      'token_key_id' => 'dt_token',
      'connection_key_key_id' => 'dt_connection_key',
    ]);

    $this->ping($translator);

    $this->assertSecrets('key-token', 'key-connection-key');
  }

  public function testUsesTheProviderFormWhenTheSelectedKeyIsGone(): void {
    $this->enableKeys();
    Key::load('dt_token')->delete();
    $translator = $this->translator([
      'token' => 'form-token',
      'connection_key' => 'form-key',
      'token_key_id' => 'dt_token',
    ]);

    $this->ping($translator);

    $this->assertSecrets('form-token', 'form-key');
  }

  public function testReportsWhereEachSecretComesFrom(): void {
    putenv('TMGMT_DIGITALTOLK_CONNECTION_KEY=env-key');
    $translator = $this->translator(['token' => 'form-token']);

    $this->assertSame(['token' => 'form', 'connection_key' => 'environment'], $this->connection()->sources($translator));

    $this->setSetting('tmgmt_digitaltolk', ['token' => 'php-token']);
    putenv('TMGMT_DIGITALTOLK_CONNECTION_KEY');
    $this->assertSame(['token' => 'settings', 'connection_key' => ''], $this->connection()->sources($translator));
    $this->assertFalse($this->connection()->hasCredentials($translator));
  }

  public function testTheFormKeepsTheStoredSecretWhenTheFieldIsEmpty(): void {
    $this->translator(['token' => 'old-token', 'connection_key' => 'old-key']);

    $state = $this->submit(['token' => '', 'connection_key' => 'new-key']);

    $this->assertSame([], $state->getErrors());
    $this->assertSame('old-token', $this->stored()->getSetting('token'));
    $this->assertSame('new-key', $this->stored()->getSetting('connection_key'));
  }

  public function testTheFormSavesThePollIntervalAsWholeMinutes(): void {
    $this->translator(['token' => 'old-token', 'connection_key' => 'old-key']);

    $this->submit(['poll_interval' => '30']);

    $this->assertSame(30, $this->stored()->getSetting('poll_interval'));
    $this->assertArrayHasKey('settings][poll_interval', $this->submit(['poll_interval' => '0'])->getErrors());
    $this->assertSame(30, $this->stored()->getSetting('poll_interval'));
  }

  public function testTheFormTurnsTheCallbackOff(): void {
    $this->translator(['token' => 'old-token', 'connection_key' => 'old-key']);
    $this->responses->append(self::pingResponse());
    $this->assertStringContainsString('/tmgmt-digitaltolk/callback', $this->html($this->form($this->stored())));

    $this->submit(['callback' => NULL]);

    $this->assertFalse($this->stored()->getSetting('callback'));
    $this->submit(['callback' => 1]);
    $this->assertTrue($this->stored()->getSetting('callback'));
  }

  public function testTheFormTurnsHidingNewTranslationsOff(): void {
    $this->translator(['token' => 'old-token', 'connection_key' => 'old-key']);
    $this->assertTrue($this->stored()->getSetting('hide_new_translations'));

    $this->submit(['hide_new_translations' => NULL]);

    $this->assertFalse($this->stored()->getSetting('hide_new_translations'));
    $this->assertSame('review', $this->stored()->getSetting('import_mode'));
  }

  public function testTheFormRefusesDraftModeWithoutContentModeration(): void {
    $this->translator(['token' => 'old-token', 'connection_key' => 'old-key']);

    $state = $this->submit(['import_mode' => 'draft']);

    $this->assertArrayHasKey('settings][import_mode', $state->getErrors());
    $this->assertSame('review', $this->stored()->getSetting('import_mode'));
  }

  public function testTheFormRemovesTheStoredSecrets(): void {
    $this->translator(['token' => 'old-token', 'connection_key' => 'old-key']);

    $this->submit(['token' => '', 'connection_key' => '', 'clear_secrets' => 1]);

    $this->assertSame('', $this->stored()->getSetting('token'));
    $this->assertSame('', $this->stored()->getSetting('connection_key'));
    $this->assertEqualsCanonicalizing(
      [
        'adapter_url',
        'tenant',
        'storage_hosts',
        'poll_interval',
        'callback',
        'import_mode',
        'hide_new_translations',
        'token',
        'connection_key',
      ],
      array_keys($this->stored()->getSettings()),
    );
  }

  public function testTheFormNeverShowsTheStoredSecrets(): void {
    $this->translator(['token' => 'old-token', 'connection_key' => 'old-key', 'adapter_url' => '']);

    $html = $this->html($this->form($this->stored()));

    $this->assertStringContainsString('name="settings[token]"', $html);
    $this->assertStringNotContainsString('old-token', $html);
    $this->assertStringNotContainsString('old-key', $html);
    $this->assertStringContainsString('configuration export', $html);
  }

  public function testTheFormShowsWhereEachSecretComesFrom(): void {
    putenv('TMGMT_DIGITALTOLK_CONNECTION_KEY=env-key');
    $this->translator(['token' => 'form-token', 'adapter_url' => '']);

    $html = $this->html($this->form($this->stored()));

    $this->assertStringContainsString('Token: saved in this form', $html);
    $this->assertStringContainsString('Connection key: from the environment variable TMGMT_DIGITALTOLK_CONNECTION_KEY', $html);
  }

  public function testTheFormOffersTheKeysWhenTheKeyModuleIsOn(): void {
    $this->assertArrayNotHasKey('token_key_id', $this->form($this->translator())['plugin_wrapper']['settings']);

    $this->enableKeys();
    $settings = $this->form($this->translator())['plugin_wrapper']['settings'];

    $this->assertSame('key_select', $settings['token_key_id']['#type']);
    $this->assertSame('key_select', $settings['connection_key_key_id']['#type']);
  }

  public function testChangingTheAdapterUrlNeedsTheSavedSecretsAgain(): void {
    $this->translator(['token' => 'old-token', 'connection_key' => 'old-key']);

    $state = $this->submit(['adapter_url' => 'https://elsewhere.example/', 'token' => '', 'connection_key' => '']);

    $this->assertArrayHasKey('settings][token', $state->getErrors());
    $this->assertArrayHasKey('settings][connection_key', $state->getErrors());
    $this->assertSame('https://gw.example/api/', $this->stored()->getSetting('adapter_url'));

    $state = $this->submit([
      'adapter_url' => 'https://elsewhere.example/',
      'token' => 'new-token',
      'connection_key' => 'new-key',
    ]);

    $this->assertSame([], $state->getErrors());
    $this->assertSame('new-token', $this->stored()->getSetting('token'));
  }

  public function testSecretsFromSettingsPhpKeepTheAdapterUrl(): void {
    $this->setSetting('tmgmt_digitaltolk', ['token' => 'php-token', 'connection_key' => 'php-key']);
    $this->translator();

    $state = $this->submit(['adapter_url' => 'https://elsewhere.example/']);

    $this->assertArrayHasKey('settings][adapter_url', $state->getErrors());
    $this->assertSame('https://gw.example/api/', $this->stored()->getSetting('adapter_url'));
  }

  public function testSecretsFromTheEnvironmentKeepTheAdapterUrl(): void {
    putenv('TMGMT_DIGITALTOLK_TOKEN=env-token');
    putenv('TMGMT_DIGITALTOLK_CONNECTION_KEY=env-key');
    $this->translator();

    $state = $this->submit(['adapter_url' => 'https://elsewhere.example/']);

    $this->assertArrayHasKey('settings][adapter_url', $state->getErrors());
    $this->assertSame('https://gw.example/api/', $this->stored()->getSetting('adapter_url'));
  }

  public function testSecretsFromTheEnvironmentAllowTheFirstAdapterUrl(): void {
    putenv('TMGMT_DIGITALTOLK_TOKEN=env-token');
    putenv('TMGMT_DIGITALTOLK_CONNECTION_KEY=env-key');
    $this->translator(['adapter_url' => '']);

    $state = $this->submit(['adapter_url' => 'https://gw.example/api/']);

    $this->assertSame([], $state->getErrors());
    $this->assertSame('https://gw.example/api/', $this->stored()->getSetting('adapter_url'));
  }

  public function testSecretsFromSettingsPhpAllowTheFirstAdapterUrl(): void {
    $this->setSetting('tmgmt_digitaltolk', ['token' => 'php-token', 'connection_key' => 'php-key']);
    $this->translator(['adapter_url' => '']);

    $state = $this->submit(['adapter_url' => 'https://gw.example/api/']);

    $this->assertSame([], $state->getErrors());
    $this->assertSame('https://gw.example/api/', $this->stored()->getSetting('adapter_url'));
  }

  public function testOnlyKeyAdministratorsSeeTheKeyFields(): void {
    $this->enableKeys();
    $this->createUser();
    $this->setUpCurrentUser([], ['administer tmgmt']);

    $this->assertFalse($this->form($this->translator())['plugin_wrapper']['settings']['token_key_id']['#access']);

    $this->setUpCurrentUser([], ['administer tmgmt', 'administer keys']);

    $this->assertTrue($this->form($this->translator())['plugin_wrapper']['settings']['token_key_id']['#access']);
  }

  public function testUsersWithoutTheKeyPermissionCannotSelectKeys(): void {
    $this->enableKeys();
    $this->createUser();
    $this->setUpCurrentUser([], ['administer tmgmt']);
    $this->translator(['token' => 'form-token', 'connection_key' => 'form-key']);

    $this->submit(['token_key_id' => 'dt_token', 'connection_key_key_id' => 'dt_connection_key']);

    $this->assertSame('', (string) $this->stored()->getSetting('token_key_id'));
  }

  public function testUsersWithoutTheKeyPermissionCannotMoveSelectedKeysToAnotherAdapter(): void {
    $this->enableKeys();
    $this->createUser();
    $this->setUpCurrentUser([], ['administer tmgmt']);
    $this->translator(['token_key_id' => 'dt_token', 'connection_key_key_id' => 'dt_connection_key']);

    $state = $this->submit(['adapter_url' => 'https://elsewhere.example/']);

    $this->assertArrayHasKey('settings][adapter_url', $state->getErrors());
    $this->assertSame('https://gw.example/api/', $this->stored()->getSetting('adapter_url'));
  }

  public function testCopiesStartWithoutTheSecretsSavedInTheForm(): void {
    $clone = $this->translator(['token' => 'old-token', 'adapter_url' => ''])->createDuplicate();

    $form = $this->form($clone);
    $settings = $form['plugin_wrapper']['settings'];

    $this->assertStringNotContainsString('A value is saved', (string) $settings['token']['#description']);
    $this->assertFalse($settings['clear_secrets']['#access']);
    $this->assertStringContainsString('Token: missing', $this->html($form));
  }

  public function testTheConnectionCheckUsesTheSettingsPhpOverrides(): void {
    $GLOBALS['config']['tmgmt.translator.digitaltolk']['settings']['tenant'] = '0f8fad5b-d9cb-469f-a165-70867728950e';
    $this->translator(['token' => 'form-token', 'connection_key' => 'form-key']);
    $this->container->get('config.factory')->reset('tmgmt.translator.digitaltolk');
    $this->container->get('entity_type.manager')->getStorage('tmgmt_translator')->resetCache();
    $storage = $this->container->get('entity_type.manager')->getStorage('tmgmt_translator');
    assert($storage instanceof ConfigEntityStorageInterface);
    $overrideFree = $storage->loadOverrideFree('digitaltolk');
    assert($overrideFree instanceof TranslatorInterface);
    $this->responses->append(self::pingResponse(), self::pingResponse());

    $html = $this->html($this->form($overrideFree));

    $this->assertStringContainsString('Connected to acme-drupal', $html);
    $this->assertSame('0f8fad5b-d9cb-469f-a165-70867728950e', $this->history[0]['request']->getHeaderLine('X-Tenant'));
  }

  private function translator(array $settings = []): TranslatorInterface {
    $existing = Translator::load('digitaltolk');
    if ($existing) {
      $existing->delete();
    }
    $translator = Translator::create([
      'name' => 'digitaltolk',
      'label' => 'DigitalTolk',
      'plugin' => 'digitaltolk',
      'remote_languages_mappings' => [],
      'settings' => $settings + ['adapter_url' => 'https://gw.example/api/', 'tenant' => '', 'storage_hosts' => []],
    ]);
    $translator->save();
    return $translator;
  }

  private function stored(): TranslatorInterface {
    $translator = $this->container->get('entity_type.manager')->getStorage('tmgmt_translator')->loadUnchanged('digitaltolk');
    assert($translator instanceof TranslatorInterface);
    return $translator;
  }

  private function form(TranslatorInterface $translator): array {
    return $this->container->get('form_builder')->getForm($this->formObject($translator));
  }

  private function html(array $form): string {
    return (string) $this->container->get('renderer')->renderInIsolation($form);
  }

  private function submit(array $settings): FormStateInterface {
    $state = (new FormState())->setValues([
      'label' => 'DigitalTolk',
      'plugin' => 'digitaltolk',
      'settings' => $settings + [
        'adapter_url' => 'https://gw.example/api/',
        'tenant' => '',
        'storage_hosts' => '',
        'token' => '',
        'connection_key' => '',
      ],
      'op' => 'Save',
    ]);
    $this->responses->append(self::pingResponse(), self::pingResponse());
    $this->container->get('form_builder')->submitForm($this->formObject($this->stored()), $state);
    return $state;
  }

  private function formObject(TranslatorInterface $translator): object {
    return $this->container->get('entity_type.manager')->getFormObject('tmgmt_translator', 'edit')->setEntity($translator);
  }

  private function enableKeys(): void {
    $this->enableModules(['key']);
    $this->mockHttp();
    foreach (['dt_token' => 'key-token', 'dt_connection_key' => 'key-connection-key'] as $id => $value) {
      Key::create([
        'id' => $id,
        'label' => $id,
        'key_type' => 'authentication',
        'key_provider' => 'config',
        'key_provider_settings' => ['key_value' => $value],
        'key_input' => 'text_field',
      ])->save();
    }
  }

  private function mockHttp(): void {
    $this->responses = new MockHandler();
    $stack = HandlerStack::create($this->responses);
    $stack->push(Middleware::history($this->history));
    $client = new Client(['handler' => $stack, 'http_errors' => FALSE]);
    $this->container->set('tmgmt_digitaltolk.http_client', $client);
    $this->container->set('tmgmt_digitaltolk.ping_http_client', $client);
  }

  private function ping(TranslatorInterface $translator): void {
    $this->responses->append(self::pingResponse());
    $this->connection()->ping($translator, TRUE);
  }

  private function assertSecrets(string $token, string $connectionKey): void {
    $request = $this->history[0]['request'];
    $this->assertSame('Bearer ' . $token, $request->getHeaderLine('Authorization'));
    $this->assertSame($connectionKey, $request->getHeaderLine('X-Connection-Key'));
  }

  private function connection(): Connection {
    return $this->container->get('tmgmt_digitaltolk.connection');
  }

  private static function pingResponse(): Response {
    $body = json_encode([
      'status' => 'success',
      'data' => [
        'connection' => 'acme-drupal',
        'source_language' => 'en',
        'target_languages' => ['de', 'fr'],
      ],
    ]);
    return new Response(200, ['Content-Type' => 'application/json'], $body);
  }

}
