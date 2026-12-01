<?php

declare(strict_types=1);

/*
 * This file is part of the "typo3_routing_mcp" TYPO3 CMS extension.
 *
 * (c) 2026 Konrad Michalik <hej@konradmichalik.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KonradMichalik\Typo3RoutingMcp\Http;

use Composer\InstalledVersions;
use KonradMichalik\Typo3RoutingMcp\Mcp\{RouteToolHandler, ToolCatalog, ToolInvoker};
use Mcp\Schema\{Tool, ToolAnnotations};
use Mcp\Server;
use Mcp\Server\Session\FileSessionStore;
use Mcp\Server\Transport\Http\Middleware\PassthroughMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use OutOfBoundsException;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};
use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\Response;

use function is_string;

/**
 * McpEndpointMiddleware.
 *
 * PSR-15 adapter around mcp/sdk's Streamable HTTP transport: intercepts the
 * configured endpoint path (defaults to /_mcp), authenticates via McpAuthGuard,
 * then builds a fresh mcp/sdk Server per request from ToolCatalog::list() and
 * runs it through StreamableHttpTransport.
 *
 * Built fresh every request, not cached, because each registered tool handler
 * holds the CURRENT request; only the FileSessionStore's directory must stay
 * identical across requests.
 *
 * @internal
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
final readonly class McpEndpointMiddleware implements MiddlewareInterface
{
    private const DEFAULT_PATH = '/_mcp';
    private const PACKAGE_NAME = 'konradmichalik/typo3-routing-mcp';
    private const UNKNOWN_VERSION = 'unknown';

    private const INSTRUCTIONS = <<<'TXT'
        This server exposes project-specific domain routes as MCP tools — each tool
        invokes one #[McpTool]-annotated route. Read a tool's description and
        inputSchema before calling it: arguments are validated against the same
        requirements the underlying HTTP route enforces. Tools annotated read-only
        are safe to call without side effects; others may mutate application state,
        and their destructiveHint and idempotentHint tell a delete apart from a
        repeatable update. A successful JSON object result is also returned as
        structuredContent, matching the tool's outputSchema when it declares one.
        On error, the tool result carries the full RFC 9457 problem document
        (type/title/status/detail/instance) as its content, not just a message —
        inspect `status` to distinguish, for example, a 404 from a 422.
        TXT;

    public function __construct(
        private McpAuthGuard $authGuard,
        private ToolCatalog $toolCatalog,
        private ToolInvoker $toolInvoker,
        private ExtensionConfiguration $extensionConfiguration,
        private LoggerInterface $logger,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->path() !== $request->getUri()->getPath()) {
            return $handler->handle($request);
        }

        if (!$this->authGuard->authenticate($request)) {
            return new Response('php://temp', 404);
        }

        $server = $this->buildServer($request);
        $transport = new StreamableHttpTransport(
            request: $request,
            logger: $this->logger,
            middleware: [new PassthroughMiddleware()],
        );

        return $server->run($transport)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Resolves this extension's own "endpointPath" setting, not typo3_routing's.
     * Mirrors McpAuthGuard::envName()'s fallback behaviour.
     */
    private function path(): string
    {
        try {
            $configured = $this->extensionConfiguration->get('typo3_routing_mcp', 'endpointPath');
            if (is_string($configured) && '' !== $configured) {
                return $configured;
            }
        } catch (Throwable) {
            // Extension not configured yet — fall back to the default path.
        }

        return self::DEFAULT_PATH;
    }

    private function version(): string
    {
        try {
            return InstalledVersions::getPrettyVersion(self::PACKAGE_NAME) ?? self::UNKNOWN_VERSION;
        } catch (OutOfBoundsException) {
            // Not in Composer's installed metadata, e.g. a classic-mode (TER) install.
            return self::UNKNOWN_VERSION;
        }
    }

    private function buildServer(ServerRequestInterface $request): Server
    {
        $builder = Server::builder()
            ->setServerInfo('TYPO3 Routing MCP', $this->version())
            ->setInstructions(self::INSTRUCTIONS)
            ->setLogger($this->logger)
            ->setSession(sessionStore: new FileSessionStore(
                Environment::getVarPath().'/typo3_routing_mcp/mcp-sessions',
            ));

        foreach ($this->toolCatalog->list() as $tool) {
            $builder->add(
                new Tool(
                    name: $tool->name,
                    title: null,
                    inputSchema: $tool->inputSchema,
                    description: $tool->description,
                    annotations: new ToolAnnotations(
                        readOnlyHint: $tool->readOnly,
                        destructiveHint: $tool->destructive,
                        idempotentHint: $tool->idempotent,
                    ),
                    outputSchema: $tool->outputSchema,
                ),
                new RouteToolHandler($this->toolInvoker, $tool->name, $tool->routeName, $request),
            );
        }

        return $builder->build();
    }
}
