<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/shop-item-refunds.php';

// Isolated dependency seams. After #755 merges the actual shipped helper is used.
if (!function_exists('shop_return_shipped_quantities')) {
    function shop_return_shipped_quantities(PDO $db, int $orderId, bool $lock = false): array
    {
        $stmt = $db->prepare('SELECT oi.id, SUM(fi.quantity) AS qty FROM shop_order_items oi INNER JOIN shop_order_fulfillment_items fi ON fi.order_item_id=oi.id INNER JOIN shop_order_fulfillments f ON f.id=fi.fulfillment_id AND f.order_id=oi.order_id WHERE oi.order_id=? AND f.status="shipped" GROUP BY oi.id');
        $stmt->execute([$orderId]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $result[(int) $row['id']] = (int) $row['qty'];
        return $result;
    }
}
function shop_refund_for_order(PDO $db, int $orderId): ?array {
    $stmt=$db->prepare('SELECT * FROM shop_refunds WHERE order_id=? LIMIT 1');
    $stmt->execute([$orderId]); return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
function shop_refund_normalize_status(string $status): string {
    return in_array($status, ['pending','requires_action','succeeded','failed','canceled','cancelled'],true) ? $status : 'pending';
}
function check_item_refund(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function blocked_item_refund(callable $f): void {
    try { $f(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Unsafe refund was not blocked.');
}

check_item_refund(shop_item_refund_amount(1001,3,0,1)===333, 'First unit must allocate exact cents.');
check_item_refund(shop_item_refund_amount(1001,3,1,2)===668, 'Rounding remainder must be allocated to subsequent units.');
blocked_item_refund(fn()=>shop_item_refund_amount(100,1,1,1));
$line=(object)['id'=>'li_test_a','description'=>'Shirt - Blue','quantity'=>3,'amount_subtotal'=>900,'amount_total'=>1001,'currency'=>'usd'];
$local=['id'=>11,'product_name'=>'Shirt','variant_name'=>'Blue','quantity'=>3,'unit_price_cents'=>300,'currency'=>'usd'];
check_item_refund(shop_item_refund_match_lines([$local],[$line])[11] === $line,'Unique original paid line matches.');
$duplicate=$local; $duplicate['id']=12;
$second=clone $line; $second->id='li_test_b';
blocked_item_refund(fn()=>shop_item_refund_match_lines([$local,$duplicate],[$line,$second]));

$dsn=getenv('LLAMA_SHOP_ITEM_REFUND_TEST_DSN');
if (!$dsn || !str_contains($dsn,'dbname=llama_shop_item_refund_test')) throw new RuntimeException('Dedicated empty test DB required.');
$db=new PDO($dsn,(string)getenv('LLAMA_SHOP_ITEM_REFUND_TEST_USER'),(string)getenv('LLAMA_SHOP_ITEM_REFUND_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261230_shop_item_refunds.sql'));
$db->exec('CREATE TABLE shop_orders (id INT PRIMARY KEY, payment_status VARCHAR(32), order_status VARCHAR(32), stripe_payment_intent_id VARCHAR(64), stripe_checkout_session_id VARCHAR(64), total_cents INT, currency CHAR(3), inventory_committed_at DATETIME, updated_at DATETIME) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_order_items (id INT PRIMARY KEY,order_id INT,product_name VARCHAR(100),variant_name VARCHAR(100),quantity INT,unit_price_cents INT,currency CHAR(3), requires_shipping INT, fulfillment_provider VARCHAR(32)) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_order_fulfillments (id INT PRIMARY KEY,order_id INT,status VARCHAR(32),fulfillment_provider VARCHAR(32),shipped_at DATETIME,delivered_at DATETIME) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_order_fulfillment_items (fulfillment_id INT,order_item_id INT,quantity INT) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_returns (id INT PRIMARY KEY,status VARCHAR(32)) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_return_items (return_id INT,order_item_id INT,quantity INT) ENGINE=InnoDB');
$db->exec('CREATE TABLE shop_refunds (id INT PRIMARY KEY,order_id INT,status VARCHAR(32)) ENGINE=InnoDB');
$db->exec("INSERT INTO shop_orders VALUES (1,'paid','shipped','pi_test','cs_test',1601,'usd',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$db->exec("INSERT INTO shop_order_items VALUES (11,1,'Shirt','Blue',3,300,'usd',1,'llama_scout'),(12,1,'Mug','Standard',1,500,'usd',1,'printify')");
$db->exec("INSERT INTO shop_order_fulfillments VALUES (1,1,'shipped','llama_scout',UTC_TIMESTAMP(),NULL),(2,1,'pending','printify',NULL,NULL)");
$db->exec("INSERT INTO shop_order_fulfillment_items VALUES (1,11,3),(2,12,1)");
$db->exec("INSERT INTO shop_returns VALUES (1,'received')");
$db->exec("INSERT INTO shop_return_items VALUES (1,11,3),(1,12,1)");

$session=(object)['id'=>'cs_test','payment_intent'=>'pi_test','payment_status'=>'paid','amount_total'=>1601,'currency'=>'usd','metadata'=>(object)['llama_order_id'=>'1','llama_checkout_type'=>'shop']];
$mug=(object)['id'=>'li_test_mug','description'=>'Mug','quantity'=>1,'amount_subtotal'=>500,'amount_total'=>550,'currency'=>'usd'];
// 1001 + 550 merchandise + 50 shipping = 1601 total.
$sessions=new class($session,[$line,$mug]) {
    public function __construct(private object $session,private array $lines){}
    public function retrieve($id,$params){return $this->session;}
    public function allLineItems($id,$params){return (object)['data'=>$this->lines,'has_more'=>false];}
};
$refunds=new class {
    public array $history=[]; public int $creates=0; public bool $dropResponse=false;
    public function all($params){return (object)['data'=>array_values($this->history),'has_more'=>false];}
    public function create($params,$options){
        $k=$options['idempotency_key'];
        if(isset($this->history[$k]))return $this->history[$k];
        ++$this->creates;
        $r=(object)['id'=>'re_'.$this->creates,'payment_intent'=>$params['payment_intent'],'amount'=>$params['amount'],'currency'=>'usd','status'=>'succeeded','metadata'=>(object)$params['metadata']];
        $this->history[$k]=$r;
        if($this->dropResponse)throw new RuntimeException('Simulated lost response.');
        return $r;
    }
    public function retrieve($id,$params){foreach($this->history as $r) if($r->id===$id)return $r;throw new RuntimeException('Missing refund.');}
};
$stripe=(object)['checkout'=>(object)['sessions'=>$sessions],'refunds'=>$refunds];
blocked_item_refund(fn()=>shop_item_refund_quote($db,1,12,1,$stripe));
$quote=shop_item_refund_quote($db,1,11,1,$stripe);
check_item_refund($quote['amount_cents']===333,'Quote uses actual charged line including tax.');
$key=str_repeat('a',32);
$r=shop_item_refund_issue($db,1,9,$quote,$key,$stripe);
check_item_refund($r['status']==='succeeded' && $refunds->creates===1,'First item refunded.');
shop_item_refund_issue($db,1,9,$quote,$key,$stripe);
check_item_refund($refunds->creates===1,'Duplicate submit must not create another Stripe refund.');
check_item_refund((string)$db->query('SELECT payment_status FROM shop_orders WHERE id=1')->fetchColumn()==='paid','Partial refund must not mark full order refunded.');
check_item_refund(shop_item_refund_has_active_history($db,1),'Full-order refund path must detect active item history.');
$quote=shop_item_refund_quote($db,1,11,2,$stripe);
check_item_refund($quote['amount_cents']===668,'Remaining two units conserve original total.');
$key=str_repeat('b',32);
$refunds->dropResponse=true;
$lost=false;
try {shop_item_refund_issue($db,1,9,$quote,$key,$stripe);}catch(RuntimeException $e){$lost=true;}
check_item_refund($lost && $refunds->creates===2,'Lost response must keep local request and remote result.');
blocked_item_refund(fn()=>shop_item_refund_quote($db,1,11,1,$stripe));
$refunds->dropResponse=false;
$reconciled=shop_item_refund_recheck($db,1,$key,false,$stripe);
check_item_refund($reconciled['status']==='succeeded' && $refunds->creates===2,'Recheck must recover existing refund without a second charge action.');
blocked_item_refund(fn()=>shop_item_refund_quote($db,1,11,1,$stripe));
check_item_refund((int)$db->query('SELECT SUM(amount_cents) FROM shop_item_refunds WHERE status="succeeded"')->fetchColumn()===1001,'Exactly original shirt price plus tax, not mug or shipping.');
$old=clone array_values($refunds->history)[0];$old->status='pending';
shop_item_refund_sync($db,$old);
check_item_refund((string)$db->query("SELECT status FROM shop_item_refunds WHERE request_key='".str_repeat('a',32)."'")->fetchColumn()==='succeeded','Older duplicate cannot regress a completed refund.');
echo "Item refund integration passed. No external Stripe API was called.\n";
