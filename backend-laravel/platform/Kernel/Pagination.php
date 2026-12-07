<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Illuminate\Http\Request;

/**
 * Standardized safe pagination & search parameter parser for all list APIs.
 */
final class Pagination
{
    /**
     * @return array{page: int, per_page: int, offset: int, search: string}
     */
    public static function fromRequest(Request $request, int $defaultPerPage = 50, int $maxPerPage = 200): array
    {
        $page = max(1, (int) $request->query('page', '1'));
        $perPage = (int) $request->query('per_page', (string) $defaultPerPage);
        $perPage = max(1, min($maxPerPage, $perPage));
        $search = trim((string) $request->query('q', (string) $request->query('search', '')));

        return [
            'page' => $page,
            'per_page' => $perPage,
            'offset' => ($page - 1) * $perPage,
            'search' => $search,
        ];
    }

    /**
     * @return array{page: int, per_page: int, total: int, last_page: int}
     */
    public static function meta(int $page, int $perPage, int $total): array
    {
        return [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => max(1, (int) ceil($total / max(1, $perPage))),
        ];
    }
}
