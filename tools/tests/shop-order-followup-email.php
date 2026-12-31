<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/shop-order-mail/followups.php';
require_once dirname(__DIR__, 2) . '/app/shop-order-mail/common.php';
foreach (['pending','declined','resolved'] as $status) {
    $context = shop_order_request_email_context(['request_type'=>'return','items_json'=>'[{"quantity":1,"name":"T-shirt","variant":"M"}]','status'=>$status]);
    if (!str_contains($context['order_items'], 'T-shirt') || !isset($context['order_request_message'])) throw new RuntimeException('Request email context error.');
    if ($status === 'pending' && !str_contains($context['order_request_message'], 'no refund has been issued')) throw new RuntimeException('Request message must not claim a refund.');
}
$context = shop_order_request_email_context(['request_type'=>'cancel','items_json'=>'[]','status'=>'pending']);
if (!str_contains($context['order_request_message'], 'on hold')) throw new RuntimeException('Cancellation hold must be described.');
require_once dirname(__DIR__, 2) . '/app/email/defaults.php';
$templates = llama_email_default_templates();
foreach (['item_refund_confirmation','order_request_update','cancellation_refund_confirmation'] as $key) {
    $template = $templates[$key] ?? null;
    if (!$template || empty($template['enabled'])) throw new RuntimeException('Missing follow-up template.');
    foreach (['subject','preheader','text_body','html_body'] as $field) {
        preg_match_all('/{{([a-z_]+)}}/', $template[$field], $m);
        foreach ($m[1] as $variable) if (!in_array($variable, $template['variables'], true)) throw new RuntimeException('Unknown email template variable ' . $variable);
    }
}
$request = ['id'=>7,'request_type'=>'cancel','items_json'=>'[{"quantity":1,"name":"Scrunchie"}]','status'=>'resolved'];
$refund = ['request_id'=>7,'status'=>'succeeded','currency'=>'usd','amount_cents'=>1500,'quote_json'=>'{"lines":[{"amount_cents":1300}]}'];
$context = shop_cancellation_refund_email_context($request,$refund);
if ($context['merchandise_refund_amount'] !== '$13.00' || $context['shipping_refund_amount'] !== '$2.00' || $context['refund_amount'] !== '$15.00') throw new RuntimeException('Cancellation email must show exact confirmed shipping and item credits.');
try { shop_cancellation_refund_email_context($request,array_replace($refund,['status'=>'pending'])); throw new RuntimeException('Pending cancellation email must not claim a refund.'); } catch (InvalidArgumentException) {}
echo "Shop follow-up email context and templates passed.\n";
