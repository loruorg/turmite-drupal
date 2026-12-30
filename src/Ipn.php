<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite;

/**
 * The payment object of an IPN.
 */
final class Ipn {

  /**
   * A JSON string, or a JSON number in the first group.
   */
  private const STRING_OR_NUMBER = '/"(?:[^"\\\\]|\\\\.)*+"|(-?\d++(?:\.\d++)?(?:[eE][+-]?\d++)?)/s';

  private function __construct(
    public readonly string $paymentId,
    public readonly string $status,
    public readonly string $orderId,
    public readonly string $invoiceId,
    public readonly string $priceAmount,
    public readonly string $priceCurrency,
    public readonly string $payAmount,
    public readonly string $actuallyPaid,
    public readonly string $payCurrency,
    public readonly string $network,
    public readonly string $updatedAt,
  ) {}

  /**
   * Reads the body of an IPN.
   *
   * @param string $body
   *   The raw request body.
   *
   * @return self|null
   *   The payment, or NULL when the body has no payment, such as a test event.
   *
   * @throws \JsonException
   *   When the body is not a JSON object.
   */
  public static function fromBody(string $body): ?self {
    $data = json_decode($body, TRUE, 64, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !str_starts_with(ltrim($body), '{')) {
      throw new \JsonException('The body is not a JSON object.');
    }
    // PHP rounds a long number. As text, IDs and amounts keep all their digits.
    $as_text = preg_replace_callback(self::STRING_OR_NUMBER, static fn (array $match): string => isset($match[1]) ? '"' . $match[1] . '"' : $match[0], $body);
    $data = json_decode((string) $as_text, TRUE, 64, JSON_THROW_ON_ERROR);

    $get = static fn (string $key): string => is_string($data[$key] ?? NULL) ? $data[$key] : '';
    if ($get('payment_id') === '' || $get('payment_status') === '') {
      return NULL;
    }
    return new self(
      $get('payment_id'),
      $get('payment_status'),
      $get('order_id'),
      $get('invoice_id'),
      $get('price_amount'),
      strtoupper($get('price_currency')),
      self::plainDecimal($get('pay_amount')),
      self::plainDecimal($get('actually_paid')),
      strtoupper($get('pay_currency')),
      strtoupper($get('network')),
      $get('updated_at'),
    );
  }

  /**
   * Writes a number such as 1.5e-7 without the exponent.
   */
  private static function plainDecimal(string $number): string {
    if (!preg_match('/^-?\d+(?:\.(\d+))?[eE]([+-]?\d+)$/', $number, $match)) {
      return $number;
    }
    $decimals = max(0, strlen($match[1]) - (int) $match[2]);
    return number_format((float) $number, $decimals, '.', '');
  }

}
