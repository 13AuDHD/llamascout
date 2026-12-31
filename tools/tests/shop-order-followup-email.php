<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/shop-order-mail/followups.php';
foreach (['pending','declined','resolved'] as $status) {
    $context = shop_order_request_email_context(['request_type'=>'return','items_json'=>'[{"quantity":1,"name":"T-shirt","variant":"M"}]','status'=>$status]);
    if (!str_contains($context['order_items'], 'T-shirt') || !isset($context['order_request_message'])) throw new RuntimeException('Request email context error.');
    if ($status === 'pending' && !str_contains($context['order_request_message'], 'no refund has been issued')) throw new RuntimeException('Request message must not claim a refund.');
}
$context = shop_order_request_email_context(['request_type'=>'cancel','items_json'=>'[]','status'=>'pending']);
if (!str_contains($context['order_request_message'], 'on hold')) throw new RuntimeException('Cancellation hold must be described.');
require_once dirname(__DIR__, 2) . '/app/email/defaults.php';
$templates = llama_email_default_templates();
foreach (['item_refund_confirmation','order_request_update'] as $key) {
    $template = $templates[$key] ?? null;
    if (!$template || empty($template['enabled'])) throw new RuntimeException('Missing follow-up template.');
    foreach (['subject','preheader','text_body','html_body'] as $field) {
        preg_match_all('/{{([a-z_]+)}}/', $template[$field], $m);
        foreach ($m[1] as $variable) if (!in_array($variable, $template['variables'], true)) throw new RuntimeException('Unknown email template variable ' . $variable);
    }
}
echo "Shop follow-up email context and templates passed.\n";
