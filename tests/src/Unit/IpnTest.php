<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_turmite\Unit;

use Drupal\commerce_turmite\Ipn;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how the body of an IPN is read.
 *
 * @group commerce_turmite
 * @coversDefaultClass \Drupal\commerce_turmite\Ipn
 */
#[Group('commerce_turmite')]
#[CoversClass(Ipn::class)]
final class IpnTest extends UnitTestCase {

  /**
   * Tests that IDs and amounts keep their digits.
   */
  public function testNumbers(): void {
    $ipn = Ipn::fromBody('{"payment_id":90071992547409931,"payment_status":"finished","order_id":"12 \" 3.4","invoice_id":4522625843,"price_amount":10.50,"price_currency":"usd","pay_amount":1.5e-7,"actually_paid":0.00012300,"pay_currency":"btc","network":"btc"}');
    $this->assertNotNull($ipn);
    $this->assertSame('90071992547409931', $ipn->paymentId);
    $this->assertSame('finished', $ipn->status);
    $this->assertSame('12 " 3.4', $ipn->orderId);
    $this->assertSame('4522625843', $ipn->invoiceId);
    $this->assertSame('10.50', $ipn->priceAmount);
    $this->assertSame('USD', $ipn->priceCurrency);
    $this->assertSame('0.00000015', $ipn->payAmount);
    $this->assertSame('0.00012300', $ipn->actuallyPaid);
    $this->assertSame('BTC', $ipn->payCurrency);
  }

  /**
   * Tests a body without a payment.
   */
  public function testNoPayment(): void {
    $this->assertNull(Ipn::fromBody('{"message":"Test event from Turmite."}'));
    $this->assertNull(Ipn::fromBody('{"payment_id":null,"payment_status":"finished"}'));
  }

  /**
   * Tests a body that is not a JSON object.
   *
   * @dataProvider invalidBodies
   */
  #[DataProvider('invalidBodies')]
  public function testInvalidBody(string $body): void {
    $this->expectException(\JsonException::class);
    Ipn::fromBody($body);
  }

  /**
   * Bodies that are not a JSON object.
   */
  public static function invalidBodies(): iterable {
    yield 'nothing' => [''];
    yield 'half an object' => ['{"payment_id":1'];
    yield 'a list' => ['[]'];
    yield 'a number' => ['1'];
    yield 'null' => ['null'];
    yield 'not UTF-8' => ["{\"payment_id\":\"\xff\"}"];
  }

}
