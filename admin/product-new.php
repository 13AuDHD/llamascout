<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/admin-users.php';
require_once dirname(__DIR__) . '/app/admin-shop.php';
require_once dirname(__DIR__) . '/app/shop-provider-import.php';
require_once __DIR__ . '/_dashboard.php';

$adminUser = moderation_require_admin();
$db = db();

$actorUserId =
    (int) ($adminUser['id'] ?? 0);

$error = '';
$provider=(string)($_POST['provider']??$_GET['provider']??'');
if (!in_array($provider,['printful','printify'],true)) $provider='';
$providerAction=(string)($_POST['provider_action']??'');
$providerRows=[];$providerPlan=null;$providerExisting=null;$providerToken='';$providerLinked=[];

$productTypes = [
    'T-Shirt',
    'Hat',
    'Socks',
    'Outerwear',
    'Camping Gear',
    'Trail Gear',
    'Drinkware',
    'Accessories',
    'Stickers',
    'Other',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (
        !moderation_verify_csrf(
            (string) ($_POST['csrf_token'] ?? '')
        )
    ) {
        $error =
            'Your session token expired. Reload and try again.';
    } else {
        try {
            if ($provider!=='') {
                $remoteId=llama_shop_import_id($provider,$_POST['remote_product']??'');
                if ($providerAction==='review') {
                    unset($_SESSION['shop_provider_preview']);
                    $providerExisting=llama_shop_import_existing($db,$provider,$remoteId);
                    if (!$providerExisting) {
                        $providerPlan=llama_shop_import_preview($provider,$remoteId);
                        $providerToken=bin2hex(random_bytes(16));
                        $_SESSION['shop_provider_preview']=['actor'=>$actorUserId,'provider'=>$provider,'id'=>$remoteId,'token'=>$providerToken,
                            'hash'=>hash('sha256',serialize($providerPlan)),'expires'=>time()+1800];
                    }
                } elseif ($providerAction==='import') {
                    $saved=$_SESSION['shop_provider_preview']??[];
                    if (($saved['actor']??null)!==$actorUserId||($saved['provider']??null)!==$provider||($saved['id']??null)!==$remoteId
                        ||($saved['expires']??0)<time()||!hash_equals((string)($saved['token']??''),(string)($_POST['preview_token']??'')))
                        throw new InvalidArgumentException('Product review expired. Review the product again.');
                    $providerPlan=llama_shop_import_preview($provider,$remoteId);
                    $newHash=hash('sha256',serialize($providerPlan));
                    if (!hash_equals($saved['hash'],$newHash)) {
                        $providerToken=bin2hex(random_bytes(16));
                        $_SESSION['shop_provider_preview']=array_replace($saved,['token'=>$providerToken,'hash'=>$newHash,'expires'=>time()+1800]);
                        throw new InvalidArgumentException('Provider product changed. Review the new details before importing.');
                    }
                    $providerToken=$saved['token'];
                    $productId=llama_shop_import_create($db,$actorUserId,$providerPlan,(string)($_POST['product_type']??''),($_POST['confirm_usd']??'')==='1');
                    unset($_SESSION['shop_provider_preview']);
                    header('Location: /product.php?id='.$productId);exit;
                } else throw new InvalidArgumentException('Choose a provider product.');
            } else {
                $productId=admin_shop_create_product($db,$actorUserId,$_POST);
                header('Location: /product.php?id='.$productId);exit;
            }

        } catch (Throwable $exception) {
            $reference = llama_log_caught_exception(
                $exception,
                'admin.product_create',
                [],
                [InvalidArgumentException::class]
            );

            $error = $reference === null
                ? $exception->getMessage()
                : llama_error_message_with_reference(
                    'The product could not be created.',
                    $reference
                );
        }
    }
}

if ($provider!==''&&!$providerPlan&&!$providerExisting) {
    try {
        $providerRows=llama_shop_import_list($provider);
        $q=$db->prepare('SELECT DISTINCT v.fulfillment_product_id,p.id,p.name,p.status FROM shop_product_variants v
            JOIN shop_products p ON p.id=v.product_id WHERE LOWER(v.fulfillment_provider)=? AND v.fulfillment_product_id IS NOT NULL');
        $q->execute([$provider]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $providerLinked[(string)$row['fulfillment_product_id']]=$row;
    } catch (Throwable $exception) {
        $ref=llama_log_caught_exception($exception,'admin.shop_provider_catalog',['provider'=>$provider]);
        if ($error==='') $error=$ref?llama_error_message_with_reference('Provider catalog unavailable.',$ref):'Provider catalog unavailable. Check Integrations.';
    }
}
$stats = admin_dashboard_stats($db);

$adminNavCounts = [
    'new_places' => $stats['new_places'],
    'updates' => $stats['updates'],
    'reports' => $stats['reports'],
    'orders' => $stats['orders'],
    'scout_reviews' => $stats['scout_reviews'],
];

$adminPageTitle = $provider!==''?'Import '.($provider==='printful'?'Printful':'Printify').' Product':'New Product';
$adminPageEyebrow = 'Commerce';
$adminActiveNav = 'products';

require __DIR__ . '/_header.php';

$selectedProductType =
    trim(
        (string) (
            $_POST['product_type']
            ?? ''
        )
    );
?>

<?php if ($error !== ''): ?>
<div class="admin-user-notice is-error">
    <?= moderation_e($error) ?>
</div>
<?php endif; ?>


<section class="admin-panel">
    <header class="admin-panel-header"><div><h2><?= $provider!==''?'Import existing product':'Import from fulfillment provider' ?></h2></div></header>
    <div class="admin-user-form-actions">
        <a class="admin-button <?= $provider==='printful'?'':'is-secondary' ?>" href="/product-new.php?provider=printful">Printful</a>
        <a class="admin-button <?= $provider==='printify'?'':'is-secondary' ?>" href="/product-new.php?provider=printify">Printify</a>
        <?php if ($provider!==''): ?>
            <a class="admin-button is-muted" href="/product-new.php">Manual product</a>
            <a class="admin-button is-muted" href="/products.php">Cancel</a>
        <?php endif; ?>
    </div>
    <?php if ($providerExisting): ?>
        <p>Already imported: <a href="/product.php?id=<?= (int)$providerExisting['id'] ?>"><?= moderation_e($providerExisting['name']) ?></a>.</p>
        <p><a href="/product-new.php?provider=<?= moderation_e($provider) ?>">Back to provider products</a></p>
    <?php elseif ($providerPlan): ?>
        <h3><?= moderation_e($providerPlan['name']) ?></h3>
        <?php if ($providerPlan['thumbnail']!==''): ?><img src="<?= moderation_e($providerPlan['thumbnail']) ?>" alt="" style="width:min(160px,100%);height:auto;border-radius:8px"><?php endif; ?>
        <p><?= count($providerPlan['rows']) ?> exact variants · <?= count($providerPlan['held']) ?> held · Draft only</p>
        <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Variant</th><th>Retail price</th><th>Fulfillment</th></tr></thead><tbody>
        <?php foreach ($providerPlan['rows'] as $v): ?><tr>
            <td><?= moderation_e($v['name']) ?><br><small><?= moderation_e($v['sku']?:'Local SKU assigned on import') ?></small></td>
            <td><?= moderation_e(admin_shop_money($v['price_cents'])) ?></td>
            <td>#<?= moderation_e($v['id']) ?> · <?= $v['active']?'Available':'Inactive; review availability' ?></td>
        </tr><?php endforeach; ?></tbody></table></div>
        <?php if ($providerPlan['held']): ?><details><summary><?= count($providerPlan['held']) ?> variants not imported</summary>
            <?php foreach ($providerPlan['held'] as $v): ?><p><?= moderation_e($v['name']?:$v['id']) ?>: <?= moderation_e($v['reason']) ?></p><?php endforeach; ?>
        </details><?php endif; ?>
        <form method="post" class="admin-user-form">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="provider" value="<?= moderation_e($provider) ?>">
            <input type="hidden" name="remote_product" value="<?= moderation_e($providerPlan['id']) ?>">
            <input type="hidden" name="preview_token" value="<?= moderation_e($providerToken) ?>">
            <label><span>Product type</span><select name="product_type" required><?php foreach ($productTypes as $type): ?><option value="<?= moderation_e($type) ?>" <?= $type===$providerPlan['type']?'selected':'' ?>><?= moderation_e($type) ?></option><?php endforeach; ?></select></label>
            <?php if ($providerPlan['currency_review']): ?><label><input type="checkbox" name="confirm_usd" value="1" required> Confirm the provider prices are US dollars.</label><?php endif; ?>
            <div class="admin-user-form-actions"><button class="admin-button" name="provider_action" value="import">Import as draft</button><a class="admin-button is-secondary" href="/product-new.php?provider=<?= moderation_e($provider) ?>">Back</a></div>
        </form>
    <?php elseif ($provider!==''): ?>
        <?php if (!$providerRows): ?><p>No products available. Check your connected provider store.</p><?php else: ?>
            <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Product</th><th></th></tr></thead><tbody>
            <?php foreach ($providerRows as $row): ?><tr>
                <td><?php if ($row['thumbnail']!==''): ?><img src="<?= moderation_e($row['thumbnail']) ?>" alt="" loading="lazy" width="54" height="54" style="object-fit:contain;vertical-align:middle;margin-right:8px"><?php endif; ?><?= moderation_e($row['name']) ?></td>
                <td><?php if (isset($providerLinked[$row['id']])): ?><a href="/product.php?id=<?= (int)$providerLinked[$row['id']]['id'] ?>">Already imported</a>
                <?php else: ?><form method="post"><input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="provider" value="<?= moderation_e($provider) ?>"><input type="hidden" name="remote_product" value="<?= moderation_e($row['id']) ?>">
                    <button class="admin-button is-secondary" name="provider_action" value="review">Review</button>
                </form><?php endif; ?></td>
            </tr><?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php if ($provider===''): ?>
<section class="admin-panel admin-commerce-new-product">

<header class="admin-panel-header">
    <div>
        <p>Catalog</p>
        <h2>Create Product</h2>
    </div>
</header>

<form
    class="admin-user-form"
    method="post"
>

<input
    type="hidden"
    name="csrf_token"
    value="<?= moderation_e(
        moderation_csrf_token()
    ) ?>"
>

<div class="admin-user-form-grid">

<label>
    <span>Product name</span>
    <input
        type="text"
        name="name"
        maxlength="200"
        value="<?= moderation_e(
            (string) ($_POST['name'] ?? '')
        ) ?>"
        required
    >
</label>

<label>
    <span>Product type</span>
    <select name="product_type">
        <option value="">
            Select type
        </option>

        <?php foreach ($productTypes as $productType): ?>
            <option
                value="<?= moderation_e($productType) ?>"
                <?= $selectedProductType === $productType
                    ? 'selected'
                    : '' ?>
            >
                <?= moderation_e($productType) ?>
            </option>
        <?php endforeach; ?>
    </select>
</label>

<div class="admin-commerce-checks">
    <label>
        <input
            type="checkbox"
            name="requires_shipping"
            value="1"
            <?= isset($_POST['requires_shipping'])
                || $_SERVER['REQUEST_METHOD'] !== 'POST'
                    ? 'checked'
                    : '' ?>
        >
        <span>Requires shipping</span>
    </label>
</div>

</div>

<div class="admin-user-form-actions">
    <a
        class="admin-button is-muted"
        href="/products.php"
    >
        Cancel
    </a>

    <button
        class="admin-button"
        type="submit"
    >
        Create draft product
    </button>
</div>

</form>

</section>

<?php endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
