<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_turmite\Kernel;

use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_turmite\OrderInvoices;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;

/**
 * A draft order with a Turmite invoice.
 */
abstract class TurmiteKernelTestBase extends OrderKernelTestBase {

  protected const SECRET = 'ipn-secret-for-tests';

  protected const INVOICE_ID = '4522625843';

  /**
   * A payment ID of more than 32 bits, as in production.
   */
  protected const PAYMENT_ID = 5077125051;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'commerce_cart',
    'commerce_checkout',
    'commerce_log',
    'commerce_payment',
    'commerce_payment_example',
    'commerce_turmite',
  ];

  /**
   * The payment gateway.
   */
  protected PaymentGatewayInterface $gateway;

  /**
   * The order.
   */
  protected OrderInterface $order;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('commerce_payment');
    $this->installEntitySchema('commerce_log');
    $payment_type = $this->container->get('entity_type.manager')->getDefinition('commerce_payment');
    $this->container->get('entity.bundle_plugin_installer')->installBundles($payment_type, ['commerce_turmite']);
    $this->installConfig(['commerce_checkout', 'commerce_payment', 'commerce_log']);

    $this->gateway = PaymentGateway::create([
      'id' => 'turmite',
      'label' => 'Turmite',
      'plugin' => 'turmite',
      'configuration' => [
        'site_url' => 'https://pay.example.com/shop',
        'api_key' => 'tm_test',
        'ipn_secret' => self::SECRET,
      ],
    ]);
    $this->gateway->save();
    $this->order = $this->createOrder();
  }

  /**
   * Creates a draft order of 10.50 USD with an invoice.
   */
  protected function createOrder(string $invoice_id = self::INVOICE_ID): OrderInterface {
    $item = OrderItem::create([
      'type' => 'test',
      'quantity' => 1,
      'unit_price' => new Price('10.50', 'USD'),
    ]);
    $item->save();
    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->store,
      'order_items' => [$item],
      'state' => 'draft',
      'mail' => 'customer@example.com',
      'payment_gateway' => $this->gateway->id(),
    ]);
    $this->container->get(OrderInvoices::class)->add($order, [
      'id' => $invoice_id,
      'url' => "https://pay.example.com/shop/i/$invoice_id",
      'expires' => time() + 86400,
    ], new Price('10.50', 'USD'));
    $order->save();
    return $order;
  }

  /**
   * Loads the order from the database.
   */
  protected function loadOrder(): OrderInterface {
    $order = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadUnchanged($this->order->id());
    $this->assertInstanceOf(OrderInterface::class, $order);
    return $order;
  }

  /**
   * Loads the payments of the order, with the remote ID as key.
   *
   * @return \Drupal\commerce_payment\Entity\PaymentInterface[]
   *   The payments.
   */
  protected function loadPayments(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_payment');
    $storage->resetCache();
    $payments = [];
    foreach ($storage->loadByProperties(['order_id' => $this->order->id()]) as $payment) {
      assert($payment instanceof PaymentInterface);
      $payments[$payment->getRemoteId()] = $payment;
    }
    return $payments;
  }

  /**
   * The templates of the notes on the order.
   *
   * @return string[]
   *   The template IDs.
   */
  protected function noteTemplates(): array {
    $logs = $this->container->get('entity_type.manager')->getStorage('commerce_log')->loadMultipleByEntity($this->order);
    $templates = array_map(static fn ($log): string => $log->getTemplateId(), array_values($logs));
    return array_values(array_filter($templates, static fn (string $id): bool => str_starts_with($id, 'turmite_')));
  }

}
