<?php

declare(strict_types=1);

namespace Drupal\versionlock;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * Talks to the VersionLock snapshot API (snapshot-api.md §3, §4).
 */
class Client {

  public const DEFAULT_ENDPOINT = 'https://versionlock.com/api/v1';

  public function __construct(protected readonly ClientInterface $httpClient) {}

  /**
   * POSTs a snapshot, gzipped.
   */
  public function send(string $endpoint, string $token, array $payload, string $user_agent): Response {
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    return $this->request('POST', rtrim($endpoint, '/') . '/snapshots', $token, $user_agent, [
      RequestOptions::BODY => gzencode($json, 6),
      RequestOptions::HEADERS => [
        'Content-Type' => 'application/json',
        'Content-Encoding' => 'gzip',
      ],
    ]);
  }

  /**
   * GETs a snapshot's status.
   */
  public function status(string $endpoint, string $token, string $snapshot_id, string $user_agent): Response {
    return $this->request('GET', rtrim($endpoint, '/') . '/snapshots/' . rawurlencode($snapshot_id), $token, $user_agent, []);
  }

  /**
   * Sends a request and wraps the answer.
   */
  protected function request(string $method, string $url, string $token, string $user_agent, array $options): Response {
    $options[RequestOptions::HEADERS] = ($options[RequestOptions::HEADERS] ?? []) + [
      'Authorization' => 'Bearer ' . $token,
      'Accept' => 'application/json',
      'User-Agent' => $user_agent,
    ];
    $options[RequestOptions::HTTP_ERRORS] = FALSE;
    $options[RequestOptions::TIMEOUT] = 30;
    $options[RequestOptions::CONNECT_TIMEOUT] = 10;
    try {
      $response = $this->httpClient->request($method, $url, $options);
    }
    catch (GuzzleException $e) {
      return new Response(0, NULL, 'network', $e->getMessage(), NULL);
    }
    $status = $response->getStatusCode();
    $body = json_decode((string) $response->getBody(), TRUE);
    $body = is_array($body) ? $body : NULL;
    $retry = $response->getHeaderLine('Retry-After');
    if ($status >= 200 && $status < 300) {
      return new Response($status, $body, NULL, NULL, NULL);
    }
    return new Response(
      $status,
      $body,
      (string) ($body['error']['code'] ?? 'http_' . $status),
      (string) ($body['error']['message'] ?? 'HTTP ' . $status),
      ctype_digit($retry) ? (int) $retry : NULL,
    );
  }

}
