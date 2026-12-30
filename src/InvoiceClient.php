<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite;

use Drupal\commerce_payment\Exception\PaymentGatewayException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * Creates invoices on a Turmite server.
 */
final class InvoiceClient {

  private const TIMEOUT_SECONDS = 20;

  public function __construct(private readonly ClientInterface $httpClient) {}

  /**
   * Creates an invoice.
   *
   * @param string $site_url
   *   The site URL of the server. It can have a path.
   * @param string $api_key
   *   The API key of the project.
   * @param array $values
   *   The fields of the invoice.
   *
   * @return array{id: string, url: string, expires: int}
   *   The ID and the checkout URL of the invoice, and the time when it closes.
   *
   * @throws \Drupal\commerce_payment\Exception\PaymentGatewayException
   *   When the server cannot be reached, refuses the request or gives no
   *   invoice. Commerce writes the message to the log and shows its own text to
   *   the customer.
   */
  public function create(string $site_url, string $api_key, array $values): array {
    try {
      $response = $this->httpClient->request('POST', rtrim($site_url, '/') . '/v1/invoice', [
        RequestOptions::JSON => $values,
        RequestOptions::HEADERS => ['x-api-key' => $api_key, 'Accept' => 'application/json'],
        RequestOptions::TIMEOUT => self::TIMEOUT_SECONDS,
        RequestOptions::ALLOW_REDIRECTS => FALSE,
        RequestOptions::HTTP_ERRORS => FALSE,
      ]);
    }
    catch (GuzzleException $e) {
      throw new PaymentGatewayException('The Turmite server did not answer: ' . $e->getMessage(), 0, $e);
    }

    $status = $response->getStatusCode();
    $answer = json_decode((string) $response->getBody(), TRUE);
    $answer = is_array($answer) ? $answer : [];
    $text = static fn (string $key): string => is_scalar($answer[$key] ?? NULL) ? (string) $answer[$key] : '';
    if ($status < 200 || $status > 299) {
      throw new PaymentGatewayException(sprintf('Turmite refused the invoice: HTTP %d %s %s', $status, $text('code'), $text('message')), $status);
    }
    if ($text('id') === '' || !self::isWebUrl($text('invoice_url'))) {
      throw new PaymentGatewayException(sprintf('The answer of the Turmite server (HTTP %d) has no invoice. Check the Turmite URL.', $status), $status);
    }
    return [
      'id' => $text('id'),
      'url' => $text('invoice_url'),
      'expires' => (int) strtotime($text('expiration_estimate_date')),
    ];
  }

  /**
   * Tells if a text is an http or https URL with a host.
   */
  public static function isWebUrl(string $url): bool {
    return in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], TRUE) && (string) parse_url($url, PHP_URL_HOST) !== '';
  }

}
