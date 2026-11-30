<?php

namespace Drupal\embedded_exhibits;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/**
 * The few GitHub REST calls this module makes.
 */
class GitHubClient {

  const API = 'https://api.github.com';

  public function __construct(
    protected ClientInterface $httpClient,
    protected Secrets $secrets,
  ) {}

  /**
   * Whether a token is configured.
   */
  public function hasToken(): bool {
    return $this->secrets->githubToken() !== NULL;
  }

  /**
   * The commit a branch points at.
   */
  public function branchHead(string $repository, string $branch): string {
    $data = $this->json('GET', "/repos/$repository/branches/" . rawurlencode($branch));
    $sha = $data['commit']['sha'] ?? '';
    if (!preg_match('/^[0-9a-f]{40}$/', $sha)) {
      throw new GitHubException("No commit found for $repository@$branch.");
    }
    return $sha;
  }

  /**
   * Downloads the tarball of a commit to a local file.
   *
   * @throws \Drupal\embedded_exhibits\GitHubException
   *   On an HTTP error or when the download exceeds $max_bytes.
   */
  public function downloadTarball(string $repository, string $sha, string $destination, int $max_bytes): void {
    try {
      $response = $this->httpClient->request('GET', self::API . "/repos/$repository/tarball/$sha", [
        'headers' => $this->headers(),
        'sink' => $destination,
        'http_errors' => FALSE,
        'timeout' => 300,
        'progress' => function ($total, $downloaded) use ($max_bytes) {
          if ($total > $max_bytes || $downloaded > $max_bytes) {
            throw new GitHubException('The build is larger than the configured limit.');
          }
        },
      ]);
    }
    catch (GuzzleException $e) {
      throw new GitHubException('Download failed: ' . $e->getMessage(), 0, $e);
    }
    if ($response->getStatusCode() !== 200) {
      throw new GitHubException("Download of $repository@$sha failed with HTTP " . $response->getStatusCode() . '.');
    }
  }

  /**
   * Sends a request and decodes the JSON answer.
   */
  public function json(string $method, string $path, ?array $body = NULL): array {
    $options = ['headers' => $this->headers(), 'http_errors' => FALSE, 'timeout' => 30];
    if ($body !== NULL) {
      $options['json'] = $body;
    }
    try {
      $response = $this->httpClient->request($method, self::API . $path, $options);
    }
    catch (GuzzleException $e) {
      throw new GitHubException("$method $path: " . $e->getMessage(), 0, $e);
    }
    $this->assertOk($response, "$method $path");
    $text = (string) $response->getBody();
    return $text === '' ? [] : (json_decode($text, TRUE) ?? []);
  }

  protected function assertOk(ResponseInterface $response, string $what): void {
    $status = $response->getStatusCode();
    if ($status >= 200 && $status < 300) {
      return;
    }
    $message = json_decode((string) $response->getBody(), TRUE)['message'] ?? '';
    throw new GitHubException("$what: HTTP $status" . ($message ? " ($message)" : ''));
  }

  protected function headers(): array {
    $headers = [
      'Accept' => 'application/vnd.github+json',
      'X-GitHub-Api-Version' => '2022-11-28',
      'User-Agent' => 'Drupal-embedded_exhibits',
    ];
    if ($token = $this->secrets->githubToken()) {
      $headers['Authorization'] = 'Bearer ' . $token;
    }
    return $headers;
  }

}
