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

require_once dirname(__DIR__, 2) . '/app/shop-order-requests.php';
$db->exec('ALTER TABLE shop_orders ADD user_id INT NULL, ADD customer_email VARCHAR(255) NULL');
$db->exec('ALTER TABLE shop_order_fulfillments ADD provider_order_id VARCHAR(255) NULL, ADD submitted_at DATETIME NULL');
$db->exec(file_get_contents(dirname(__DIR__, 2) . '/tools/migrations/20261231_shop_order_requests.sql'));
$db->exec("INSERT INTO shop_orders (id,order_number,payment_status,order_status,user_id) VALUES (3,'LS-REQUEST','paid','paid',7)");
$db->exec("INSERT INTO shop_order_items VALUES (31,3,301,'Scrunchie','',1,1,'printful',NULL),(32,3,302,'Shirt','M',1,1,'printful',NULL)");
$db->exec("INSERT INTO shop_order_fulfillments (id,order_id,fulfillment_provider,status) VALUES (5,3,'printful','pending')");
$db->exec("INSERT INTO shop_order_fulfillment_items VALUES (5,31,1),(5,32,1)");
function expect_blocked_request(PDO $db, int $user, string $type, array $quantities): void {
    try { shop_order_request_create($db, 3, $user, '', $type, $quantities, ''); }
    catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Invalid customer request was accepted.');
}
expect_blocked_request($db, 8, 'cancel', [31=>1]);
expect_blocked_request($db, 7, 'cancel', [11=>1]);
expect_blocked_request($db, 7, 'cancel', [31=>2]);
expect_blocked_request($db, 7, 'return', [31=>1]);
shop_order_request_create($db, 3, 7, '', 'cancel', [31=>1], 'Changed mind');
expect_return(shop_order_request_pending_cancel($db, 3), 'Cancellation request must hold fulfillment.');
expect_blocked_request($db, 7, 'cancel', [32=>1]);
try { shop_order_request_assert_no_cancel_hold($db, 3); throw new RuntimeException('Pending hold did not block provider submission.'); } catch (InvalidArgumentException) {}
$requests = shop_order_requests_for_order($db, 3);
expect_return(count($requests) === 1, 'Exactly one request is persisted.');
expect_return((int) $db->query('SELECT quantity FROM shop_order_items WHERE id=31')->fetchColumn() === 1, 'Request must not mutate purchased quantity.');
shop_order_request_review($db, 3, (int) $requests[0]['id'], 9, 'declined');
expect_return(!shop_order_request_pending_cancel($db, 3), 'Declining should release the hold.');
$db->exec("UPDATE shop_order_fulfillments SET status='shipped',shipped_at=UTC_TIMESTAMP() WHERE id=5");
expect_blocked_request($db, 7, 'cancel', [31=>1]);
shop_order_request_create($db, 3, 7, '', 'return', [31=>1], 'Return');
expect_return(!shop_order_request_pending_cancel($db, 3), 'A return request must not hold supplier submission.');
expect_return(shop_return_received_quantity($db,31) === 0, 'Request does not imply physical receipt.');
echo "Customer order request integration passed.\n";

$db->exec('CREATE TABLE shop_order_notifications (
    order_id BIGINT UNSIGNED NOT NULL,
    notification_type VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    status VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$db->exec("ALTER TABLE shop_order_requests MODIFY status ENUM('pending','resolved','declined') CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'pending'");
$db->exec("INSERT INTO shop_order_notifications SELECT order_id, CONCAT('req_',id,'_',status), 'sent' FROM shop_order_requests");
$matched = $db->query('SELECT COUNT(*) FROM shop_order_requests r INNER JOIN shop_order_notifications n ON n.order_id=r.order_id AND BINARY n.notification_type=BINARY CONCAT("req_",r.id,"_",r.status)')->fetchColumn();
expect_return((int) $matched === 2, 'Binary notification keys must match across different collations.');
echo "Notification collation check passed.\n";

require_once dirname(__DIR__,2) . '/app/shop-precancel-finalize.php';
// Isolate the Stripe status normalization from production mail/config, as in the item refund integration.
function shop_refund_normalize_status(string $status): string {
    return in_array($status,['pending','requires_action','succeeded','failed','canceled','cancelled'],true) ? $status : 'pending';
}
require_once dirname(__DIR__,2) . '/app/shop-order-refund-summary.php';
$db->exec(file_get_contents(dirname(__DIR__,2) . '/tools/migrations/20261231_shop_precancellations.sql'));
$db->exec('ALTER TABLE shop_orders ADD stripe_checkout_session_id VARCHAR(255), ADD stripe_payment_intent_id VARCHAR(255), ADD total_cents INT');
$db->exec("INSERT INTO shop_orders (id,order_number,payment_status,order_status,user_id,stripe_checkout_session_id,stripe_payment_intent_id,total_cents) VALUES (4,'LS-CANCEL','paid','paid',7,'cs_test_cancel','pi_cancel',4835)");
$db->exec("INSERT INTO shop_order_items VALUES (41,4,401,'Scrunchie','',1,1,'printful',NULL),(42,4,402,'Shirt','M',1,1,'printful',NULL)");
$db->exec("INSERT INTO shop_order_fulfillments (id,order_id,fulfillment_provider,status) VALUES (6,4,'printful','pending')");
$db->exec("INSERT INTO shop_order_fulfillment_items VALUES (6,41,1),(6,42,1)");
shop_order_request_create($db,4,7,'','cancel',[41=>1],'Test cancellation');
$request = shop_order_requests_for_order($db,4)[0];
$quote = ['lines'=>[['order_item_id'=>41,'quantity'=>1,'amount_cents'=>1300]],'refund_cents'=>1526];
$quote['plan'] = shop_precancel_plan($db,4,$quote);
expect_return($quote['plan']['remaining'] === [41=>0,42=>1], 'Exact remaining provider quantity plan required.');
$key = str_repeat('a',32);
$stmt = $db->prepare('INSERT INTO shop_precancellations (order_id,request_id,requested_by,request_key,stripe_payment_intent_id,currency,amount_cents,quote_json) VALUES (?,?,?,?,?,?,?,?)');
$stmt->execute([4,$request['id'],9,$key,'pi_cancel','usd',1526,json_encode($quote,JSON_THROW_ON_ERROR)]);
try { shop_order_request_review($db,4,(int) $request['id'],9,'declined'); throw new RuntimeException('Refund hold was released prematurely.'); } catch (InvalidArgumentException) {}
$refund = (object) ['id'=>'re_test_cancel','payment_intent'=>'pi_cancel','amount'=>1526,'currency'=>'usd','status'=>'pending','metadata'=>(object) ['llama_checkout_type'=>'shop_precancel','llama_order_id'=>'4','llama_precancel_key'=>$key]];
$payment = (object) ['id'=>'pi_cancel','livemode'=>false,'status'=>'succeeded','amount_received'=>4835,'currency'=>'usd'];
$live = clone $payment; $live->livemode=true;
try { shop_precancel_sync($db,$refund,$live); throw new RuntimeException('Live payment accepted.'); } catch (InvalidArgumentException) {}
shop_precancel_sync($db,$refund,$payment);
expect_return(shop_order_request_pending_cancel($db,4), 'Pending Stripe refund must retain the hold.');
expect_return((int) $db->query('SELECT quantity FROM shop_order_fulfillment_items WHERE order_item_id=41')->fetchColumn() === 1, 'Pending refund must not alter fulfillment.');
$refund->status='succeeded';
$bad = clone $refund; $bad->amount=1525;
try { shop_precancel_sync($db,$bad,$payment); throw new RuntimeException('Incorrect Stripe refund amount accepted.'); } catch (RuntimeException $e) { if ($e->getMessage()==='Incorrect Stripe refund amount accepted.') throw $e; }
shop_precancel_sync($db,$refund,$payment);
shop_precancel_sync($db,$refund,$payment);
expect_return(!shop_order_request_pending_cancel($db,4), 'Confirmed refund releases the hold.');
expect_return((int) $db->query('SELECT quantity FROM shop_order_fulfillment_items WHERE order_item_id=41')->fetchColumn() === 0, 'Fully canceled line remains linked with zero fulfillment quantity.');
expect_return((int) $db->query('SELECT quantity FROM shop_order_fulfillment_items WHERE order_item_id=42')->fetchColumn() === 1, 'Remaining shirt quantity unaffected.');
expect_return((int) $db->query('SELECT quantity FROM shop_order_items WHERE id=41')->fetchColumn() === 1, 'Original purchase is immutable.');
$display = shop_order_refund_summary(['id'=>4,'total_cents'=>4835,'payment_status'=>'paid'],[],null,shop_precancel_record($db,4));
expect_return($display['refund_cents']===1526 && $display['net_cents']===3309 && $display['items'][41]['quantity']===1,'Refund summary must include shipping credit exactly once.');
echo "Pre-shipment cancellation ledger and idempotent fulfillment integration passed.\n";

require_once dirname(__DIR__, 2) . '/app/shop-reporting.php';
expect_return(shop_reporting_order_mode('cs_test_123') === 'test' && shop_reporting_order_mode('cs_live_123') === 'live'
    && shop_reporting_order_mode(null) === 'unknown', 'Checkout modes must never be inferred from the current credentials.');
expect_return(shop_reporting_live_invoice((object) ['livemode'=>true]) && !shop_reporting_live_invoice((object) ['livemode'=>false])
    && !shop_reporting_live_invoice((object) []), 'Only confirmed live Stripe invoices may count.');
$db->exec("INSERT INTO shop_orders (id,order_number,payment_status,order_status,stripe_checkout_session_id,total_cents) VALUES (5,'LS-LIVE','paid','paid','cs_live_example',5000),(6,'LS-UNKNOWN','paid','paid',NULL,9999)");
$db->exec("CREATE TABLE shop_refunds (id INT PRIMARY KEY,order_id INT,amount_cents INT,status VARCHAR(32),requested_at DATETIME)");
$db->exec("CREATE TABLE shop_item_refunds (id INT PRIMARY KEY,order_id INT,amount_cents INT,status VARCHAR(32),created_at DATETIME)");
$db->exec("INSERT INTO shop_refunds VALUES(1,5,500,'succeeded','2026-12-31 01:00:00'),(2,4,900,'succeeded','2026-12-31 01:00:00'),(3,6,900,'succeeded','2026-12-31 01:00:00')");
$db->exec("INSERT INTO shop_item_refunds VALUES(1,5,100,'succeeded','2026-12-31 01:00:00'),(2,4,1200,'succeeded','2026-12-31 01:00:00'),(3,5,200,'pending','2026-12-31 01:00:00')");
$db->exec("INSERT INTO shop_precancellations (order_id,request_id,requested_by,request_key,stripe_payment_intent_id,currency,amount_cents,quote_json,status,created_at) VALUES (5,99,9,'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb','pi_example','usd',200,'{}','succeeded','2026-12-31 01:00:00')");
$rows = shop_reporting_refund_rows($db,'2026-12-31 00:00:00','2027-01-01 00:00:00');
expect_return(count($rows) === 3 && array_sum(array_column($rows,'amount_cents')) === 800, 'Only live confirmed full, item and cancellation refunds belong in revenue.');
expect_return((int) $db->query('SELECT SUM(total_cents) FROM shop_orders o WHERE ' . shop_reporting_live_condition())->fetchColumn()===5000,'Sandbox and unknown checkout totals excluded.');
echo "Live-only financial reporting integration passed.\n";

require_once dirname(__DIR__,2) . '/app/reporting-accounts.php';
$db->exec("CREATE TABLE users (id INT PRIMARY KEY, status VARCHAR(32), membership_status VARCHAR(32))");
$db->exec(file_get_contents(dirname(__DIR__,2) . '/tools/migrations/20261231_user_test_accounts.sql'));
$db->exec("INSERT INTO users VALUES (1,'active','active',0,1),(2,'active','active',1,0),(3,'active','active',0,NULL),(4,'active','active',0,0)");
expect_return((int) $db->query("SELECT COUNT(*) FROM users WHERE " . llama_reporting_user_condition($db))->fetchColumn()===3,'Tagged accounts must not count as customers.');
expect_return((int) $db->query("SELECT COUNT(*) FROM users WHERE " . llama_reporting_user_condition($db) . ' AND ' . llama_reporting_live_membership_condition($db))->fetchColumn()===1,'Only explicitly live memberships count, independent of access.');
expect_return((int) $db->query("SELECT COUNT(*) FROM users WHERE status='active'")->fetchColumn()===4,'Test tagging must not change account access.');
$db->exec('UPDATE users SET is_test_account=0 WHERE id=2');
expect_return((int) $db->query("SELECT COUNT(*) FROM users WHERE " . llama_reporting_user_condition($db))->fetchColumn()===4,'Test tagging must be reversible.');
echo "Test account reporting flags integration passed.\n";

$db->exec('ALTER TABLE users ADD membership_ends_at DATETIME NULL');
$db->exec("CREATE TABLE membership_grants (id INT AUTO_INCREMENT PRIMARY KEY,user_id INT,grant_type VARCHAR(32),starts_at DATETIME,ends_at DATETIME,revoked_at DATETIME NULL)");
$db->exec("INSERT INTO membership_grants (user_id,grant_type,starts_at,ends_at,revoked_at) VALUES
 (1,'complimentary',UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 365 DAY,NULL),
 (3,'complimentary',UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 365 DAY,NULL),
 (3,'complimentary',UTC_TIMESTAMP()-INTERVAL 2 DAY,UTC_TIMESTAMP()+INTERVAL 30 DAY,NULL),
 (2,'complimentary',UTC_TIMESTAMP()-INTERVAL 3 DAY,UTC_TIMESTAMP()-INTERVAL 1 DAY,NULL),
 (2,'complimentary',UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 7 DAY,UTC_TIMESTAMP()),
 (4,'complimentary',UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 365 DAY,NULL)");
$db->exec("UPDATE users SET is_test_account=1 WHERE id=4");
$db->exec("INSERT INTO users (id,status,membership_status,is_test_account,stripe_subscription_livemode,membership_ends_at) VALUES (5,'active','complimentary',0,NULL,UTC_TIMESTAMP()+INTERVAL 1 DAY)");
expect_return((int) $db->query("SELECT COUNT(*) FROM users WHERE " . llama_reporting_user_condition($db) . " AND " . llama_reporting_complimentary_condition($db))->fetchColumn()===2,'Count active complimentary grants once, exclude test users, expired/revoked grants and already live paid members.');
echo "Complimentary membership reporting integration passed.\n";
