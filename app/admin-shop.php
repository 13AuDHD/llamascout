<?php

declare(strict_types=1);

function admin_shop_money(
    int $cents,
    string $currency = 'usd'
): string {
    $symbol = strtolower($currency) === 'usd'
        ? '$'
        : strtoupper($currency) . ' ';

    return $symbol .
        number_format(
            $cents / 100,
            2
        );
}

function admin_shop_image_url(
    ?string $src,
    string $siteUrl = 'https://llamascout.com'
): string {
    $src = trim((string) $src);

    if ($src === '') {
        return '';
    }

    if (
        preg_match(
            '#^https?://#i',
            $src
        )
    ) {
        return $src;
    }

    if (str_starts_with($src, '//')) {
        return 'https:' . $src;
    }

    return rtrim($siteUrl, '/') .
        '/' .
        ltrim($src, '/');
}

function admin_shop_products(PDO $db): array
{
    $stmt = $db->query(
        'SELECT
            p.*,
            COUNT(DISTINCT v.id) AS variant_count,
            SUM(
                CASE
                    WHEN v.is_active = 1
                        THEN 1
                    ELSE 0
                END
            ) AS active_variant_count,
            MIN(
                CASE
                    WHEN v.is_active = 1
                        THEN v.price_cents
                    ELSE NULL
                END
            ) AS min_price_cents,
            MAX(
                CASE
                    WHEN v.is_active = 1
                        THEN v.price_cents
                    ELSE NULL
                END
            ) AS max_price_cents
         FROM shop_products p
         LEFT JOIN shop_product_variants v
            ON v.product_id = p.id
         GROUP BY p.id
         ORDER BY
            p.is_featured DESC,
            p.sort_order ASC,
            p.name ASC,
            p.id ASC'
    );

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Catalog order includes active products and drafts, never archived items. */
function admin_shop_catalog_order_ids(PDO $db, bool $lock = false): array
{
    $sql = "SELECT id FROM shop_products WHERE status <> 'archived'
            ORDER BY is_featured DESC, sort_order ASC, name ASC, id ASC" . ($lock ? ' FOR UPDATE' : '');
    return array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN));
}

function admin_shop_catalog_order_token(array $ids): string
{
    return hash('sha256', implode(',', $ids));
}

/** Adjacent cards in the same visible status and featured group. */
function admin_shop_catalog_move_neighbors(array $products): array
{
    $neighbors = [];
    $previous = [];
    foreach ($products as $product) {
        $status = (string) $product['status'];
        if ($status === 'archived') continue;
        $id = (int) $product['id'];
        $group = $status . ':' . (int) $product['is_featured'];
        $neighbors[$id] = ['up' => $previous[$group] ?? null, 'down' => null];
        if (isset($previous[$group])) {
            $neighbors[$previous[$group]]['down'] = $id;
        }
        $previous[$group] = $id;
    }
    return $neighbors;
}

/** Move one card while retaining the positions of other groups. */
function admin_shop_catalog_moved_ids(array $products, int $productId, string $direction): array
{
    if (!in_array($direction, ['up', 'down'], true)) {
        throw new InvalidArgumentException('Choose a valid direction.');
    }
    $products = array_values(array_filter($products, static fn(array $product): bool => $product['status'] !== 'archived'));
    $neighbors = admin_shop_catalog_move_neighbors($products);
    $neighbor = $neighbors[$productId][$direction] ?? null;
    if ($neighbor === null) {
        throw new InvalidArgumentException('This product cannot move farther in that direction.');
    }
    $ids = array_map(static fn(array $product): int => (int) $product['id'], $products);
    $from = array_search($productId, $ids, true);
    $to = array_search($neighbor, $ids, true);
    [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
    return $ids;
}

function admin_shop_move_product(PDO $db, int $actorUserId, int $productId, string $direction, string $token): void
{
    $products = $db->query("SELECT id, status, is_featured FROM shop_products WHERE status <> 'archived'
        ORDER BY is_featured DESC, sort_order ASC, name ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $ids = admin_shop_catalog_moved_ids($products, $productId, $direction);
    admin_shop_reorder_products($db, $actorUserId, $ids, $token);
}

function admin_shop_reorder_products(PDO $db, int $actorUserId, array $submitted, string $token): void
{
    if ($actorUserId < 1 || $db->inTransaction()) {
        throw new InvalidArgumentException('Invalid catalog order request.');
    }
    $ids = [];
    foreach ($submitted as $id) {
        if ((!is_int($id) && !is_string($id)) || !ctype_digit((string) $id) || (int) $id < 1) {
            throw new InvalidArgumentException('Invalid product selection.');
        }
        $ids[] = (int) $id;
    }
    $db->beginTransaction();
    try {
        $current = admin_shop_catalog_order_ids($db, true);
        $expected = $current;
        $actual = $ids;
        sort($expected, SORT_NUMERIC);
        sort($actual, SORT_NUMERIC);
        if (!hash_equals(admin_shop_catalog_order_token($current), $token) || $expected !== $actual) {
            throw new InvalidArgumentException('The catalog changed. Review the current order and try again.');
        }
        // Featured products remain first, as on the public Shop.
        $featuredCount = (int) $db->query("SELECT COUNT(*) FROM shop_products WHERE status <> 'archived' AND is_featured = 1")->fetchColumn();
        $currentFeatured = array_slice($current, 0, $featuredCount);
        $newFeatured = array_slice($ids, 0, $featuredCount);
        sort($currentFeatured, SORT_NUMERIC);
        sort($newFeatured, SORT_NUMERIC);
        if ($currentFeatured !== $newFeatured) {
            throw new InvalidArgumentException('Featured products must stay before regular products.');
        }
        if ($ids !== $current) {
            $update = $db->prepare('UPDATE shop_products SET sort_order = ? WHERE id = ?');
            foreach ($ids as $position => $id) {
                $update->execute([$position + 1, $id]);
            }
            admin_users_audit($db, $actorUserId, null, 'shop.catalog_reordered', 'Reordered shop products.',
                ['before' => $current, 'after' => $ids]);
        }
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) $db->rollBack();
        throw $exception;
    }
}

function admin_shop_product(
    PDO $db,
    int $productId
): ?array {
    $stmt = $db->prepare(
        'SELECT *
         FROM shop_products
         WHERE id = ?
         LIMIT 1'
    );

    $stmt->execute([$productId]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function admin_shop_product_images(
    PDO $db,
    int $productId
): array {
    $stmt = $db->prepare(
        'SELECT *
         FROM shop_product_images
         WHERE product_id = ?
         ORDER BY
            is_primary DESC,
            sort_order ASC,
            id ASC'
    );

    $stmt->execute([$productId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function admin_shop_product_options(
    PDO $db,
    int $productId
): array {
    $stmt = $db->prepare(
        'SELECT *
         FROM shop_product_options
         WHERE product_id = ?
         ORDER BY
            option_position ASC,
            id ASC'
    );

    $stmt->execute([$productId]);

    $options =
        $stmt->fetchAll(PDO::FETCH_ASSOC)
        ?: [];

    if (!$options) {
        return [];
    }

    $valueStmt = $db->prepare(
        'SELECT *
         FROM shop_product_option_values
         WHERE option_id = ?
         ORDER BY
            sort_order ASC,
            id ASC'
    );

    foreach ($options as &$option) {
        $valueStmt->execute([
            (int) $option['id'],
        ]);

        $option['values'] =
            $valueStmt->fetchAll(
                PDO::FETCH_ASSOC
            ) ?: [];
    }

    unset($option);

    return $options;
}

function admin_shop_normalize_option_values(
    string $raw
): array {
    $parts =
        preg_split(
            '/[\r\n,]+/',
            $raw
        ) ?: [];

    $values = [];
    $seen = [];

    foreach ($parts as $part) {
        $value =
            trim((string) $part);

        if ($value === '') {
            continue;
        }

        if (mb_strlen($value) > 150) {
            throw new RuntimeException(
                'Option values must be 150 characters or fewer.'
            );
        }

        $key =
            mb_strtolower($value);

        if (isset($seen[$key])) {
            continue;
        }

        $seen[$key] = true;
        $values[] = $value;
    }

    if (count($values) > 50) {
        throw new RuntimeException(
            'Each option can contain at most 50 values.'
        );
    }

    return $values;
}

function admin_shop_save_options(
    PDO $db,
    int $actorUserId,
    int $productId,
    array $data
): void {
    $product =
        admin_shop_product(
            $db,
            $productId
        );

    if (!$product) {
        throw new RuntimeException(
            'Product not found.'
        );
    }

    $submitted = [];

    for ($position = 1; $position <= 3; $position++) {
        $name =
            trim(
                (string) (
                    $data['option_name'][$position]
                    ?? ''
                )
            );

        $rawValues =
            (string) (
                $data['option_values'][$position]
                ?? ''
            );

        $values =
            admin_shop_normalize_option_values(
                $rawValues
            );

        if ($name === '' && !$values) {
            continue;
        }

        if ($name === '') {
            throw new RuntimeException(
                'Every option with values needs an option name.'
            );
        }

        if (mb_strlen($name) > 100) {
            throw new RuntimeException(
                'Option names must be 100 characters or fewer.'
            );
        }

        if (!$values) {
            throw new RuntimeException(
                'Option "' .
                $name .
                '" needs at least one value.'
            );
        }

        $submitted[$position] = [
            'name' => $name,
            'values' => $values,
        ];
    }

    if ($submitted) {
        $positions =
            array_keys($submitted);

        $expected =
            range(
                1,
                count($positions)
            );

        if ($positions !== $expected) {
            throw new RuntimeException(
                'Product options must use positions 1, 2, and 3 in order without gaps.'
            );
        }
    }

    $variants =
        admin_shop_product_variants(
            $db,
            $productId
        );

    $existing =
        admin_shop_product_options(
            $db,
            $productId
        );

    $existingByPosition = [];

    foreach ($existing as $option) {
        $existingByPosition[
            (int) $option['option_position']
        ] = $option;
    }

    $db->beginTransaction();

    try {
        if (!$variants) {
            $delete =
                $db->prepare(
                    'DELETE FROM shop_product_options
                     WHERE product_id = ?'
                );

            $delete->execute([$productId]);

            $insertOption =
                $db->prepare(
                    'INSERT INTO shop_product_options (
                        product_id,
                        option_position,
                        option_name
                     ) VALUES (?, ?, ?)'
                );

            $insertValue =
                $db->prepare(
                    'INSERT INTO shop_product_option_values (
                        option_id,
                        option_value,
                        sort_order
                     ) VALUES (?, ?, ?)'
                );

            foreach (
                $submitted
                as $position => $option
            ) {
                $insertOption->execute([
                    $productId,
                    $position,
                    $option['name'],
                ]);

                $optionId =
                    (int) $db->lastInsertId();

                foreach (
                    $option['values']
                    as $sortOrder => $value
                ) {
                    $insertValue->execute([
                        $optionId,
                        $value,
                        $sortOrder,
                    ]);
                }
            }
        } else {
            if (
                count($submitted)
                !== count($existing)
            ) {
                throw new RuntimeException(
                    'Once variants exist, option groups cannot be added or removed. You can still add new values to the existing options.'
                );
            }

            foreach (
                $submitted
                as $position => $option
            ) {
                $existingOption =
                    $existingByPosition[$position]
                    ?? null;

                if (!$existingOption) {
                    throw new RuntimeException(
                        'The existing option structure no longer matches this product.'
                    );
                }

                if (
                    mb_strtolower(
                        trim(
                            (string) $existingOption['option_name']
                        )
                    )
                    !==
                    mb_strtolower(
                        $option['name']
                    )
                ) {
                    throw new InvalidArgumentException(
                        'Option names cannot be renamed after variants exist. Existing orders and variant combinations depend on them.'
                    );
                }

                $known = [];

                foreach (
                    $existingOption['values']
                    as $valueRow
                ) {
                    $known[
                        mb_strtolower(
                            trim(
                                (string) $valueRow['option_value']
                            )
                        )
                    ] = true;
                }

                $insertValue =
                    $db->prepare(
                        'INSERT INTO shop_product_option_values (
                            option_id,
                            option_value,
                            sort_order
                         ) VALUES (?, ?, ?)'
                    );

                $nextSort =
                    count(
                        $existingOption['values']
                    );

                foreach (
                    $option['values']
                    as $value
                ) {
                    $key =
                        mb_strtolower($value);

                    if (isset($known[$key])) {
                        continue;
                    }

                    $insertValue->execute([
                        (int) $existingOption['id'],
                        $value,
                        $nextSort++,
                    ]);

                    $known[$key] = true;
                }
            }
        }

        admin_users_audit(
            $db,
            $actorUserId,
            null,
            'shop.product_options_updated',
            'Updated product options for "' .
                (string) $product['name'] .
                '".',
            [
                'product_id' => $productId,
                'option_count' =>
                    count($submitted),
            ]
        );

        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $exception;
    }
}

function admin_shop_sku_piece(
    string $value
): string {
    $value =
        strtoupper($value);

    $value =
        preg_replace(
            '/[^A-Z0-9]+/',
            '-',
            $value
        ) ?? '';

    return trim($value, '-');
}

function admin_shop_unique_sku(
    PDO $db,
    string $base
): string {
    $base =
        admin_shop_sku_piece($base);

    if ($base === '') {
        $base = 'LS-PRODUCT';
    }

    $base =
        substr(
            $base,
            0,
            105
        );

    $candidate = $base;
    $suffix = 2;

    $stmt =
        $db->prepare(
            'SELECT id
             FROM shop_product_variants
             WHERE sku = ?
             LIMIT 1'
        );

    while (true) {
        $stmt->execute([$candidate]);

        if (!$stmt->fetchColumn()) {
            return $candidate;
        }

        $candidate =
            substr(
                $base,
                0,
                110
            )
            . '-'
            . $suffix;

        $suffix++;
    }
}

function admin_shop_cartesian_product(
    array $sets
): array {
    if (!$sets) {
        return [[]];
    }

    $results = [[]];

    foreach ($sets as $set) {
        $next = [];

        foreach ($results as $result) {
            foreach ($set as $value) {
                $next[] =
                    array_merge(
                        $result,
                        [$value]
                    );
            }
        }

        $results = $next;

        if (count($results) > 250) {
            throw new RuntimeException(
                'This option setup would create more than 250 variants. Reduce the number of option values.'
            );
        }
    }

    return $results;
}

function admin_shop_existing_variant_keys(
    PDO $db,
    int $productId
): array {
    $stmt = $db->prepare(
        'SELECT
            vv.variant_id,
            o.option_position,
            vv.option_value_id
         FROM shop_product_variant_values vv
         INNER JOIN shop_product_options o
            ON o.id = vv.option_id
         INNER JOIN shop_product_variants v
            ON v.id = vv.variant_id
         WHERE v.product_id = ?
         ORDER BY
            vv.variant_id ASC,
            o.option_position ASC'
    );

    $stmt->execute([$productId]);

    $byVariant = [];

    foreach (
        $stmt->fetchAll(PDO::FETCH_ASSOC)
        ?: []
        as $row
    ) {
        $byVariant[
            (int) $row['variant_id']
        ][
            (int) $row['option_position']
        ] =
            (int) $row['option_value_id'];
    }

    $keys = [];

    foreach ($byVariant as $values) {
        ksort($values);

        $keys[
            implode(
                ':',
                array_values($values)
            )
        ] = true;
    }

    return $keys;
}

function admin_shop_fulfillment_providers(): array
{
    return [
        '' => 'None / not applicable',
        'llama_scout' => 'Llama Scout Fulfillment',
        'printful' => 'Printful',
        'printify' => 'Printify',
        'other' => 'Other / External',
    ];
}

function admin_shop_normalize_provider(?string $value): string
{
    $value = strtolower(trim((string) $value));
    $aliases = [
        'manual' => 'llama_scout',
        'llama scout' => 'llama_scout',
        'llama_scout' => 'llama_scout',
        'in-house' => 'llama_scout',
        'in house' => 'llama_scout',
        'printful' => 'printful',
        'printify' => 'printify',
        'external' => 'other',
        'other' => 'other',
        '' => '',
    ];
    return $aliases[$value] ?? '';
}

function admin_shop_tracking_carriers(): array
{
    return [
        '' => 'Not assigned',
        'usps' => 'USPS',
        'ups' => 'UPS',
        'fedex' => 'FedEx',
        'dhl' => 'DHL Express',
        'dhl_ecommerce' => 'DHL eCommerce',
        'ontrac' => 'OnTrac',
        'other' => 'Other carrier',
    ];
}

function admin_shop_normalize_tracking_carrier(?string $value): string
{
    $value = strtolower(trim((string) $value));

    $aliases = [
        '' => '',
        'usps' => 'usps',
        'united states postal service' => 'usps',
        'ups' => 'ups',
        'fedex' => 'fedex',
        'fed ex' => 'fedex',
        'dhl' => 'dhl',
        'dhl express' => 'dhl',
        'dhl_ecommerce' => 'dhl_ecommerce',
        'dhl ecommerce' => 'dhl_ecommerce',
        'dhl e-commerce' => 'dhl_ecommerce',
        'ontrac' => 'ontrac',
        'other' => 'other',
    ];

    return $aliases[$value] ?? '';
}

function admin_shop_tracking_url(
    ?string $carrier,
    ?string $trackingNumber
): ?string {
    $carrier = admin_shop_normalize_tracking_carrier($carrier);
    $trackingNumber = trim((string) $trackingNumber);

    if ($carrier === '' || $trackingNumber === '') {
        return null;
    }

    $encoded = rawurlencode($trackingNumber);

    return match ($carrier) {
        'usps' => 'https://tools.usps.com/go/TrackConfirmAction?tLabels=' . $encoded,
        'ups' => 'https://www.ups.com/track?loc=en_US&tracknum=' . $encoded,
        'fedex' => 'https://www.fedex.com/fedextrack/?trknbr=' . $encoded,
        'dhl' => 'https://www.dhl.com/us-en/home/tracking.html?tracking-id=' . $encoded,
        'dhl_ecommerce' => 'https://webtrack.dhlglobalmail.com/?trackingnumber=' . $encoded,
        'ontrac' => 'https://www.ontrac.com/tracking/?number=' . $encoded,
        default => null,
    };
}

function admin_shop_fulfillment_provider_label(?string $provider): string
{
    $provider = admin_shop_normalize_provider($provider);
    $providers = admin_shop_fulfillment_providers();

    return $providers[$provider] ?? 'Not assigned';
}

function admin_shop_tracking_carrier_label(?string $carrier): string
{
    $carrier = admin_shop_normalize_tracking_carrier($carrier);
    $carriers = admin_shop_tracking_carriers();

    return $carriers[$carrier] ?? 'Not assigned';
}

function admin_shop_ensure_variant_sort_sequence(PDO $db, int $productId): void
{
    $stmt = $db->prepare(
        'SELECT id, sort_order
         FROM shop_product_variants
         WHERE product_id = ?
         ORDER BY sort_order ASC, id ASC'
    );
    $stmt->execute([$productId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    if (!$rows) {
        return;
    }

    $needs = false;
    foreach ($rows as $index => $row) {
        if ((int) $row['sort_order'] !== $index + 1) {
            $needs = true;
            break;
        }
    }

    if (!$needs) {
        return;
    }

    $update = $db->prepare(
        'UPDATE shop_product_variants SET sort_order = ? WHERE id = ?'
    );
    foreach ($rows as $index => $row) {
        $update->execute([$index + 1, (int) $row['id']]);
    }
}

function admin_shop_apply_variant_defaults(
    PDO $db,
    int $actorUserId,
    int $productId,
    array $data
): int {
    $variants = admin_shop_product_variants($db, $productId);
    if (!$variants) {
        return 0;
    }

    $apply = is_array($data['apply'] ?? null) ? $data['apply'] : [];
    $hasAny = false;
    foreach ($apply as $enabled) {
        if ((string) $enabled !== '') {
            $hasAny = true;
            break;
        }
    }

    if (!$hasAny && empty($data['resequence_sort'])) {
        throw new RuntimeException('Choose at least one default to apply.');
    }

    $providers = admin_shop_fulfillment_providers();
    $changed = 0;

    $db->beginTransaction();
    try {
        foreach ($variants as $variant) {
            $updateData = [
                'sku' => (string) $variant['sku'],
                'price' => number_format(((int) $variant['price_cents']) / 100, 2, '.', ''),
                'compare_at_price' => $variant['compare_at_price_cents'] !== null
                    ? number_format(((int) $variant['compare_at_price_cents']) / 100, 2, '.', '')
                    : '',
                'inventory_quantity' => (int) $variant['inventory_quantity'],
                'fulfillment_type' => (string) $variant['fulfillment_type'],
                'fulfillment_provider' => admin_shop_normalize_provider((string) ($variant['fulfillment_provider'] ?? '')),
                'fulfillment_product_id' => (string) ($variant['fulfillment_product_id'] ?? ''),
                'fulfillment_variant_id' => (string) ($variant['fulfillment_variant_id'] ?? ''),
                'sort_order' => (int) $variant['sort_order'],
            ];
            if ((int) $variant['is_active'] === 1) $updateData['is_active'] = '1';
            if ((int) $variant['track_inventory'] === 1) $updateData['track_inventory'] = '1';
            if ((int) $variant['allow_backorder'] === 1) $updateData['allow_backorder'] = '1';

            $meta = admin_shop_variant_storefront_meta($variant);
            $updateData['availability_mode'] = $meta['availability_mode'];
            $updateData['inventory_mode'] = $meta['inventory_mode'];
            $updateData['low_stock_threshold'] = $meta['low_stock_threshold'];
            $updateData['max_per_order'] = $meta['max_per_order'];

            if (isset($apply['price'])) $updateData['price'] = (string) ($data['default_price'] ?? '');
            if (isset($apply['compare_at_price'])) $updateData['compare_at_price'] = (string) ($data['default_compare_at_price'] ?? '');
            if (isset($apply['inventory_quantity'])) $updateData['inventory_quantity'] = (int) ($data['default_inventory_quantity'] ?? 0);
            if (isset($apply['inventory_mode'])) $updateData['inventory_mode'] = (string) ($data['default_inventory_mode'] ?? 'untracked');
            if (isset($apply['availability_mode'])) $updateData['availability_mode'] = (string) ($data['default_availability_mode'] ?? 'standard');
            if (isset($apply['low_stock_threshold'])) $updateData['low_stock_threshold'] = (int) ($data['default_low_stock_threshold'] ?? 5);
            if (isset($apply['max_per_order'])) $updateData['max_per_order'] = (int) ($data['default_max_per_order'] ?? 0);
            if (isset($apply['fulfillment_type'])) $updateData['fulfillment_type'] = (string) ($data['default_fulfillment_type'] ?? 'manual');
            if (isset($apply['fulfillment_provider'])) {
                $provider = admin_shop_normalize_provider((string) ($data['default_fulfillment_provider'] ?? ''));
                if (!array_key_exists($provider, $providers)) throw new RuntimeException('Invalid fulfillment provider.');
                $updateData['fulfillment_provider'] = $provider;
            }
            if (isset($apply['fulfillment_product_id'])) $updateData['fulfillment_product_id'] = (string) ($data['default_fulfillment_product_id'] ?? '');
            if (isset($apply['fulfillment_variant_id'])) $updateData['fulfillment_variant_id'] = (string) ($data['default_fulfillment_variant_id'] ?? '');

            if (isset($apply['is_active'])) {
                unset($updateData['is_active']);
                if ((string) ($data['default_is_active'] ?? '0') === '1') $updateData['is_active'] = '1';
            }
            if (isset($apply['track_inventory'])) {
                unset($updateData['track_inventory']);
                if ((string) ($data['default_track_inventory_value'] ?? '0') === '1') $updateData['track_inventory'] = '1';
            }
            if (isset($apply['allow_backorder'])) {
                unset($updateData['allow_backorder']);
                if ((string) ($data['default_allow_backorder_value'] ?? '0') === '1') $updateData['allow_backorder'] = '1';
            }

            admin_shop_save_variant($db, $actorUserId, (int) $variant['id'], $updateData);
            $changed++;
        }

        if (!empty($data['resequence_sort'])) {
            admin_shop_ensure_variant_sort_sequence($db, $productId);
        }

        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) $db->rollBack();
        throw $exception;
    }

    return $changed;
}

function admin_shop_generate_variants(
    PDO $db,
    int $actorUserId,
    int $productId,
    array $data
): int {
    $product =
        admin_shop_product(
            $db,
            $productId
        );

    if (!$product) {
        throw new RuntimeException(
            'Product not found.'
        );
    }

    $priceRaw =
        trim(
            (string) (
                $data['default_price']
                ?? ''
            )
        );

    if (
        $priceRaw === ''
        || !is_numeric($priceRaw)
        || (float) $priceRaw < 0
    ) {
        throw new RuntimeException(
            'Enter a valid default price before generating variants.'
        );
    }

    $priceCents =
        (int) round(
            ((float) $priceRaw)
            * 100
        );

    $inventoryQuantity =
        (int) (
            $data['default_inventory']
            ?? 0
        );

    $inventoryMode =
        strtolower(
            trim(
                (string) (
                    $data['default_inventory_mode']
                    ?? 'untracked'
                )
            )
        );

    if (
        !in_array(
            $inventoryMode,
            ['untracked', 'tracked', 'backorder', 'preorder'],
            true
        )
    ) {
        throw new InvalidArgumentException(
            'Choose a valid inventory and selling mode.'
        );
    }

    $trackInventory =
        in_array(
            $inventoryMode,
            ['tracked', 'backorder'],
            true
        )
            ? 1
            : 0;

    $allowBackorder =
        $inventoryMode === 'backorder'
            ? 1
            : 0;

    $availabilityMode =
        $inventoryMode === 'preorder'
            ? 'preorder'
            : 'standard';

    $fulfillmentData = json_encode(
        [
            'storefront_availability' => $availabilityMode,
            'low_stock_threshold' => 5,
            'max_per_order' => 0,
        ],
        JSON_UNESCAPED_SLASHES
    );

    if ($fulfillmentData === false) {
        throw new RuntimeException(
            'Variant storefront settings could not be prepared.'
        );
    }

    $fulfillmentType =
        trim(
            (string) (
                $data['default_fulfillment_type']
                ?? 'manual'
            )
        );

    if (
        !in_array(
            $fulfillmentType,
            [
                'manual',
                'provider',
                'digital',
            ],
            true
        )
    ) {
        throw new RuntimeException(
            'Invalid fulfillment type.'
        );
    }

    $fulfillmentProvider = admin_shop_normalize_provider(
        (string) ($data['default_fulfillment_provider'] ?? '')
    );

    if (!array_key_exists($fulfillmentProvider, admin_shop_fulfillment_providers())) {
        throw new RuntimeException('Invalid fulfillment provider.');
    }

    $skuPrefix =
        trim(
            (string) (
                $data['sku_prefix']
                ?? ''
            )
        );

    if ($skuPrefix === '') {
        $skuPrefix =
            'LS-' .
            admin_shop_sku_piece(
                (string) $product['slug']
            );
    }

    $options =
        admin_shop_product_options(
            $db,
            $productId
        );

    $sets = [];

    foreach ($options as $option) {
        if (empty($option['values'])) {
            throw new RuntimeException(
                'Every option needs at least one value before variants can be generated.'
            );
        }

        $sets[] =
            $option['values'];
    }

    $combinations =
        admin_shop_cartesian_product(
            $sets
        );

    $existingKeys =
        admin_shop_existing_variant_keys(
            $db,
            $productId
        );

    $existingVariants =
        admin_shop_product_variants(
            $db,
            $productId
        );

    $hasDefault =
        !$options
        && !empty($existingVariants);

    if ($hasDefault) {
        return 0;
    }

    $insertVariant =
        $db->prepare(
            'INSERT INTO shop_product_variants (
                product_id,
                sku,
                name,
                option_one_name,
                option_one_value,
                option_two_name,
                option_two_value,
                option_three_name,
                option_three_value,
                price_cents,
                currency,
                track_inventory,
                inventory_quantity,
                allow_backorder,
                fulfillment_type,
                fulfillment_provider,
                fulfillment_data,
                is_active,
                sort_order
             ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?,
                ?, "usd", ?, ?, ?, ?, ?, ?, 1, ?
             )'
        );

    $insertLink =
        $db->prepare(
            'INSERT INTO shop_product_variant_values (
                variant_id,
                option_id,
                option_value_id,
                sort_order
             ) VALUES (?, ?, ?, ?)'
        );

    $count = 0;

    admin_shop_ensure_variant_sort_sequence($db, $productId);

    $sortStmt =
        $db->prepare(
            'SELECT COALESCE(
                MAX(sort_order),
                0
             )
             FROM shop_product_variants
             WHERE product_id = ?'
        );

    $sortStmt->execute([$productId]);

    $nextSort =
        (int) $sortStmt->fetchColumn()
        + 1;

    $db->beginTransaction();

    try {
        foreach ($combinations as $combo) {
            if ($options) {
                $ids =
                    array_map(
                        static fn(array $value): int =>
                            (int) $value['id'],
                        $combo
                    );

                $key =
                    implode(':', $ids);

                if (isset($existingKeys[$key])) {
                    continue;
                }
            }

            $valueNames =
                array_map(
                    static fn(array $value): string =>
                        (string) $value['option_value'],
                    $combo
                );

            $variantName =
                $valueNames
                    ? implode(' / ', $valueNames)
                    : 'Default';

            $skuParts = [$skuPrefix];

            foreach ($valueNames as $valueName) {
                $piece =
                    admin_shop_sku_piece(
                        $valueName
                    );

                if ($piece !== '') {
                    $skuParts[] = $piece;
                }
            }

            $sku =
                admin_shop_unique_sku(
                    $db,
                    implode('-', $skuParts)
                );

            $slot = [];

            for ($i = 0; $i < 3; $i++) {
                $slot[$i] = [
                    'name' =>
                        isset($options[$i])
                            ? (string) $options[$i]['option_name']
                            : null,
                    'value' =>
                        isset($combo[$i])
                            ? (string) $combo[$i]['option_value']
                            : null,
                ];
            }

            $insertVariant->execute([
                $productId,
                $sku,
                $variantName,
                $slot[0]['name'],
                $slot[0]['value'],
                $slot[1]['name'],
                $slot[1]['value'],
                $slot[2]['name'],
                $slot[2]['value'],
                $priceCents,
                $trackInventory,
                $inventoryQuantity,
                $allowBackorder,
                $fulfillmentType,
                $fulfillmentProvider !== ''
                    ? $fulfillmentProvider
                    : null,
                $fulfillmentData,
                $nextSort++,
            ]);

            $variantId =
                (int) $db->lastInsertId();

            foreach ($combo as $index => $value) {
                $insertLink->execute([
                    $variantId,
                    (int) $options[$index]['id'],
                    (int) $value['id'],
                    $index,
                ]);
            }

            $count++;
        }

        admin_users_audit(
            $db,
            $actorUserId,
            null,
            'shop.variants_generated',
            'Generated ' .
                $count .
                ' product variant' .
                ($count === 1 ? '' : 's') .
                ' for "' .
                (string) $product['name'] .
                '".',
            [
                'product_id' => $productId,
                'created_count' => $count,
            ]
        );

        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $exception;
    }

    return $count;
}

function admin_shop_product_variants(
    PDO $db,
    int $productId
): array {
    $stmt = $db->prepare(
        'SELECT *
         FROM shop_product_variants
         WHERE product_id = ?
         ORDER BY
            sort_order ASC,
            id ASC'
    );

    $stmt->execute([$productId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function admin_shop_slugify(
    string $name
): string {
    $value = trim($name);

    if (
        function_exists('iconv')
        && $value !== ''
    ) {
        $converted = @iconv(
            'UTF-8',
            'ASCII//TRANSLIT//IGNORE',
            $value
        );

        if (is_string($converted)) {
            $value = $converted;
        }
    }

    $value = strtolower($value);

    $value = preg_replace(
        '/[^a-z0-9]+/',
        '-',
        $value
    ) ?? '';

    $value = trim($value, '-');

    return $value !== ''
        ? $value
        : 'product';
}

function admin_shop_unique_slug(
    PDO $db,
    string $name
): string {
    $base = admin_shop_slugify($name);
    $slug = $base;
    $suffix = 2;

    while (true) {
        $stmt = $db->prepare(
            'SELECT id
             FROM shop_products
             WHERE slug = ?
             LIMIT 1'
        );

        $stmt->execute([$slug]);

        if (!$stmt->fetchColumn()) {
            return $slug;
        }

        $slug =
            $base .
            '-' .
            $suffix;

        $suffix++;
    }
}

function admin_shop_create_product(
    PDO $db,
    int $actorUserId,
    array $data
): int {
    $name = trim(
        (string) ($data['name'] ?? '')
    );

    $productType = trim(
        (string) ($data['product_type'] ?? '')
    );

    $requiresShipping =
        isset($data['requires_shipping'])
            ? 1
            : 0;

    if ($name === '') {
        throw new RuntimeException(
            'Product name is required.'
        );
    }

    $slug =
        admin_shop_unique_slug(
            $db,
            $name
        );

    $nextSortOrder = (int) $db->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM shop_products')->fetchColumn();

    $stmt = $db->prepare(
        'INSERT INTO shop_products (
            slug,
            name,
            status,
            product_type,
            requires_shipping,
            sort_order
         ) VALUES (
            ?, ?, "draft", ?, ?, ?
         )'
    );

    $stmt->execute([
        $slug,
        $name,
        $productType !== ''
            ? $productType
            : null,
        $requiresShipping,
        $nextSortOrder,
    ]);

    $productId =
        (int) $db->lastInsertId();

    admin_users_audit(
        $db,
        $actorUserId,
        null,
        'shop.product_created',
        'Created draft shop product "' .
            $name .
            '".',
        [
            'product_id' => $productId,
            'slug' => $slug,
        ]
    );

    return $productId;
}

function admin_shop_save_product(
    PDO $db,
    int $actorUserId,
    int $productId,
    array $data
): void {
    $product = admin_shop_product(
        $db,
        $productId
    );

    if (!$product) {
        throw new RuntimeException(
            'Product not found.'
        );
    }

    $name = trim(
        (string) ($data['name'] ?? '')
    );

    $shortDescription = trim(
        (string) ($data['short_description'] ?? '')
    );

    $description = trim(
        (string) ($data['description'] ?? '')
    );

    $productType = trim(
        (string) ($data['product_type'] ?? '')
    );

    $status = trim(
        (string) ($data['status'] ?? 'draft')
    );

    $isFeatured =
        isset($data['is_featured'])
            ? 1
            : 0;

    $requiresShipping =
        isset($data['requires_shipping'])
            ? 1
            : 0;

    if ($name === '') {
        throw new RuntimeException(
            'Product name is required.'
        );
    }

    if (
        !in_array(
            $status,
            ['draft','active','archived'],
            true
        )
    ) {
        throw new RuntimeException(
            'Invalid product status.'
        );
    }

    $stmt = $db->prepare(
        'UPDATE shop_products
         SET
            name = ?,
            short_description = ?,
            description = ?,
            status = ?,
            product_type = ?,
            is_featured = ?,
            requires_shipping = ?
         WHERE id = ?'
    );

    $stmt->execute([
        $name,
        $shortDescription !== ''
            ? $shortDescription
            : null,
        $description !== ''
            ? $description
            : null,
        $status,
        $productType !== ''
            ? $productType
            : null,
        $isFeatured,
        $requiresShipping,
        $productId,
    ]);

    admin_users_audit(
        $db,
        $actorUserId,
        null,
        'shop.product_updated',
        'Updated shop product "' .
            $name .
            '".',
        [
            'product_id' => $productId,
            'before' => [
                'name' => $product['name'],
                'slug' => $product['slug'],
                'status' => $product['status'],
            ],
            'after' => [
                'name' => $name,
                'slug' => $product['slug'],
                'status' => $status,
            ],
        ]
    );
}

function admin_shop_variant_storefront_meta(
    array $variant
): array {
    $data = [];

    $raw =
        $variant['fulfillment_data']
        ?? null;

    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);

        if (is_array($decoded)) {
            $data = $decoded;
        }
    } elseif (is_array($raw)) {
        $data = $raw;
    }

    $availability =
        strtolower(
            trim(
                (string) (
                    $data['storefront_availability']
                    ?? 'standard'
                )
            )
        );

    if (!in_array($availability, ['standard', 'preorder'], true)) {
        $availability = 'standard';
    }

    $trackInventory = (int) ($variant['track_inventory'] ?? 0) === 1;
    $allowBackorder = (int) ($variant['allow_backorder'] ?? 0) === 1;

    $inventoryMode = match (true) {
        $availability === 'preorder' => 'preorder',
        !$trackInventory => 'untracked',
        $allowBackorder => 'backorder',
        default => 'tracked',
    };

    return [
        'availability_mode' => $availability,
        'inventory_mode' => $inventoryMode,
        'low_stock_threshold' =>
            max(
                0,
                (int) (
                    $data['low_stock_threshold']
                    ?? 5
                )
            ),
        'max_per_order' =>
            max(
                0,
                min(
                    20,
                    (int) (
                        $data['max_per_order']
                        ?? 0
                    )
                )
            ),
    ];
}

function admin_shop_photo_criteria(
    array $image
): array {
    $optionName = trim((string) ($image['option_name'] ?? ''));
    $optionValue = trim((string) ($image['option_value'] ?? ''));

    if ($optionName === '' || $optionValue === '') {
        return [];
    }

    if ($optionName === '__criteria__') {
        $decoded = json_decode($optionValue, true);

        if (!is_array($decoded)) {
            return [];
        }

        $criteria = [];

        foreach ($decoded as $name => $values) {
            $name = trim((string) $name);

            if ($name === '') {
                continue;
            }

            if (!is_array($values)) {
                $values = [$values];
            }

            $clean = [];

            foreach ($values as $value) {
                $value = trim((string) $value);

                if ($value !== '') {
                    $clean[$value] = $value;
                }
            }

            if ($clean) {
                $criteria[$name] = array_values($clean);
            }
        }

        return $criteria;
    }

    if ($optionName === '__variant__') {
        return [
            '__variant__' => [$optionValue],
        ];
    }

    return [
        $optionName => [$optionValue],
    ];
}

function admin_shop_assign_product_photo(
    PDO $db,
    int $actorUserId,
    int $productId,
    int $imageId,
    array $submittedCriteria
): void {
    $imageCheck = $db->prepare(
        'SELECT id
         FROM shop_product_images
         WHERE id = ?
           AND product_id = ?
         LIMIT 1'
    );

    $imageCheck->execute([
        $imageId,
        $productId,
    ]);

    if ((int) $imageCheck->fetchColumn() < 1) {
        throw new RuntimeException('Product photo not found.');
    }

    $productOptions = admin_shop_product_options(
        $db,
        $productId
    );

    $allowed = [];

    foreach ($productOptions as $option) {
        $name = trim((string) ($option['option_name'] ?? ''));

        if ($name === '') {
            continue;
        }

        $allowed[$name] = [];

        foreach (($option['values'] ?? []) as $valueRow) {
            $value = trim((string) ($valueRow['option_value'] ?? ''));

            if ($value !== '') {
                $allowed[$name][$value] = true;
            }
        }
    }

    $criteria = [];

    foreach ($allowed as $name => $allowedValues) {
        $values = $submittedCriteria[$name] ?? [];

        if (!is_array($values)) {
            $values = [$values];
        }

        $clean = [];

        foreach ($values as $value) {
            $value = trim((string) $value);

            if ($value !== '' && isset($allowedValues[$value])) {
                $clean[$value] = $value;
            }
        }

        if ($clean) {
            $criteria[$name] = array_values($clean);
        }
    }

    $optionName = null;
    $optionValue = null;

    if ($criteria) {
        $optionName = '__criteria__';
        $optionValue = json_encode(
            $criteria,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        if ($optionValue === false) {
            throw new RuntimeException(
                'The photo criteria could not be saved.'
            );
        }
    }

    $update = $db->prepare(
        'UPDATE shop_product_images
         SET
            option_name = ?,
            option_value = ?
         WHERE id = ?
           AND product_id = ?'
    );

    $update->execute([
        $optionName,
        $optionValue,
        $imageId,
        $productId,
    ]);

    if (function_exists('admin_users_audit')) {
        admin_users_audit(
            $db,
            $actorUserId,
            null,
            'shop.photo_assignment_updated',
            'Updated shop product photo criteria.',
            [
                'product_id' => $productId,
                'image_id' => $imageId,
                'criteria' => $criteria,
            ]
        );
    }
}

function admin_shop_save_variant(
    PDO $db,
    int $actorUserId,
    int $variantId,
    array $data
): void {
    $stmt = $db->prepare(
        'SELECT *
         FROM shop_product_variants
         WHERE id = ?
         LIMIT 1'
    );

    $stmt->execute([$variantId]);

    $variant =
        $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$variant) {
        throw new RuntimeException(
            'Variant not found.'
        );
    }

    $sku =
        trim(
            (string) (
                $data['sku']
                ?? $variant['sku']
            )
        );

    if ($sku === '') {
        throw new RuntimeException(
            'Variant SKU is required.'
        );
    }

    if (mb_strlen($sku) > 120) {
        throw new RuntimeException(
            'Variant SKU must be 120 characters or fewer.'
        );
    }

    $dupe =
        $db->prepare(
            'SELECT id
             FROM shop_product_variants
             WHERE sku = ?
               AND id <> ?
             LIMIT 1'
        );

    $dupe->execute([
        $sku,
        $variantId,
    ]);

    if ($dupe->fetchColumn()) {
        throw new RuntimeException(
            'Another variant already uses that SKU.'
        );
    }

    $priceRaw =
        trim(
            (string) (
                $data['price']
                ?? ''
            )
        );

    if (
        $priceRaw === ''
        || !is_numeric($priceRaw)
        || (float) $priceRaw < 0
    ) {
        throw new RuntimeException(
            'Enter a valid variant price.'
        );
    }

    $priceCents =
        (int) round(
            ((float) $priceRaw)
            * 100
        );

    $compareRaw =
        trim(
            (string) (
                $data['compare_at_price']
                ?? ''
            )
        );

    $compareCents =
        $compareRaw !== ''
            ? max(
                0,
                (int) round(
                    ((float) $compareRaw)
                    * 100
                )
            )
            : null;

    $inventoryQuantity =
        (int) (
            $data['inventory_quantity']
            ?? 0
        );

    $inventoryMode =
        strtolower(
            trim(
                (string) (
                    $data['inventory_mode']
                    ?? ''
                )
            )
        );

    if ($inventoryMode !== '') {
        if (
            !in_array(
                $inventoryMode,
                ['untracked', 'tracked', 'backorder', 'preorder'],
                true
            )
        ) {
            throw new InvalidArgumentException(
                'Choose a valid inventory and selling mode.'
            );
        }

        $trackInventory = in_array($inventoryMode, ['tracked', 'backorder'], true) ? 1 : 0;
        $allowBackorder = $inventoryMode === 'backorder' ? 1 : 0;
        $availabilityMode = $inventoryMode === 'preorder' ? 'preorder' : 'standard';
    } else {
        // Backward compatibility for older forms and existing integrations.
        $trackInventory = isset($data['track_inventory']) ? 1 : 0;
        $allowBackorder = isset($data['allow_backorder']) ? 1 : 0;
        $availabilityMode = strtolower(trim((string) ($data['availability_mode'] ?? 'standard')));

        if (!in_array($availabilityMode, ['standard', 'preorder'], true)) {
            throw new InvalidArgumentException('Invalid storefront availability.');
        }
    }

    $lowStockThreshold =
        max(
            0,
            min(
                999999,
                (int) (
                    $data['low_stock_threshold']
                    ?? 5
                )
            )
        );

    $maxPerOrder =
        max(
            0,
            min(
                20,
                (int) (
                    $data['max_per_order']
                    ?? 0
                )
            )
        );

    $fulfillmentData = [];

    $existingFulfillmentData =
        $variant['fulfillment_data']
        ?? null;

    if (
        is_string($existingFulfillmentData)
        && trim($existingFulfillmentData) !== ''
    ) {
        $decoded =
            json_decode(
                $existingFulfillmentData,
                true
            );

        if (is_array($decoded)) {
            $fulfillmentData = $decoded;
        }
    } elseif (is_array($existingFulfillmentData)) {
        $fulfillmentData = $existingFulfillmentData;
    }

    $fulfillmentData['storefront_availability'] =
        $availabilityMode;

    $fulfillmentData['low_stock_threshold'] =
        $lowStockThreshold;

    $fulfillmentData['max_per_order'] =
        $maxPerOrder;

    $fulfillmentDataJson =
        json_encode(
            $fulfillmentData,
            JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
        );

    if ($fulfillmentDataJson === false) {
        throw new RuntimeException(
            'Variant storefront settings could not be saved.'
        );
    }

    $isActive =
        isset($data['is_active'])
            ? 1
            : 0;

    $sortOrder =
        (int) (
            $data['sort_order']
            ?? $variant['sort_order']
        );

    $fulfillmentType =
        trim(
            (string) (
                $data['fulfillment_type']
                ?? 'manual'
            )
        );

    $fulfillmentProvider = admin_shop_normalize_provider(
        (string) ($data['fulfillment_provider'] ?? '')
    );

    if (!array_key_exists($fulfillmentProvider, admin_shop_fulfillment_providers())) {
        throw new RuntimeException('Invalid fulfillment provider.');
    }

    $fulfillmentProductId =
        trim(
            (string) (
                $data['fulfillment_product_id']
                ?? ''
            )
        );

    $fulfillmentVariantId =
        trim(
            (string) (
                $data['fulfillment_variant_id']
                ?? ''
            )
        );

    if (
        !in_array(
            $fulfillmentType,
            [
                'manual',
                'provider',
                'digital',
            ],
            true
        )
    ) {
        throw new RuntimeException(
            'Invalid fulfillment type.'
        );
    }

    $update =
        $db->prepare(
            'UPDATE shop_product_variants
             SET
                sku = ?,
                price_cents = ?,
                compare_at_price_cents = ?,
                track_inventory = ?,
                inventory_quantity = ?,
                allow_backorder = ?,
                fulfillment_type = ?,
                fulfillment_provider = ?,
                fulfillment_product_id = ?,
                fulfillment_variant_id = ?,
                fulfillment_data = ?,
                is_active = ?,
                sort_order = ?
             WHERE id = ?'
        );

    $update->execute([
        $sku,
        $priceCents,
        $compareCents,
        $trackInventory,
        $inventoryQuantity,
        $allowBackorder,
        $fulfillmentType,
        $fulfillmentProvider !== ''
            ? $fulfillmentProvider
            : null,
        $fulfillmentProductId !== ''
            ? $fulfillmentProductId
            : null,
        $fulfillmentVariantId !== ''
            ? $fulfillmentVariantId
            : null,
        $fulfillmentDataJson,
        $isActive,
        $sortOrder,
        $variantId,
    ]);

    admin_users_audit(
        $db,
        $actorUserId,
        null,
        'shop.variant_updated',
        'Updated shop variant "' .
            (string) $variant['name'] .
            '".',
        [
            'product_id' =>
                (int) $variant['product_id'],
            'variant_id' => $variantId,
            'sku_before' =>
                $variant['sku'],
            'sku_after' => $sku,
        ]
    );
}

function admin_shop_orders(
    PDO $db,
    string $status = '',
    string $payment = ''
): array {
    $where = ['1 = 1'];
    $params = [];

    $status = trim($status);
    $payment = trim($payment);

    if ($status !== '') {
        $where[] = 'o.order_status = ?';
        $params[] = $status;
    }

    if ($payment !== '') {
        $where[] = 'o.payment_status = ?';
        $params[] = $payment;
    }

    $sql =
        'SELECT
            o.*,
            COUNT(DISTINCT oi.id) AS line_count,
            COALESCE(
                SUM(oi.quantity),
                0
            ) AS item_count,
            COUNT(DISTINCT f.id) AS fulfillment_count,
            MAX(f.status) AS fulfillment_status
         FROM shop_orders o
         LEFT JOIN shop_order_items oi
            ON oi.order_id = o.id
         LEFT JOIN shop_order_fulfillments f
            ON f.order_id = o.id
         WHERE ' .
            implode(' AND ', $where) .
        ' GROUP BY o.id
          ORDER BY o.created_at DESC
          LIMIT 300';

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function admin_shop_order(
    PDO $db,
    int $orderId
): ?array {
    $stmt = $db->prepare(
        'SELECT
            o.*,
            u.username,
            u.display_name,
            ' . admin_user_profile_image_sql('u') . ' AS profile_image_src
         FROM shop_orders o
         LEFT JOIN users u
            ON u.id = o.user_id
         WHERE o.id = ?
         LIMIT 1'
    );

    $stmt->execute([$orderId]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function admin_shop_order_items(
    PDO $db,
    int $orderId
): array {
    $stmt = $db->prepare(
        'SELECT *
         FROM shop_order_items
         WHERE order_id = ?
         ORDER BY id ASC'
    );

    $stmt->execute([$orderId]);

    $items = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($items as &$item) {
        $item['image_url'] = '';

        $snapshot = json_decode(
            (string) ($item['variant_snapshot_json'] ?? ''),
            true
        );

        if (is_array($snapshot)) {
            $item['image_url'] = trim(
                (string) ($snapshot['image_url'] ?? '')
            );
        }
    }

    unset($item);

    return $items;
}

function admin_shop_fulfillments(
    PDO $db,
    int $orderId
): array {
    $stmt = $db->prepare(
        'SELECT *
         FROM shop_order_fulfillments
         WHERE order_id = ?
         ORDER BY id ASC'
    );

    $stmt->execute([$orderId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function admin_shop_save_order_status(
    PDO $db,
    int $actorUserId,
    int $orderId,
    string $status
): void {
    $allowed = [
        'pending',
        'paid',
        'processing',
        'submitted',
        'shipped',
        'delivered',
        'cancelled',
        'refunded',
        'problem',
    ];

    if (!in_array($status, $allowed, true)) {
        throw new RuntimeException(
            'Invalid order status.'
        );
    }

    $order = admin_shop_order(
        $db,
        $orderId
    );

    if (!$order) {
        throw new RuntimeException(
            'Order not found.'
        );
    }

    $stmt = $db->prepare(
        'UPDATE shop_orders
         SET
            order_status = ?,
            canceled_at = CASE
                WHEN ? = "cancelled"
                    THEN COALESCE(canceled_at, NOW())
                ELSE canceled_at
            END
         WHERE id = ?'
    );

    $stmt->execute([
        $status,
        $status,
        $orderId,
    ]);

    admin_users_audit(
        $db,
        $actorUserId,
        $order['user_id']
            ? (int) $order['user_id']
            : null,
        'shop.order_status_updated',
        'Changed order ' .
            (string) $order['order_number'] .
            ' from ' .
            (string) $order['order_status'] .
            ' to ' .
            $status .
            '.',
        [
            'order_id' => $orderId,
            'before' => $order['order_status'],
            'after' => $status,
        ]
    );
}

function admin_shop_create_fulfillment(
    PDO $db,
    int $actorUserId,
    int $orderId,
    array $data
): int {
    $order = admin_shop_order(
        $db,
        $orderId
    );

    if (!$order) {
        throw new RuntimeException(
            'Order not found.'
        );
    }

    require_once __DIR__ . '/shop-order-requests.php';
    shop_order_request_assert_no_cancel_hold($db,$orderId);
    if (shop_precancel_record($db,$orderId)) throw new InvalidArgumentException('Existing cancellation quantities must be preserved.');
    $provider = admin_shop_normalize_provider(
        (string) ($data['fulfillment_provider'] ?? '')
    );

    if ($provider === '') {
        $provider = 'llama_scout';
    }

    if (!array_key_exists($provider, admin_shop_fulfillment_providers())) {
        throw new InvalidArgumentException(
            'Choose a valid fulfillment provider.'
        );
    }

    $type = in_array($provider, ['printful', 'printify', 'other'], true)
        ? 'provider'
        : 'manual';

    $status = trim(
        (string) ($data['status'] ?? 'pending')
    );

    $trackingNumber = trim(
        (string) ($data['tracking_number'] ?? '')
    );

    $trackingCarrier = admin_shop_normalize_tracking_carrier(
        (string) ($data['tracking_carrier'] ?? '')
    );

    if (
        $trackingNumber !== ''
        && $trackingCarrier === ''
    ) {
        throw new InvalidArgumentException(
            'Choose the tracking carrier for that tracking number.'
        );
    }

    $trackingUrl = admin_shop_tracking_url(
        $trackingCarrier,
        $trackingNumber
    );

    $providerOrderId = trim(
        (string) ($data['provider_order_id'] ?? '')
    );

    $allowedStatus = [
        'pending',
        'processing',
        'submitted',
        'shipped',
        'delivered',
        'problem',
        'cancelled',
    ];

    if (!in_array($status, $allowedStatus, true)) {
        throw new InvalidArgumentException(
            'Invalid fulfillment status.'
        );
    }

    $stmt = $db->prepare(
        'INSERT INTO shop_order_fulfillments (
            order_id,
            fulfillment_type,
            fulfillment_provider,
            status,
            provider_order_id,
            tracking_number,
            tracking_carrier,
            tracking_url,
            submitted_at,
            shipped_at,
            delivered_at
         ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?,
            CASE
                WHEN ? IN ("submitted","processing","shipped","delivered")
                    THEN NOW()
                ELSE NULL
            END,
            CASE
                WHEN ? IN ("shipped","delivered")
                    THEN NOW()
                ELSE NULL
            END,
            CASE
                WHEN ? = "delivered"
                    THEN NOW()
                ELSE NULL
            END
         )'
    );

    $stmt->execute([
        $orderId,
        $type,
        $provider,
        $status,
        $providerOrderId !== ''
            ? $providerOrderId
            : null,
        $trackingNumber !== ''
            ? $trackingNumber
            : null,
        $trackingCarrier !== ''
            ? $trackingCarrier
            : null,
        $trackingUrl,
        $status,
        $status,
        $status,
    ]);

    $fulfillmentId =
        (int) $db->lastInsertId();

    $items = admin_shop_order_items(
        $db,
        $orderId
    );

    $itemStmt = $db->prepare(
        'INSERT INTO shop_order_fulfillment_items (
            fulfillment_id,
            order_item_id,
            quantity
         ) VALUES (?, ?, ?)'
    );

    foreach ($items as $item) {
        if ((int) $item['requires_shipping'] !== 1) {
            continue;
        }

        $itemStmt->execute([
            $fulfillmentId,
            (int) $item['id'],
            (int) $item['quantity'],
        ]);
    }

    if (
        in_array(
            $status,
            ['processing','submitted'],
            true
        )
    ) {
        admin_shop_save_order_status(
            $db,
            $actorUserId,
            $orderId,
            'processing'
        );
    } elseif ($status === 'shipped') {
        admin_shop_save_order_status(
            $db,
            $actorUserId,
            $orderId,
            'shipped'
        );
    } elseif ($status === 'delivered') {
        admin_shop_save_order_status(
            $db,
            $actorUserId,
            $orderId,
            'delivered'
        );
    }

    admin_users_audit(
        $db,
        $actorUserId,
        $order['user_id']
            ? (int) $order['user_id']
            : null,
        'shop.fulfillment_created',
        'Created fulfillment for order ' .
            (string) $order['order_number'] .
            '.',
        [
            'order_id' => $orderId,
            'fulfillment_id' => $fulfillmentId,
            'status' => $status,
            'provider' => $provider,
            'tracking_carrier' => $trackingCarrier,
        ]
    );

    return $fulfillmentId;
}

function admin_shop_update_fulfillment(
    PDO $db,
    int $actorUserId,
    int $fulfillmentId,
    array $data
): void {
    $stmt = $db->prepare(
        'SELECT
            f.*,
            o.order_number,
            o.user_id
         FROM shop_order_fulfillments f
         INNER JOIN shop_orders o
            ON o.id = f.order_id
         WHERE f.id = ?
         LIMIT 1'
    );

    $stmt->execute([$fulfillmentId]);
    $fulfillment =
        $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$fulfillment) {
        throw new RuntimeException(
            'Fulfillment not found.'
        );
    }

    require_once __DIR__ . '/shop-order-requests.php';
    shop_order_request_assert_no_cancel_hold($db,(int) $fulfillment['order_id']);
    $provider = admin_shop_normalize_provider(
        (string) (
            $data['fulfillment_provider']
            ?? $fulfillment['fulfillment_provider']
            ?? ''
        )
    );

    if ($provider === '') {
        $provider = 'llama_scout';
    }

    if (!array_key_exists($provider, admin_shop_fulfillment_providers())) {
        throw new InvalidArgumentException(
            'Choose a valid fulfillment provider.'
        );
    }

    $type = in_array($provider, ['printful', 'printify', 'other'], true)
        ? 'provider'
        : 'manual';

    $status = trim(
        (string) ($data['status'] ?? 'pending')
    );

    $trackingNumber = trim(
        (string) ($data['tracking_number'] ?? '')
    );

    $trackingCarrier = admin_shop_normalize_tracking_carrier(
        (string) ($data['tracking_carrier'] ?? '')
    );

    if (
        $trackingNumber !== ''
        && $trackingCarrier === ''
    ) {
        throw new InvalidArgumentException(
            'Choose the tracking carrier for that tracking number.'
        );
    }

    $trackingUrl = admin_shop_tracking_url(
        $trackingCarrier,
        $trackingNumber
    );

    $providerOrderId = trim(
        (string) ($data['provider_order_id'] ?? '')
    );

    $allowedStatus = [
        'pending',
        'processing',
        'submitted',
        'shipped',
        'delivered',
        'problem',
        'cancelled',
    ];

    if (!in_array($status, $allowedStatus, true)) {
        throw new InvalidArgumentException(
            'Invalid fulfillment status.'
        );
    }

    /*
     * A submitted provider fulfillment represents a real remote order.
     * The generic order editor must not sever that relationship, move it
     * to a different provider, alter the provider order ID, or claim it
     * was cancelled locally without cancelling it at the provider first.
     */
    $existingProvider =
        admin_shop_normalize_provider(
            (string) (
                $fulfillment['fulfillment_provider']
                ?? ''
            )
        );

    $existingProviderOrderId =
        trim(
            (string) (
                $fulfillment['provider_order_id']
                ?? ''
            )
        );

    if (
        in_array(
            $existingProvider,
            ['printful', 'printify'],
            true
        )
        && $existingProviderOrderId !== ''
    ) {
        $providerLabel =
            $existingProvider === 'printify'
                ? 'Printify'
                : 'Printful';

        $ordersPage =
            $existingProvider === 'printify'
                ? 'Printify Orders'
                : 'Printful Orders';

        if ($status === 'cancelled') {
            throw new InvalidArgumentException(
                'This fulfillment has a live ' .
                $providerLabel .
                ' order. Cancel it from Commerce > ' .
                $ordersPage .
                ' so the provider is cancelled before the local fulfillment is updated.'
            );
        }

        if ($provider !== $existingProvider) {
            throw new InvalidArgumentException(
                'A submitted ' .
                $providerLabel .
                ' fulfillment cannot be moved to another provider. Manage the provider order from Commerce > ' .
                $ordersPage .
                '.'
            );
        }

        if (
            $providerOrderId === ''
            || !hash_equals(
                $existingProviderOrderId,
                $providerOrderId
            )
        ) {
            throw new InvalidArgumentException(
                'The ' .
                $providerLabel .
                ' order ID for a submitted fulfillment cannot be changed here. Manage the provider order from Commerce > ' .
                $ordersPage .
                '.'
            );
        }
    }

    $update = $db->prepare(
        'UPDATE shop_order_fulfillments
         SET
            fulfillment_type = ?,
            fulfillment_provider = ?,
            status = ?,
            provider_order_id = ?,
            tracking_number = ?,
            tracking_carrier = ?,
            tracking_url = ?,
            submitted_at = CASE
                WHEN ? IN ("submitted","processing","shipped","delivered")
                    THEN COALESCE(submitted_at, NOW())
                ELSE submitted_at
            END,
            shipped_at = CASE
                WHEN ? IN ("shipped","delivered")
                    THEN COALESCE(shipped_at, NOW())
                ELSE shipped_at
            END,
            delivered_at = CASE
                WHEN ? = "delivered"
                    THEN COALESCE(delivered_at, NOW())
                ELSE delivered_at
            END
         WHERE id = ?'
    );

    $update->execute([
        $type,
        $provider,
        $status,
        $providerOrderId !== ''
            ? $providerOrderId
            : null,
        $trackingNumber !== ''
            ? $trackingNumber
            : null,
        $trackingCarrier !== ''
            ? $trackingCarrier
            : null,
        $trackingUrl,
        $status,
        $status,
        $status,
        $fulfillmentId,
    ]);

    if ($status === 'shipped') {
        admin_shop_save_order_status(
            $db,
            $actorUserId,
            (int) $fulfillment['order_id'],
            'shipped'
        );
    } elseif ($status === 'delivered') {
        admin_shop_save_order_status(
            $db,
            $actorUserId,
            (int) $fulfillment['order_id'],
            'delivered'
        );
    }

    admin_users_audit(
        $db,
        $actorUserId,
        $fulfillment['user_id']
            ? (int) $fulfillment['user_id']
            : null,
        'shop.fulfillment_updated',
        'Updated fulfillment #' .
            $fulfillmentId .
            ' for order ' .
            (string) $fulfillment['order_number'] .
            '.',
        [
            'fulfillment_id' => $fulfillmentId,
            'order_id' => (int) $fulfillment['order_id'],
            'status' => $status,
            'provider' => $provider,
            'tracking_carrier' => $trackingCarrier,
        ]
    );
}


function admin_shop_add_product_photos(
    PDO $db,
    int $actorUserId,
    int $productId,
    string $photoToken,
    array $photos
): int {
    $added = shop_images_add_staged(
        $actorUserId,
        $productId,
        $photoToken,
        $photos
    );

    $count = count($added);

    admin_users_audit(
        $db,
        $actorUserId,
        null,
        'shop.product_photos_added',
        'Added ' .
            $count .
            ' product photo' .
            ($count === 1 ? '' : 's') .
            '.',
        [
            'product_id' => $productId,
            'count' => $count,
        ]
    );

    return $count;
}

function admin_shop_set_primary_photo(
    PDO $db,
    int $actorUserId,
    int $productId,
    int $imageId
): void {
    shop_images_set_primary(
        $productId,
        $imageId
    );

    admin_users_audit(
        $db,
        $actorUserId,
        null,
        'shop.product_primary_photo_changed',
        'Changed a product primary photo.',
        [
            'product_id' => $productId,
            'image_id' => $imageId,
        ]
    );
}

function admin_shop_delete_product_photo(
    PDO $db,
    int $actorUserId,
    int $productId,
    int $imageId
): void {
    shop_images_delete(
        $productId,
        $imageId
    );

    admin_users_audit(
        $db,
        $actorUserId,
        null,
        'shop.product_photo_deleted',
        'Deleted a product photo.',
        [
            'product_id' => $productId,
            'image_id' => $imageId,
        ]
    );
}
