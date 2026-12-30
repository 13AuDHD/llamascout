<?php
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
require_once __DIR__.'/app/shop-checkout.php';
require_once __DIR__.'/app/shop-pod-checkout.php';

header('Content-Type: application/json; charset=utf-8');
$stage='validate_request';
try {
    if ($_SERVER['REQUEST_METHOD']!=='POST') throw new InvalidArgumentException('Invalid request.');
    $raw=file_get_contents('php://input',false,null,0,16385);
    if (!is_string($raw)||strlen($raw)>16384) throw new InvalidArgumentException('Invalid request.');
    try { $data=json_decode($raw,true,32,JSON_THROW_ON_ERROR); }
    catch (JsonException $e) { throw new InvalidArgumentException('Invalid shipping request.'); }
    $csrf=(string)($_SESSION['shop_pod_quote_csrf']??'');
    if ($csrf===''||!is_array($data)||!is_string($data['csrf']??null)||!hash_equals($csrf,$data['csrf'])) {
        throw new InvalidArgumentException('Checkout session expired. Reload and try again.');
    }
    $stage='load_order';
    $db=db();
    $orderId=(int)($_SESSION['shop_checkout_order_id']??0);
    $order=$orderId>0?shop_checkout_order($db,$orderId):null;
    $account=shop_checkout_current_account($db);
    $sessionId=is_string($data['checkout_session_id']??null)?$data['checkout_session_id']:'';
    if (!$order||$sessionId===''||(string)($order['stripe_checkout_session_id']??'')!==$sessionId||
        (int)($order['user_id']??0)!==(int)($account['id']??0)||
        ($order['payment_status']??'')!=='pending'||($order['order_status']??'')!=='pending'||
        strtotime((string)($order['checkout_expires_at']??''))<=time()) {
        throw new InvalidArgumentException('Checkout session expired. Reload and try again.');
    }
    $items=shop_checkout_order_items($db,$orderId);
    if (!shop_checkout_requires_shipping($items)) throw new InvalidArgumentException('This order does not require shipping.');
    $cart=shop_cart_detailed_items($db);
    if (!shop_checkout_cart_matches_order($cart,$items)||!shop_pod_shipping_snapshot_matches($cart,$items)) {
        throw new InvalidArgumentException('Your cart changed. Reload checkout before paying.');
    }
    $recent=array_filter((array)($_SESSION['shop_pod_quote_requests']??[]),static fn($time)=>is_int($time)&&$time>time()-900);
    if (count($recent)>=12 || ($recent && max($recent)>time()-2)) {
        throw new InvalidArgumentException('Please wait a moment before requesting another shipping quote.');
    }
    $recent[]=time();
    $_SESSION['shop_pod_quote_requests']=array_values($recent);
    $settings=shop_checkout_settings();
    $details=shop_pod_shipping_address(is_array($data['shipping_details']??null)?$data['shipping_details']:[],$settings['shipping_countries']);
    $sessions=llama_stripe_client()->checkout->sessions;
    $stage='retrieve_stripe_session';
    $session=$sessions->retrieve($sessionId,[]);
    if ((string)($session->id??'')!==$sessionId||
        (string)($session->metadata->llama_checkout_type??'')!=='shop'||
        (int)($session->metadata->llama_order_id??0)!==$orderId||
        (string)($session->metadata->llama_shipping_quote_required??'')!=='1'||
        (string)($session->status??'')!=='open'||(string)($session->payment_status??'')!=='unpaid') {
        throw new InvalidArgumentException('Checkout is no longer available. Reload and try again.');
    }
    $stage='provider_quote';
    $quote=shop_pod_shipping_quote($items,$details,$settings['shipping_countries']);
    $options=shop_pod_shipping_options($quote);
    $key=bin2hex(random_bytes(16));
    $record=shop_pod_shipping_quote_record($quote,$details,$sessionId,$key);

    // Persist the evidence before exposing a payable shipping option. Preserve
    // prior quotes: an in-flight payment may still reference the earlier key.
    $stage='persist_quote';
    $stmt=$db->prepare('UPDATE shop_orders SET shipping_quote_data=?, shipping_quote_zip=? WHERE id=? AND order_status="pending" AND payment_status="pending" AND stripe_checkout_session_id=?');
    $stmt->execute([json_encode(shop_pod_shipping_quote_history($order,$record),JSON_THROW_ON_ERROR),$details['address']['postal_code'],$orderId,$sessionId]);
    if ($stmt->rowCount()!==1) throw new RuntimeException('The order is no longer pending.');
    $stage='update_stripe_session';
    $updated=$sessions->update($sessionId,[
        'collected_information'=>['shipping_details'=>$details],
        'shipping_options'=>$options,
        'metadata'=>['llama_shipping_quote_key'=>$key],
    ]);
    if ((string)($updated->metadata->llama_shipping_quote_key??'')!==$key||
        (string)($updated->status??'')!=='open') throw new RuntimeException('Stripe could not confirm the new shipping rate.');
    echo json_encode(['type'=>'object','value'=>['succeeded'=>true,'amount_cents'=>$quote['amount_cents'],'provider_count'=>count($quote['providers'])]],JSON_THROW_ON_ERROR);
} catch(InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['type'=>'error','message'=>$e->getMessage()]);
} catch(Throwable $e) {
    // Provider errors can include customer addresses. Never expose raw messages.
    http_response_code(503);
    $diagnostic='stage='.$stage.' exception='.get_class($e).' code='.(string)$e->getCode().' source='.basename($e->getFile()).':'.$e->getLine();
    if (method_exists($e,'getStripeCode')) $diagnostic.=' stripe_code='.(string)$e->getStripeCode();
    if (method_exists($e,'getError')) {
        $param=(string)($e->getError()->param??'');
        if (preg_match('/^[a-zA-Z0-9_.\[\]-]{1,150}$/D',$param)) $diagnostic.=' stripe_param='.$param;
    }
    error_log('Llama Scout Shop shipping quote failed: '.$diagnostic);
    $reference=function_exists('llama_log_caught_exception')
        ? llama_log_caught_exception(new RuntimeException($diagnostic),'shop.shipping_quote',['stage'=>$stage])
        : null;
    $message='Shipping could not be calculated. Please check your address and try again. No new payment was submitted.';
    if ($reference && function_exists('llama_error_message_with_reference')) $message=llama_error_message_with_reference($message,$reference);
    echo json_encode(['type'=>'error','message'=>$message]);
}
