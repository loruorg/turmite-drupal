<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Writes notes to the activity of an order, when Commerce Log is on.
 */
final class OrderLog {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Notes a new invoice.
   */
  public function invoiceCreated(OrderInterface $order, string $invoice_id): void {
    $this->note($order, 'turmite_invoice', ['invoice_id' => $invoice_id]);
  }

  /**
   * Notes a new status of a payment.
   */
  public function paymentChanged(OrderInterface $order, Ipn $ipn): void {
    $this->note($order, 'turmite_payment', [
      'payment_id' => $ipn->paymentId,
      'status' => $ipn->status,
      'received' => $ipn->actuallyPaid,
      'due' => $ipn->payAmount,
      'currency' => $ipn->payCurrency,
      'network' => $ipn->network,
    ]);
  }

  /**
   * Notes a payment that does not agree with the order.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param \Drupal\commerce_turmite\Ipn $ipn
   *   The payment.
   * @param string[] $fields
   *   The names of the fields that differ.
   */
  public function paymentNeedsReview(OrderInterface $order, Ipn $ipn, array $fields): void {
    $fields = implode(', ', $fields);
    $this->logger->warning('Turmite payment @payment (@status) does not agree with order @order: @fields. Examine it in the Turmite dashboard.', [
      '@payment' => $ipn->paymentId,
      '@status' => $ipn->status,
      '@order' => $order->id(),
      '@fields' => $fields,
    ]);
    $this->note($order, 'turmite_review', [
      'payment_id' => $ipn->paymentId,
      'status' => $ipn->status,
      'fields' => $fields,
    ]);
  }

  /**
   * Saves a note.
   */
  private function note(OrderInterface $order, string $template, array $parameters): void {
    if ($this->entityTypeManager->hasDefinition('commerce_log')) {
      /** @var \Drupal\commerce_log\LogStorageInterface $storage */
      $storage = $this->entityTypeManager->getStorage('commerce_log');
      $storage->generate($order, $template, $parameters)->save();
    }
  }

}
