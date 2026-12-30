<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite\Plugin\Commerce\PaymentGateway;

use Drupal\commerce\Response\NeedsRedirectException;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\OrderStorageInterface;
use Drupal\commerce_payment\Attribute\CommercePaymentGateway;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayBase;
use Drupal\commerce_turmite\InvoiceClient;
use Drupal\commerce_turmite\Ipn;
use Drupal\commerce_turmite\PaymentRecorder;
use Drupal\commerce_turmite\PluginForm\TurmiteOffsiteForm;
use Drupal\commerce_turmite\Signature;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Sends the customer to the checkout of a Turmite server.
 */
#[CommercePaymentGateway(
  id: 'turmite',
  label: new TranslatableMarkup('Turmite (crypto payments)'),
  display_label: new TranslatableMarkup('Crypto'),
  modes: ['live' => new TranslatableMarkup('Live')],
  forms: ['offsite-payment' => TurmiteOffsiteForm::class],
  payment_type: 'commerce_turmite',
  requires_billing_information: FALSE,
)]
class Turmite extends OffsitePaymentGatewayBase {

  /**
   * The settings that the gateway cannot work without.
   */
  private const REQUIRED_SETTINGS = ['site_url', 'api_key', 'ipn_secret'];

  /**
   * How many times an IPN waits for the lock of its order.
   */
  private const LOCK_TRIES = 10;

  /**
   * Saves the payments of an order.
   */
  protected PaymentRecorder $paymentRecorder;

  /**
   * The log of the module.
   */
  protected LoggerInterface $logger;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->paymentRecorder = $container->get(PaymentRecorder::class);
    $instance->logger = $container->get('logger.channel.commerce_turmite');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'description' => (string) $this->t('Pay with cryptocurrency. The next page shows the amount and the address.'),
      'site_url' => '',
      'api_key' => '',
      'ipn_secret' => '',
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);
    $form['description'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Description'),
      '#description' => $this->t('The text below the payment method during checkout.'),
      '#default_value' => $this->configuration['description'],
      '#maxlength' => 255,
    ];
    $form['site_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Turmite URL'),
      '#description' => $this->t('The site URL of your Turmite server. It can have a path.'),
      '#default_value' => $this->configuration['site_url'],
      '#placeholder' => 'https://pay.example.com',
      '#required' => TRUE,
    ];
    $form['api_key'] = $this->secretElement('api_key', $this->t('API key'), $this->t('An API key of the Turmite project. It starts with tm_.'));
    $form['ipn_secret'] = $this->secretElement('ipn_secret', $this->t('IPN secret'), $this->t('The IPN secret of the same project. It proves that a payment update comes from your server.'));
    return $form;
  }

  /**
   * Builds a password field that does not show the saved value.
   */
  private function secretElement(string $setting, TranslatableMarkup $title, TranslatableMarkup $description): array {
    $is_saved = $this->configuration[$setting] !== '';
    return [
      '#type' => 'password',
      '#title' => $title,
      '#description' => $is_saved ? $this->t('A value is saved. Type a new one to replace it.') : $description,
      '#required' => !$is_saved,
      '#maxlength' => 255,
      '#attributes' => ['autocomplete' => 'new-password'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state) {
    parent::validateConfigurationForm($form, $form_state);
    $site_url = (string) $form_state->getValue([...$form['#parents'], 'site_url']);
    if ($site_url !== '' && !InvoiceClient::isWebUrl($site_url)) {
      $form_state->setError($form['site_url'], $this->t('The Turmite URL must start with https:// or http://.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    $saved = $this->configuration;
    parent::submitConfigurationForm($form, $form_state);
    if (!$form_state->getErrors()) {
      $values = $form_state->getValue($form['#parents']);
      $this->configuration['description'] = trim($values['description']);
      $this->configuration['site_url'] = rtrim(trim($values['site_url']), '/');
      foreach (['api_key', 'ipn_secret'] as $setting) {
        $this->configuration[$setting] = trim($values[$setting]) ?: $saved[$setting];
      }
    }
  }

  /**
   * Tells if all settings that the gateway needs are there.
   */
  public function isConfigured(): bool {
    foreach (self::REQUIRED_SETTINGS as $setting) {
      if ((string) $this->configuration[$setting] === '') {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function onReturn(OrderInterface $order, Request $request) {
    // Commerce places the order when this method returns. Only an IPN pays an
    // order, so an order without one waits on a page that says so.
    if (!$order->isPaid()) {
      throw new NeedsRedirectException(Url::fromRoute('commerce_turmite.unconfirmed', [
        'commerce_order' => $order->id(),
      ], ['absolute' => TRUE])->toString());
    }
  }

  /**
   * {@inheritdoc}
   */
  public function onNotify(Request $request) {
    $body = (string) $request->getContent();
    $is_valid = Signature::isValid(
      $body,
      (string) $request->headers->get('x-turmite-timestamp'),
      (string) $request->headers->get('x-turmite-signature'),
      (string) $this->configuration['ipn_secret'],
      $this->time->getCurrentTime(),
    );
    if (!$is_valid) {
      $this->logger->warning('Refused a Turmite IPN: the signature is missing or wrong.');
      return $this->answer(401, 'The signature is missing or wrong.');
    }

    try {
      $ipn = Ipn::fromBody($body);
    }
    catch (\JsonException) {
      return $this->answer(400, 'The body is not a JSON object.');
    }
    if (!$ipn) {
      return $this->answer(200);
    }

    $order_storage = $this->entityTypeManager->getStorage('commerce_order');
    assert($order_storage instanceof OrderStorageInterface);
    $order_id = ctype_digit($ipn->orderId) ? (int) $ipn->orderId : 0;
    try {
      $order = $this->loadForUpdate($order_storage, $order_id);
      if (!$order) {
        $this->logger->warning('Turmite payment @payment has no order here.', ['@payment' => $ipn->paymentId]);
        return $this->answer(404, 'The order was not found.');
      }
      $this->paymentRecorder->record($order, $this->parentEntity, $ipn);
    }
    finally {
      $order_storage->releaseLock($order_id);
    }
    return $this->answer(200);
  }

  /**
   * Loads an order and locks it, also when other IPNs of it arrive now.
   *
   * When a lock becomes free, only one of the waiting requests gets it, and
   * Commerce throws an exception in the others.
   */
  private function loadForUpdate(OrderStorageInterface $order_storage, int $order_id): ?OrderInterface {
    for ($try = 1; TRUE; $try++) {
      try {
        return $order_storage->loadForUpdate($order_id);
      }
      catch (EntityStorageException $e) {
        if ($try === self::LOCK_TRIES) {
          throw $e;
        }
      }
    }
  }

  /**
   * Builds the answer to an IPN. Turmite sends it again after an error.
   */
  private function answer(int $status, string $error = ''): JsonResponse {
    return new JsonResponse($error === '' ? ['ok' => TRUE] : ['ok' => FALSE, 'error' => $error], $status);
  }

}
