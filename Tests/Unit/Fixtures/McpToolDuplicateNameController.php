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

namespace KonradMichalik\Typo3RoutingMcp\Tests\Unit\Fixtures;

use KonradMichalik\Typo3Routing\Attribute\Route;
use KonradMichalik\Typo3Routing\Routing\RouteControllerInterface;
use KonradMichalik\Typo3RoutingMcp\Attribute\McpTool;
use Psr\Http\Message\UploadedFileInterface;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * McpToolDuplicateNameController.
 *
 * The second route claims the first one's route name as its explicit tool name. It is excluded
 * (required upload), which must not hide the collision.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
final class McpToolDuplicateNameController implements RouteControllerInterface
{
    #[Route(path: '/api/duplicate/first', name: 'duplicate_first')]
    #[McpTool]
    public function first(): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }

    #[Route(path: '/api/duplicate/second', methods: ['POST'], name: 'duplicate_second')]
    #[McpTool(name: 'duplicate_first')]
    public function second(UploadedFileInterface $file): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }
}
