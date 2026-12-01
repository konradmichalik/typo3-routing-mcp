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

namespace KonradMichalik\Typo3RoutingMcp\Mcp;

use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * RouteToolHandler.
 *
 * Binds one tool to its route and the current request, since the server is
 * built per request.
 *
 * @internal
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
final readonly class RouteToolHandler implements ToolHandlerInterface
{
    public function __construct(
        private ToolInvoker $toolInvoker,
        private string $toolName,
        private string $routeName,
        private ServerRequestInterface $request,
    ) {}

    /**
     * @param array<string, mixed> $arguments
     */
    public function execute(array $arguments, ClientGateway $gateway): mixed
    {
        return $this->toolInvoker->invoke($this->toolName, $this->routeName, $arguments, $this->request);
    }
}
