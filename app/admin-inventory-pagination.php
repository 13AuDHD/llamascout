<?php

declare(strict_types=1);

const ADMIN_INVENTORY_PAGE_SIZE = 150;

function admin_inventory_page(PDO $db, string $filteredFrom, array $params, mixed $requestedPage): array
{
    $stmt = $db->prepare('SELECT COUNT(*) ' . $filteredFrom);
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();
    $totalPages = max(1, (int) ceil($total / ADMIN_INVENTORY_PAGE_SIZE));
    $page = is_scalar($requestedPage) ? (int) $requestedPage : 1;
    $page = min($totalPages, max(1, $page));
    $offset = ($page - 1) * ADMIN_INVENTORY_PAGE_SIZE;
    return ['page' => $page, 'pages' => $totalPages, 'size' => ADMIN_INVENTORY_PAGE_SIZE, 'offset' => $offset, 'total' => $total];
}

function admin_inventory_page_url(string $path, array $filterQuery, int $page): string
{
    unset($filterQuery['page']);
    return $path . '?' . http_build_query($filterQuery + ['page' => $page], '', '&', PHP_QUERY_RFC3986);
}
