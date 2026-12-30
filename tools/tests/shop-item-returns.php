<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/shop-returns.php';

$dsn = getenv('LLAMA_SHOP_RETURN_TEST_DSN');
if (!$dsn || !str_contains($dsn, 'dbname=llama_shop_return_test')) {
    throw new RuntimeException('A dedicated empty llama_shop_return_test database is required.');
}
$db = new PDO($dsn, (string) getenv('LLAMA_SHOP_RETURN_TEST_USER'),
    (string) getenv('LLAMA_SHOP_RETURN_TEST_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

function expect_return(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function expect_blocked_return(PDO $db, array $quantities): void
{
    try {
        shop_return_create_received($db, 9, 1, $quantities);
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Invalid return was accepted.');
}

$db->exec('CREATE TABLE shop_orders (
    id INT PRIMARY KEY, order_number VARCHAR(64), payment_status VARCHAR(32),
    order_status VARCHAR(32), inventory_committed_at DATETIME NULL
) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_order_items (
    id INT PRIMARY KEY, order_id INT, variant_id INT, product_name VARCHAR(64),
    variant_name VARCHAR(64), quantity INT, requires_shipping TINYINT,
    fulfillment_provider VARCHAR(32), variant_snapshot_json TEXT
) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_order_fulfillments (
    id INT PRIMARY KEY, order_id INT, fulfillment_provider VARCHAR(32),
    status VARCHAR(32), shipped_at DATETIME NULL, delivered_at DATETIME NULL
) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_order_fulfillment_items (
    fulfillment_id INT, order_item_id INT, quantity INT,
    PRIMARY KEY (fulfillment_id, order_item_id)
) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_returns (
    id INT AUTO_INCREMENT PRIMARY KEY, order_id INT, status VARCHAR(32), reason VARCHAR(255),
    notes TEXT, received_at DATETIME, created_by_user_id INT, created_at DATETIME, updated_at DATETIME
) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_return_items (
    id INT AUTO_INCREMENT PRIMARY KEY, return_id INT, order_id INT, order_item_id INT,
    variant_id INT, quantity INT, restocked_quantity INT, created_at DATETIME
) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_inventory_restocks (
    id INT AUTO_INCREMENT PRIMARY KEY, order_id INT, order_item_id INT,
    variant_id INT, quantity INT, source_type VARCHAR(32), source_id VARCHAR(64), created_at DATETIME
) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_product_variants (id INT PRIMARY KEY, inventory_quantity INT) ENGINE=InnoDB');
$db->exec("INSERT INTO shop_orders VALUES (1,'LS-TEST','paid','processing',UTC_TIMESTAMP()),
    (2,'LS-OTHER','paid','processing',UTC_TIMESTAMP())");
$insert = $db->prepare('INSERT INTO shop_order_items VALUES (?,?,?,?,?,?,?,?,?)');
$snapshot = json_encode(['availability' => 'in_stock', 'track_inventory' => 1, 'allow_backorder' => 0], JSON_THROW_ON_ERROR);
$insert->execute([11,1,101,'Shirt','Blue',3,1,'llama_scout',$snapshot]);
$insert->execute([12,1,102,'Mug','White',2,1,'printify',$snapshot]);
$insert->execute([13,1,103,'Digital item','',1,0,'llama_scout',$snapshot]);
$insert->execute([21,2,201,'Other order','',1,1,'llama_scout',$snapshot]);
$db->exec('INSERT INTO shop_product_variants VALUES (101,7),(102,8),(103,9),(201,10)');
$db->exec("INSERT INTO shop_order_fulfillments VALUES
    (1,1,'llama_scout','shipped',UTC_TIMESTAMP(),NULL),
    (2,1,'llama_scout','pending',NULL,NULL),
    (3,1,'printify','processing',NULL,NULL),
    (4,2,'llama_scout','delivered',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$db->exec('INSERT INTO shop_order_fulfillment_items VALUES
    (1,11,2),(2,11,1),(3,12,2),(1,13,1),(1,12,2),(4,11,1),(4,21,1)');
expect_return(shop_return_shipped_quantities($db, 1) === [11 => 2], 'Only two legitimate shipped shirts should be counted.');
foreach ([[12=>1],[13=>1],[21=>1],[11=>3],[11=>1,12=>1],[11=>1,21=>1]] as $quantities) {
    expect_blocked_return($db, $quantities);
}
expect_return((int) $db->query('SELECT COUNT(*) FROM shop_returns')->fetchColumn() === 0, 'Rejected returns must not create records.');
expect_return((int) $db->query('SELECT inventory_quantity FROM shop_product_variants WHERE id=101')->fetchColumn() === 7, 'Rejected return must not restock.');
$r = shop_return_create_received($db, 9, 1, [11=>1]);
expect_return($r['item_count'] === 1 && $r['restocked_quantity'] === 1, 'One shipped unit should be returnable.');
expect_return(shop_return_received_quantity($db, 11) === 1, 'Return ledger must contain one shirt.');
expect_return((int) $db->query('SELECT inventory_quantity FROM shop_product_variants WHERE id=101')->fetchColumn() === 8, 'Only returned unit should be restocked.');
expect_return((int) $db->query('SELECT inventory_quantity FROM shop_product_variants WHERE id=102')->fetchColumn() === 8, 'Unshipped mug must remain untouched.');
expect_blocked_return($db, [11=>2]);
shop_return_create_received($db, 9, 1, [11=>1]);
expect_blocked_return($db, [11=>1]);
$db->exec("UPDATE shop_order_fulfillments SET status='delivered', delivered_at=UTC_TIMESTAMP() WHERE id=3");
expect_return(shop_return_shipped_quantities($db, 1) === [11=>2,12=>2], 'Mugs become eligible only after their fulfillment ships.');
shop_return_create_received($db, 9, 1, [12=>1]);
expect_return(shop_return_received_quantity($db, 12) === 1, 'Partial return of a second item must work.');
expect_return((int) $db->query('SELECT inventory_quantity FROM shop_product_variants WHERE id=102')->fetchColumn() === 9, 'Only one mug should restock.');
expect_return((string) $db->query('SELECT payment_status FROM shop_orders WHERE id=1')->fetchColumn() === 'paid', 'Recording a return must not change payment status.');
echo "Individual Shop return integration passed.\n";
