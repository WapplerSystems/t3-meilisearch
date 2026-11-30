<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Meilisearch\Service\Rag\Protocol\ChatProtocolRecorder;
use WapplerSystems\Meilisearch\Service\Rag\StreamCancellation;

/**
 * The chat's stop button.
 *
 * Path:  POST /_ws_meilisearch/rag/cancel   (also under a language base)
 * Body:  turn=<32 hex digits>               (form-encoded or JSON)
 *
 * The turn key comes from the stream's "turn" frame and is known only to the
 * client that asked, so it is the permission to stop. The running stream
 * sees the flag (StreamCancellation), ends the model call, stores nothing in
 * the conversation and records the turn as `cancelled`. A key that belongs
 * to no running stream does no harm: the flag expires after ten minutes.
 */
final class RagCancelEndpoint implements MiddlewareInterface
{
    private const PATH = '/_ws_meilisearch/rag/cancel';

    public function __construct(private readonly StreamCancellation $cancellation) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!str_ends_with(rtrim($request->getUri()->getPath(), '/'), self::PATH)) {
            return $handler->handle($request);
        }
        if (!$request->getAttribute('site') instanceof Site) {
            return new JsonResponse(['error' => 'site not resolved'], 404);
        }
        if ($request->getMethod() !== 'POST') {
            return new JsonResponse(['error' => 'POST required'], 405);
        }
        $body = $request->getParsedBody();
        if (!is_array($body) || $body === []) {
            $decoded = json_decode((string)$request->getBody(), true);
            $body = is_array($decoded) ? $decoded : [];
        }
        $turnKey = strtolower(trim((string)($body['turn'] ?? '')));
        if (preg_match(ChatProtocolRecorder::TURN_KEY_PATTERN, $turnKey) !== 1) {
            return new JsonResponse(['error' => 'turn required'], 400);
        }
        $this->cancellation->request($turnKey);
        return new JsonResponse(['ok' => true]);
    }
}
