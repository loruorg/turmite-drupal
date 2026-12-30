<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\PaymentOrderUpdaterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Saves the payments of a Turmite project as payments of an order.
 *
 * Each Turmite payment has its own Commerce payment, so an older payment of the
 * same order cannot undo a paid order.
 */
final class PaymentRecorder {

  /**
   * The states of a payment that has counted for the order.
   */
  private const PAID_STATES = ['completed', 'partially_refunded', 'refunded'];

  /**
   * The states for the Turmite statuses of a payment that is not finished.
   */
  private const OPEN_STATES = [
    'confirming' => 'pending',
    'confirmed' => 'pending',
    'partially_paid' => 'partially_paid',
    'expired' => 'expired',
    'failed' => 'expired',
  ];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly PaymentOrderUpdaterInterface $paymentOrderUpdater,
    private readonly OrderInvoices $invoices,
    private readonly OrderLog $log,
  ) {}

  /**
   * Saves one IPN.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order. The caller holds its update lock.
   * @param \Drupal\commerce_payment\Entity\PaymentGatewayInterface $gateway
   *   The payment gateway.
   * @param \Drupal\commerce_turmite\Ipn $ipn
   *   The payment.
   */
  public function record(OrderInterface $order, PaymentGatewayInterface $gateway, Ipn $ipn): void {
    $payment = $this->load($order, $gateway, $ipn);
    $state = $payment?->getState()->getId();
    if (in_array($state, self::PAID_STATES, TRUE)) {
      if ($ipn->status === 'refunded' && $state !== 'refunded') {
        $payment->setRefundedAmount($payment->getAmount());
        $this->save($order, $payment, 'refunded', $ipn);
      }
      // A repeated IPN also repairs an order that could not be saved before.
      $this->countPayments($order, $gateway);
      return;
    }
    if ($payment?->getRemoteState() === $ipn->status && $ipn->status !== 'partially_paid') {
      return;
    }
    // IPNs can arrive in the wrong order.
    if ($payment && $ipn->status !== 'finished' && $ipn->updatedAt < (string) $payment->get('turmite_updated_at')->value) {
      return;
    }

    $differences = $this->differences($order, $ipn);
    if ($differences) {
      $this->holdForReview($order, $gateway, $payment, $ipn, $differences);
    }
    elseif ($ipn->status === 'finished') {
      $this->save($order, $payment ?? $this->create($order, $gateway, $ipn), 'completed', $ipn);
      $this->countPayments($order, $gateway);
    }
    elseif ($ipn->status === 'refunded') {
      // The payment never counted for the order. This state also keeps a late
      // "finished" out.
      $this->save($order, $payment ?? $this->create($order, $gateway, $ipn), 'refunded', $ipn);
    }
    elseif (isset(self::OPEN_STATES[$ipn->status]) && ($payment || !$this->endedWithoutFunds($ipn))) {
      $this->save($order, $payment ?? $this->create($order, $gateway, $ipn), self::OPEN_STATES[$ipn->status], $ipn);
    }
  }

  /**
   * The names of the fields of a payment that do not agree with the order.
   *
   * @return string[]
   *   The names. Empty when the payment is for this order at its present price.
   */
  private function differences(OrderInterface $order, Ipn $ipn): array {
    $price = $this->invoices->price($order, $ipn->invoiceId);
    if (!$price) {
      return ['invoice_id'];
    }
    $differences = [];
    $balance = $order->getBalance();
    $is_same_amount = is_numeric($ipn->priceAmount)
      && (float) $ipn->priceAmount === (float) $this->invoices->requestAmount($price);
    if (!$is_same_amount || !$balance || !$balance->equals($price)) {
      $differences[] = 'price_amount';
    }
    if ($ipn->priceCurrency !== $price->getCurrencyCode()) {
      $differences[] = 'price_currency';
    }
    return $differences;
  }

  /**
   * Loads the payment of the order for a Turmite payment.
   */
  private function load(OrderInterface $order, PaymentGatewayInterface $gateway, Ipn $ipn): ?PaymentInterface {
    $payments = $this->entityTypeManager->getStorage('commerce_payment')->loadByProperties([
      'order_id' => $order->id(),
      'payment_gateway' => $gateway->id(),
      'remote_id' => $ipn->paymentId,
    ]);
    return reset($payments) ?: NULL;
  }

  /**
   * Makes a payment for the price of the invoice.
   */
  private function create(OrderInterface $order, PaymentGatewayInterface $gateway, Ipn $ipn): PaymentInterface {
    $payment = $this->entityTypeManager->getStorage('commerce_payment')->create([
      'type' => $gateway->getPlugin()->getPaymentType()->getPluginId(),
      'state' => 'new',
      'amount' => $this->invoices->price($order, $ipn->invoiceId),
      'payment_gateway' => $gateway->id(),
      'order_id' => $order->id(),
      'remote_id' => $ipn->paymentId,
    ]);
    assert($payment instanceof PaymentInterface);
    return $payment;
  }

  /**
   * Saves a payment with a new state.
   */
  private function save(OrderInterface $order, PaymentInterface $payment, string $state, Ipn $ipn): void {
    $payment->setState($state)
      ->setRemoteState($ipn->status)
      ->set('turmite_updated_at', $ipn->updatedAt)
      ->save();
    $this->log->paymentChanged($order, $ipn);
  }

  /**
   * Updates the paid total of the order. Commerce then places a paid order.
   */
  private function countPayments(OrderInterface $order, PaymentGatewayInterface $gateway): void {
    if ($order->getState()->getId() === 'draft') {
      // Commerce places a paid order only when its gateway is an off-site one.
      // The customer can have selected another one after this invoice.
      $order->set('payment_gateway', $gateway->id());
    }
    // An error in this step must give Turmite a 500, so do not wait until the
    // end of the request.
    $this->paymentOrderUpdater->updateOrder($order, TRUE);
  }

  /**
   * Keeps a payment that does not agree with the order for the merchant.
   */
  private function holdForReview(OrderInterface $order, PaymentGatewayInterface $gateway, ?PaymentInterface $payment, Ipn $ipn, array $differences): void {
    if ($ipn->status === 'waiting' || $this->endedWithoutFunds($ipn)) {
      return;
    }
    // Without an invoice of this order, the price of the payment is unknown.
    if ($payment || $this->invoices->price($order, $ipn->invoiceId)) {
      $payment ??= $this->create($order, $gateway, $ipn);
      $payment->setState('review')
        ->setRemoteState($ipn->status)
        ->set('turmite_updated_at', $ipn->updatedAt)
        ->save();
    }
    $this->log->paymentNeedsReview($order, $ipn, $differences);
  }

  /**
   * Tells if a payment is over and needs no payment entity.
   */
  private function endedWithoutFunds(Ipn $ipn): bool {
    return in_array($ipn->status, ['expired', 'failed'], TRUE);
  }

}
