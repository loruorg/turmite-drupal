<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_turmite\Kernel;

use Drupal\commerce_price\Price;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests what an IPN changes.
 *
 * @group commerce_turmite
 */
#[Group('commerce_turmite')]
#[RunTestsInSeparateProcesses]
final class NotificationTest extends TurmiteKernelTestBase {

  /**
   * Tests a payment from the first deposit to the end.
   */
  public function testPaidOrder(): void {
    $this->assertSame(200, $this->send('waiting'));
    $this->assertSame([], $this->loadPayments());

    $this->assertSame(200, $this->send('confirming'));
    $payment = $this->loadPayments()[self::PAYMENT_ID];
    $this->assertSame('pending', $payment->getState()->getId());
    $this->assertSame('confirming', $payment->getRemoteState());
    $this->assertSame('draft', $this->loadOrder()->getState()->getId());
    $this->assertFalse($this->loadOrder()->isPaid());

    $this->assertSame(200, $this->send('confirmed'));
    // Two deliveries of the same IPN.
    $this->assertSame(200, $this->send('finished'));
    $this->assertSame(200, $this->send('finished'));
    $payments = $this->loadPayments();
    $this->assertCount(1, $payments);
    $this->assertSame('completed', $payments[self::PAYMENT_ID]->getState()->getId());
    $order = $this->loadOrder();
    $this->assertTrue($order->isPaid());
    $this->assertSame('completed', $order->getState()->getId());
    $this->assertEquals(new Price('10.50', 'USD'), $order->getTotalPaid());
    $this->assertSame(['turmite_payment', 'turmite_payment', 'turmite_payment'], $this->noteTemplates());
  }

  /**
   * Tests that a repeated IPN repairs an order that was not saved.
   */
  public function testRepeatAfterError(): void {
    $this->send('finished');
    // The payment is saved, but nothing on the order is.
    $order = $this->loadOrder();
    $order->setTotalPaid(new Price('0', 'USD'));
    $order->unsetData('paid_event_dispatched');
    $order->set('state', 'draft')->save();
    $this->assertSame(200, $this->send('finished'));
    $this->assertTrue($this->loadOrder()->isPaid());
    $this->assertSame('completed', $this->loadOrder()->getState()->getId());
    $this->assertCount(1, $this->loadPayments());
  }

  /**
   * Tests that a late delivery does not undo a paid order.
   */
  public function testLateDeliveries(): void {
    $this->send('finished');
    foreach (['waiting', 'confirming', 'partially_paid', 'expired', 'failed'] as $status) {
      $this->assertSame(200, $this->send($status));
      $this->assertSame('completed', $this->loadPayments()[self::PAYMENT_ID]->getState()->getId());
    }
    // Another payment of the same order that ends without funds.
    $this->assertSame(200, $this->send('expired', ['payment_id' => self::PAYMENT_ID - 1]));
    $this->assertCount(1, $this->loadPayments());
    $this->assertTrue($this->loadOrder()->isPaid());
  }

  /**
   * Tests that an earlier status does not replace a newer one.
   */
  public function testWrongOrder(): void {
    $this->send('partially_paid', ['updated_at' => '2026-10-23T12:14:03.512Z']);
    $this->send('confirming', ['updated_at' => '2026-10-23T12:13:59.001Z']);
    $this->assertSame('partially_paid', $this->loadPayments()[self::PAYMENT_ID]->getState()->getId());
    $this->send('confirming', ['updated_at' => '2026-10-23T12:20:00.000Z']);
    $this->assertSame('pending', $this->loadPayments()[self::PAYMENT_ID]->getState()->getId());
    $this->send('finished', ['updated_at' => '2026-10-23T12:19:00.000Z']);
    $this->assertTrue($this->loadOrder()->isPaid());
  }

  /**
   * Tests a payment in two parts.
   */
  public function testPartialPayment(): void {
    $this->send('partially_paid', ['actually_paid' => 0.0005]);
    $this->assertSame('partially_paid', $this->loadPayments()[self::PAYMENT_ID]->getState()->getId());
    $this->assertSame('draft', $this->loadOrder()->getState()->getId());
    $this->send('confirming');
    $this->send('finished');
    $this->assertSame('completed', $this->loadPayments()[self::PAYMENT_ID]->getState()->getId());
    $this->assertTrue($this->loadOrder()->isPaid());
  }

  /**
   * Tests that an expired payment can still finish.
   */
  public function testExpiredPayment(): void {
    $this->send('expired');
    $this->assertSame([], $this->loadPayments());
    $this->send('confirming');
    $this->send('expired');
    $this->assertSame('expired', $this->loadPayments()[self::PAYMENT_ID]->getState()->getId());
    $this->assertSame('draft', $this->loadOrder()->getState()->getId());
    $this->send('finished');
    $this->assertTrue($this->loadOrder()->isPaid());
  }

  /**
   * Tests refunds.
   */
  public function testRefund(): void {
    $this->send('finished');
    $this->send('refunded');
    $this->send('refunded');
    $this->send('finished');
    $payment = $this->loadPayments()[self::PAYMENT_ID];
    $this->assertSame('refunded', $payment->getState()->getId());
    $this->assertEquals(new Price('10.50', 'USD'), $payment->getRefundedAmount());
    $order = $this->loadOrder();
    $this->assertTrue($order->getTotalPaid()->isZero());
    $this->assertSame('completed', $order->getState()->getId());
  }

  /**
   * Tests that a late "finished" does not pay an order after a refund.
   */
  public function testRefundBeforeFinished(): void {
    $this->send('refunded');
    $this->send('finished');
    $this->assertSame('refunded', $this->loadPayments()[self::PAYMENT_ID]->getState()->getId());
    $this->assertFalse($this->loadOrder()->isPaid());
  }

  /**
   * Tests payments that do not agree with the order.
   */
  public function testDifferences(): void {
    $payment_id = self::PAYMENT_ID;
    foreach ([['price_amount' => 10.49], ['price_currency' => 'eur'], ['price_amount' => NULL]] as $change) {
      $this->assertSame(200, $this->send('finished', $change + ['payment_id' => ++$payment_id]));
      $this->assertSame('review', $this->loadPayments()[$payment_id]->getState()->getId());
      $this->assertFalse($this->loadOrder()->isPaid());
      $this->assertSame('draft', $this->loadOrder()->getState()->getId());
    }
    foreach ([['invoice_id' => 1], ['invoice_id' => NULL]] as $change) {
      $this->assertSame(200, $this->send('finished', $change + ['payment_id' => ++$payment_id]));
      $this->assertArrayNotHasKey($payment_id, $this->loadPayments());
      $this->assertFalse($this->loadOrder()->isPaid());
    }
    $this->assertSame(array_fill(0, 5, 'turmite_review'), $this->noteTemplates());
  }

  /**
   * Tests a payment of an invoice from before a change of the order.
   */
  public function testChangedOrder(): void {
    $item = $this->order->getItems()[0];
    $item->setQuantity('2')->save();
    $this->order->save();
    $this->send('finished');
    $this->assertSame('review', $this->loadPayments()[self::PAYMENT_ID]->getState()->getId());
    $this->assertTrue($this->loadOrder()->getTotalPaid()->isZero());
  }

  /**
   * Tests a second payment for an order that is paid.
   */
  public function testDoublePayment(): void {
    $this->send('finished');
    $this->send('finished', ['payment_id' => self::PAYMENT_ID + 1]);
    $payments = $this->loadPayments();
    $this->assertSame('completed', $payments[self::PAYMENT_ID]->getState()->getId());
    $this->assertSame('review', $payments[self::PAYMENT_ID + 1]->getState()->getId());
    $this->assertEquals(new Price('10.50', 'USD'), $this->loadOrder()->getTotalPaid());
  }

  /**
   * Tests that a paid order is placed when the customer selected another way.
   */
  public function testOtherGatewaySelected(): void {
    $this->order->set('payment_gateway', NULL)->save();
    $this->send('finished');
    $order = $this->loadOrder();
    $this->assertSame('completed', $order->getState()->getId());
    $this->assertSame('turmite', $order->get('payment_gateway')->target_id);
  }

  /**
   * Tests requests that change nothing.
   */
  public function testRefusedRequests(): void {
    $this->assertSame(401, $this->send('finished', secret: 'another'));
    $this->assertSame(401, $this->send('finished', time: time() - 400));
    $this->assertSame(401, $this->handle('{}', [])->getStatusCode());
    $this->assertSame(400, $this->sendBody('{"payment_id":'));
    $this->assertSame(404, $this->send('finished', ['order_id' => '999']));
    $this->assertSame(404, $this->send('finished', ['order_id' => 'S1']));
    $this->assertSame(200, $this->sendBody('{"message":"Test event from Turmite."}'));
    $this->assertSame([], $this->loadPayments());
  }

  /**
   * Sends an IPN for the order and returns the status code.
   */
  private function send(string $status, array $changes = [], string $secret = self::SECRET, ?int $time = NULL): int {
    return $this->sendBody(json_encode($changes + [
      'payment_id' => self::PAYMENT_ID,
      'payment_status' => $status,
      'invoice_id' => (int) self::INVOICE_ID,
      'order_id' => $this->order->id(),
      'price_amount' => 10.5,
      'price_currency' => 'usd',
      'pay_amount' => 0.00123,
      'actually_paid' => 0.00123,
      'pay_currency' => 'btc',
      'network' => 'btc',
    ], JSON_THROW_ON_ERROR), $secret, $time);
  }

  /**
   * Signs and sends a body and returns the status code.
   */
  private function sendBody(string $body, string $secret = self::SECRET, ?int $time = NULL): int {
    $time ??= time();
    return $this->handle($body, [
      'HTTP_X_TURMITE_TIMESTAMP' => (string) $time,
      'HTTP_X_TURMITE_SIGNATURE' => 'v1=' . hash_hmac('sha256', "$time.$body", $secret),
    ])->getStatusCode();
  }

  /**
   * Sends a request to the notify URL.
   */
  private function handle(string $body, array $headers): Response {
    $request = Request::create('/payment/notify/turmite', 'POST', server: $headers + ['CONTENT_TYPE' => 'application/json'], content: $body);
    return $this->container->get('http_kernel')->handle($request);
  }

}
