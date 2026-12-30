<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite\PluginForm;

use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\PluginForm\PaymentOffsiteForm;
use Drupal\commerce_turmite\InvoiceClient;
use Drupal\commerce_turmite\OrderInvoices;
use Drupal\commerce_turmite\OrderLog;
use Drupal\commerce_turmite\Plugin\Commerce\PaymentGateway\Turmite;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates the Turmite invoice and sends the customer to it.
 */
final class TurmiteOffsiteForm extends PaymentOffsiteForm implements ContainerInjectionInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly InvoiceClient $client,
    private readonly OrderInvoices $invoices,
    private readonly OrderLog $log,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(InvoiceClient::class),
      $container->get(OrderInvoices::class),
      $container->get(OrderLog::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);
    $payment = $this->entity;
    assert($payment instanceof PaymentInterface);
    $url = $this->invoices->openUrl($payment->getOrder(), $payment->getAmount())
      ?? $this->createInvoice($payment, $form['#return_url'], $form['#cancel_url']);
    return $this->buildRedirectForm($form, $form_state, $url, []);
  }

  /**
   * Creates an invoice, saves it on the order and returns its URL.
   */
  private function createInvoice(PaymentInterface $payment, string $return_url, string $cancel_url): string {
    $gateway = $payment->getPaymentGateway()->getPlugin();
    assert($gateway instanceof Turmite);
    $configuration = $gateway->getConfiguration();
    $order = $payment->getOrder();
    $price = $payment->getAmount();

    $invoice = $this->client->create($configuration['site_url'], $configuration['api_key'], [
      'price_amount' => $this->invoices->requestAmount($price),
      'price_currency' => strtolower($price->getCurrencyCode()),
      'order_id' => (string) $order->id(),
      'order_description' => (string) $this->t('Order #@number', ['@number' => $order->getOrderNumber() ?: $order->id()]),
      'ipn_callback_url' => $gateway->getNotifyUrl()->toString(),
      'success_url' => $return_url,
      'cancel_url' => $cancel_url,
    ]);
    $this->invoices->add($order, $invoice, $price);
    $order->save();
    $this->log->invoiceCreated($order, $invoice['id']);
    return $invoice['url'];
  }

}
