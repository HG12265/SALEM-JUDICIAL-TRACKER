<?php
/**
 * Server-side pagination calculator and query-string preservation helper.
 */

declare(strict_types=1);

namespace JudicialTrack\Core;

final class Pagination
{
    public const DEFAULT_PER_PAGE = 15;
    public const MAX_PER_PAGE = 100;

    /**
     * @return array{page: int, per_page: int, total: int, total_pages: int, offset: int, from: int, to: int}
     */
    public static function resolve(int $totalItems, int $requestedPage = 1, int $perPage = self::DEFAULT_PER_PAGE): array
    {
        $total = max(0, $totalItems);
        $size = max(1, min(self::MAX_PER_PAGE, $perPage));
        $totalPages = max(1, (int) ceil($total / $size));
        $page = max(1, min($totalPages, $requestedPage));
        $offset = ($page - 1) * $size;
        $from = $total === 0 ? 0 : ($offset + 1);
        $to = $total === 0 ? 0 : min($total, $offset + $size);

        return [
            'page' => $page,
            'per_page' => $size,
            'total' => $total,
            'total_pages' => $totalPages,
            'offset' => $offset,
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * Build a URL preserving existing GET filter parameters while changing page.
     *
     * @param array<string, mixed> $params
     */
    public static function pageUrl(string $basePath, array $params, int $page): string
    {
        $clean = [];
        foreach ($params as $key => $val) {
            if ($val === null || $val === '') {
                continue;
            }
            $clean[(string) $key] = (string) $val;
        }
        $clean['page'] = (string) max(1, $page);
        return $basePath . '?' . http_build_query($clean);
    }
}
