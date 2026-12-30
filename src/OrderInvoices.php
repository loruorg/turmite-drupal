<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_price\RounderInterface;
use Drupal\Component\Datetime\TimeInterface;

/**
 * The Turmite invoices of an order, in the data of the order.
 */
final class OrderInvoices {

  private const KEY = 'commerce_turmite_invoices';

  /**
   * An invoice that closes sooner than this is not used again.
   */
  private const MINIMUM_SECONDS_LEFT = 300;

  public function __construct(
    private readonly RounderInterface $rounder,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Adds a new invoice. The caller saves the order.
   */
  public function add(OrderInterface $order, array $invoice, Price $price): void {
    $invoices = $order->getData(self::KEY, []);
    $invoices[$invoice['id']] = [
      'url' => $invoice['url'],
      'expires' => $invoice['expires'],
      'price' => $price->toArray(),
    ];
    $order->setData(self::KEY, $invoices);
  }

  /**
   * The checkout URL of the last invoice, if it is open and has this price.
   *
   * A customer who starts the payment step again gets the same invoice. Then
   * Turmite shows a payment that has funds, and the customer does not pay two
   * times.
   */
  public function openUrl(OrderInterface $order, Price $price): ?string {
    $invoice = $this->last($order);
    $is_open = $invoice && $invoice['expires'] - self::MINIMUM_SECONDS_LEFT > $this->time->getRequestTime();
    return $is_open && Price::fromArray($invoice['price'])->equals($price) ? $invoice['url'] : NULL;
  }

  /**
   * The checkout URL of the last invoice.
   */
  public function lastUrl(OrderInterface $order): ?string {
    return $this->last($order)['url'] ?? NULL;
  }

  /**
   * The price of an invoice, or NULL when the order does not have it.
   */
  public function price(OrderInterface $order, string $invoice_id): ?Price {
    $invoice = $order->getData(self::KEY, [])[$invoice_id] ?? NULL;
    return $invoice ? Price::fromArray($invoice['price']) : NULL;
  }

  /**
   * The amount of a price as Turmite gets it.
   */
  public function requestAmount(Price $price): string {
    return $this->rounder->round($price)->getNumber();
  }

  /**
   * The last invoice of an order.
   */
  private function last(OrderInterface $order): ?array {
    $invoices = $order->getData(self::KEY, []);
    return end($invoices) ?: NULL;
  }

}
