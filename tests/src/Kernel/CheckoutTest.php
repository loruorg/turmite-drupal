<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_turmite\Kernel;

use Drupal\commerce\Response\NeedsRedirectException;
use Drupal\commerce_payment\Entity\Payment;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_turmite\OrderInvoices;
use Drupal\Core\Form\FormState;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the way to the Turmite checkout and back.
 *
 * @group commerce_turmite
 */
#[Group('commerce_turmite')]
#[RunTestsInSeparateProcesses]
final class CheckoutTest extends TurmiteKernelTestBase {

  /**
   * The answers of the Turmite server.
   */
  private MockHandler $server;

  /**
   * The requests to the Turmite server.
   */
  private \ArrayObject $requests;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->server = new MockHandler();
    $this->requests = new \ArrayObject();
    $stack = HandlerStack::create($this->server);
    $stack->push(Middleware::history($this->requests));
    $this->container->set('http_client', new Client(['handler' => $stack]));
  }

  /**
   * Tests the request for an invoice.
   */
  public function testNewInvoice(): void {
    $this->order->unsetData('commerce_turmite_invoices')->save();
    $this->server->append(new Response(201, [], json_encode([
      'id' => '4522625844',
      'invoice_url' => 'https://pay.example.com/shop/i/new',
      'expiration_estimate_date' => gmdate('Y-m-d\TH:i:s.000\Z', time() + 86400),
    ], JSON_THROW_ON_ERROR)));

    $this->assertSame('https://pay.example.com/shop/i/new', $this->startPayment());
    $request = $this->requests[0]['request'];
    $this->assertSame('POST', $request->getMethod());
    $this->assertSame('https://pay.example.com/shop/v1/invoice', (string) $request->getUri());
    $this->assertSame('tm_test', $request->getHeaderLine('x-api-key'));
    $this->assertSame([
      'price_amount' => '10.50',
      'price_currency' => 'usd',
      'order_id' => $this->order->id(),
      'order_description' => 'Order #' . $this->order->id(),
      'ipn_callback_url' => 'http://localhost/payment/notify/turmite',
      'success_url' => 'http://localhost/return',
      'cancel_url' => 'http://localhost/cancel',
    ], json_decode((string) $request->getBody(), TRUE));
    $this->assertSame(20, $this->requests[0]['options']['timeout']);
    $this->assertFalse($this->requests[0]['options']['allow_redirects']);

    $invoices = $this->container->get(OrderInvoices::class);
    $this->assertEquals(new Price('10.50', 'USD'), $invoices->price($this->loadOrder(), '4522625844'));
    $this->assertSame('https://pay.example.com/shop/i/new', $invoices->lastUrl($this->loadOrder()));
    $this->assertSame(['turmite_invoice'], $this->noteTemplates());
  }

  /**
   * Tests that a second try uses the open invoice, but only for its price.
   */
  public function testOpenInvoice(): void {
    $this->assertSame('https://pay.example.com/shop/i/' . self::INVOICE_ID, $this->startPayment());
    $this->assertCount(0, $this->requests);

    $this->server->append(new Response(201, [], '{"id":"2","invoice_url":"https://pay.example.com/shop/i/2"}'));
    $this->assertSame('https://pay.example.com/shop/i/2', $this->startPayment(new Price('20', 'USD')));
    // This answer has no end date, so the next try makes a new invoice.
    $this->server->append(new Response(201, [], '{"id":"3","invoice_url":"https://pay.example.com/shop/i/3"}'));
    $this->assertSame('https://pay.example.com/shop/i/3', $this->startPayment(new Price('20', 'USD')));
  }

  /**
   * Tests answers without an invoice.
   */
  public function testServerErrors(): void {
    $this->order->unsetData('commerce_turmite_invoices')->save();
    $answers = [
      'HTTP 401 INVALID_API_KEY Invalid api key' => new Response(401, [], '{"code":"INVALID_API_KEY","message":"Invalid api key"}'),
      'HTTP 302' => new Response(302, ['Location' => 'https://example.com']),
      'has no invoice' => new Response(200, [], '<html></html>'),
      '(HTTP 201) has no invoice' => new Response(201, [], '{"id":"1","invoice_url":"javascript:alert(1)"}'),
    ];
    foreach ($answers as $message => $answer) {
      $this->server->append($answer);
      try {
        $this->startPayment();
        $this->fail('The answer is an error.');
      }
      catch (PaymentGatewayException $e) {
        $this->assertStringContainsString((string) $message, $e->getMessage());
        $this->assertStringNotContainsString('tm_test', $e->getMessage());
      }
    }
  }

  /**
   * Tests that the return page does not place an order without a payment.
   */
  public function testReturn(): void {
    $plugin = $this->gateway->getPlugin();
    assert($plugin instanceof OffsitePaymentGatewayInterface);
    try {
      $plugin->onReturn($this->order, new Request());
      $this->fail('An order without a payment stays in checkout.');
    }
    catch (NeedsRedirectException $e) {
      $this->assertStringEndsWith('/checkout/' . $this->order->id() . '/turmite/unconfirmed', $e->getResponse()->getTargetUrl());
    }
    $this->order->setTotalPaid(new Price('10.50', 'USD'));
    $plugin->onReturn($this->order, new Request());
  }

  /**
   * Tests that a gateway without a key or a secret does not show at checkout.
   */
  public function testIncompleteGateway(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_payment_gateway');
    $this->assertArrayHasKey('turmite', $storage->loadMultipleForOrder($this->order));
    foreach (['site_url', 'api_key', 'ipn_secret'] as $setting) {
      $configuration = $this->gateway->getPluginConfiguration();
      $this->gateway->setPluginConfiguration([$setting => ''] + $configuration)->save();
      $this->assertArrayNotHasKey('turmite', $storage->loadMultipleForOrder($this->order));
      $this->gateway->setPluginConfiguration($configuration)->save();
    }
  }

  /**
   * Starts the payment step and returns the URL that the customer goes to.
   */
  private function startPayment(?Price $price = NULL): string {
    $payment = Payment::create([
      'type' => 'commerce_turmite',
      'state' => 'new',
      'amount' => $price ?? $this->order->getBalance(),
      'payment_gateway' => 'turmite',
      'order_id' => $this->order,
    ]);
    assert($payment instanceof PaymentInterface);
    $form_object = $this->container->get('plugin_form.factory')->createInstance($this->gateway->getPlugin(), 'offsite-payment');
    $form_object->setEntity($payment);
    try {
      $form_object->buildConfigurationForm([
        '#return_url' => 'http://localhost/return',
        '#cancel_url' => 'http://localhost/cancel',
      ], new FormState());
    }
    catch (NeedsRedirectException $e) {
      return $e->getResponse()->getTargetUrl();
    }
    $this->fail('The customer stays on the site.');
  }

}
