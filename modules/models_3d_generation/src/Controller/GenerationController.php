<?php

declare(strict_types=1);

namespace Drupal\models_3d_generation\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\models_3d\Mesh;
use Drupal\models_3d_generation\Provider;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Utils;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Exchanges two metric dimensions for a session-bound STL surface.
 */
final class GenerationController implements ContainerInjectionInterface {

  /**
   * Constructs the generation controller.
   */
  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly FloodInterface $flood,
    private readonly LoggerInterface $logger,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('http_client'),
      $container->get('flood'),
      $container->get('logger.factory')->get('models_3d_generation'),
      $container->get('config.factory'),
    );
  }

  /**
   * Requires deployment approval and site opt-in alongside route permission.
   */
  public function access(): AccessResultInterface {
    $enabled = $this->configFactory->get('models_3d_generation.settings')->get('enabled');
    return AccessResult::allowedIf($enabled === TRUE && Provider::configured() !== NULL)
      ->setCacheMaxAge(0);
  }

  /**
   * Creates, polls or retrieves a job belonging to the current browser session.
   */
  public function request(string $action, Request $request): Response {
    $provider = Provider::configured();
    if (!$provider || !$this->access()->isAllowed()
      || !in_array($action, ['create', 'status', 'model'], TRUE)) {
      throw new AccessDeniedHttpException();
    }
    $method = $action === 'create' ? 'POST' : 'GET';
    if ($request->getRealMethod() !== $method || $request->getMethod() !== $method) {
      throw new MethodNotAllowedHttpException([$method]);
    }
    // Drupal validates session tokens on authenticated writes. Also require
    // a custom header on anonymous writes and refuse foreign browser origins.
    $origin = $request->headers->get('Origin');
    $site = $request->headers->get('Sec-Fetch-Site');
    if (($action === 'create' && trim((string) $request->headers->get('X-CSRF-Token')) === '')
      || ($origin !== NULL && $origin !== $request->getSchemeAndHttpHost())
      || ($site !== NULL && $site !== 'same-origin')) {
      throw new AccessDeniedHttpException();
    }
    $session = $request->getSession();
    $jobs = $session->get('models_3d_generation.jobs', []);
    $service = $provider->protocol . ':' . $provider->endpoint;
    if ($action === 'create') {
      $query = $this->dimensions($request);
    }
    else {
      $id = $request->query->all()['id'] ?? NULL;
      if ($request->query->count() !== 1 || !is_string($id)
        || !preg_match('/^[a-f0-9]{64}$/D', $id)
        || !isset($jobs[$id]) || $jobs[$id]['service'] !== $service
        || $jobs[$id]['expires'] <= time()) {
        throw new AccessDeniedHttpException();
      }
      $key = $action === 'status' && $provider->protocol === 'proxy' ? 'session' : 'id';
      $query = [$key => $jobs[$id]['remote']];
    }
    $event = 'models_3d_generation.' . $action;
    [$limit, $window] = match ($action) {
      'create' => [12, 3600],
      'model' => [12, 600],
      default => [300, 600],
    };
    $identifier = $request->getClientIp();
    if (!$this->flood->isAllowed($event, $limit, $window, $identifier)) {
      throw new TooManyRequestsHttpException($window);
    }
    $this->flood->register($event, $window, $identifier);
    try {
      $response = $this->fetch($provider->url($action), $query, $action);
      if ($action === 'create') {
        // The browser only sees an opaque local ID. Never put the upstream
        // job reference into a Drupal URL, browser history or page markup.
        $id = bin2hex(random_bytes(32));
        $jobs[$id] = [
          'remote' => $response,
          'service' => $service,
          'expires' => time() + 3600,
        ];
        $session->set('models_3d_generation.jobs', array_slice($jobs, -4, NULL, TRUE));
        $response = new JsonResponse(['sessionID' => $id]);
      }
      elseif ($action === 'status') {
        $response = new JsonResponse(['status' => $response]);
      }
    }
    catch (\Exception $error) {
      $this->logger->warning('Generation request @action failed (@type).', [
        '@action' => $action,
        '@type' => get_class($error),
      ]);
      $response = new JsonResponse(['error' => 'The generation service is unavailable. Please try again later.'], 502);
    }
    $response->headers->set('Cache-Control', 'private, no-store');
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    return $response;
  }

  /**
   * Accepts only the two supported form fields, in meters and kilograms.
   */
  private function dimensions(Request $request): array {
    $values = $request->request->all();
    $query = [];
    if (count($values) !== 2 || $request->query->count() || $request->files->count()) {
      throw new BadRequestHttpException('Expected two metric dimensions.');
    }
    foreach (['h' => [0.5, 3], 'w' => [5, 500]] as $key => [$min, $max]) {
      $value = $values[$key] ?? NULL;
      if (!is_string($value) || !preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,20})?$/D', $value)
        || (float) $value < $min || (float) $value > $max) {
        throw new BadRequestHttpException('Invalid metric dimensions.');
      }
      $query[$key] = (float) $value;
    }
    return $query;
  }

  /**
   * Reads a bounded single-value reply or a complete validated surface.
   */
  private function fetch(string $url, array $query, string $action): StreamedResponse|string {
    $upstream = $this->httpClient->request('GET', $url, [
      'query' => $query,
      'connect_timeout' => 10,
      'timeout' => $action === 'model' ? 120 : 30,
      'read_timeout' => 15,
      'allow_redirects' => FALSE,
      'http_errors' => TRUE,
      'stream' => TRUE,
      'decode_content' => FALSE,
      'cookies' => FALSE,
      'verify' => TRUE,
      'headers' => ['Accept' => '*/*', 'Accept-Encoding' => 'identity'],
    ]);
    $stream = $upstream->getBody();
    $limit = $action === 'model' ? 128 * 1024 * 1024 : 65536;
    try {
      $length = $upstream->getHeaderLine('Content-Length');
      $encoding = strtolower($upstream->getHeaderLine('Content-Encoding'));
      if ($upstream->getStatusCode() !== 200 || !in_array($encoding, ['', 'identity'], TRUE)
        || ($length !== '' && (!ctype_digit($length) || (int) $length > $limit))) {
        throw new \UnexpectedValueException();
      }
      $file = fopen('php://temp/maxmemory:5242880', 'w+b');
      if ($file === FALSE) {
        throw new \RuntimeException();
      }
      $temporary = Utils::streamFor($file);
      $size = 0;
      do {
        $chunk = $stream->read(min(65536, $limit + 1 - $size));
        $size += strlen($chunk);
        if ($size > $limit || ($chunk === '' && !$stream->eof()) || $temporary->write($chunk) !== strlen($chunk)) {
          throw new \UnexpectedValueException();
        }
      } while (!$stream->eof());
      if ($length !== '' && $size !== (int) $length) {
        throw new \UnexpectedValueException();
      }
    }
    finally {
      $stream->close();
    }
    if ($action === 'model') {
      Mesh::inspect($file, 'stl');
      $temporary->rewind();
      return new StreamedResponse(static function () use ($temporary): void {
        try {
          while (!$temporary->eof()) {
            echo $temporary->read(65536);
          }
        }
        finally {
          $temporary->close();
        }
      }, 200, [
        'Content-Length' => (string) $size,
        'Content-Type' => 'model/stl',
        'Content-Disposition' => 'attachment; filename="surface.stl"',
      ]);
    }
    $data = json_decode((string) $temporary, TRUE, 8, JSON_THROW_ON_ERROR);
    $value = $data[$action === 'create' ? 'sessionID' : 'status'] ?? NULL;
    if (!is_string($value)
      || ($action === 'create' && !preg_match('/^[a-f0-9]{64}$/D', $value))
      || ($action === 'status' && (trim($value) === '' || strlen($value) > 240 || preg_match('/[\x00-\x1F\x7F]/', $value)))) {
      throw new \UnexpectedValueException();
    }
    return trim($value);
  }

}
