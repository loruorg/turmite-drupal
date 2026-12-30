<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_turmite\Unit;

use Drupal\commerce_turmite\Signature;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the signature check with values from the Turmite server.
 *
 * @group commerce_turmite
 * @coversDefaultClass \Drupal\commerce_turmite\Signature
 */
#[Group('commerce_turmite')]
#[CoversClass(Signature::class)]
final class SignatureTest extends UnitTestCase {

  /**
   * Tests a signature of the server, and changes to each part of it.
   *
   * @dataProvider signatures
   */
  #[DataProvider('signatures')]
  public function testSignature(string $body, string $pretty_body, int $time, string $signature, string $secret): void {
    $timestamp = (string) $time;
    $wrong = 'v1=' . str_repeat('0', 64);

    $this->assertTrue(Signature::isValid($body, $timestamp, $signature, $secret, $time));
    $this->assertTrue(Signature::isValid($body, $timestamp, $signature, $secret, $time + 300));
    $this->assertTrue(Signature::isValid($body, $timestamp, $signature, $secret, $time - 300));
    $this->assertTrue(Signature::isValid($body, $timestamp, "$wrong, $signature", $secret, $time));
    $this->assertTrue(Signature::isValid($body, $timestamp, 'v1=' . strtoupper(substr($signature, 3)), $secret, $time));

    $this->assertFalse(Signature::isValid($body, $timestamp, $signature, $secret, $time + 301));
    $this->assertFalse(Signature::isValid($body, $timestamp, $signature, $secret, $time - 301));
    $this->assertFalse(Signature::isValid($body, (string) ($time + 1), $signature, $secret, $time));
    $this->assertFalse(Signature::isValid($body, '', $signature, $secret, $time));
    $this->assertFalse(Signature::isValid($body, $timestamp, '', $secret, $time));
    $this->assertFalse(Signature::isValid($body, $timestamp, $wrong, $secret, $time));
    $this->assertFalse(Signature::isValid($body, $timestamp, substr($signature, 3), $secret, $time));
    $this->assertFalse(Signature::isValid($body, $timestamp, $signature, 'another', $time));
    $this->assertFalse(Signature::isValid($body, $timestamp, $signature, '', $time));
    $this->assertFalse(Signature::isValid($pretty_body, $timestamp, $signature, $secret, $time));
  }

  /**
   * The signatures from the signing code of the Turmite server.
   */
  public static function signatures(): iterable {
    $cases = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/signatures.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($cases as $case) {
      yield $case['name'] => [
        $case['body'],
        $case['body_pretty'],
        $case['timestamp'],
        $case['signature_v1'],
        $case['secret'],
      ];
    }
  }

}
