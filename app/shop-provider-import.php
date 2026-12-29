<?php
declare(strict_types=1);
require_once __DIR__.'/printful.php';
require_once __DIR__.'/printify.php';
require_once __DIR__.'/admin-shop.php';

function llama_shop_import_provider(string $provider): string {
    if (!in_array($provider,['printful','printify'],true)) throw new InvalidArgumentException('Choose Printful or Printify.');
    return $provider;
}
function llama_shop_import_product_types(): array {
    return ['T-Shirt','Hat','Socks','Outerwear','Camping Gear','Trail Gear','Drinkware','Accessories','Stickers','Other'];
}
function llama_shop_import_type(string $name): string {
    return match(true) {
        (bool)preg_match('/\b(?:beanie|hat|cap|snapback)\b/i',$name)=>'Hat',
        (bool)preg_match('/\b(?:jacket|hoodie|sweatshirt|fleece|coat)\b/i',$name)=>'Outerwear',
        (bool)preg_match('/\b(?:tote|bag|backpack)\b/i',$name)=>'Accessories',
        (bool)preg_match('/\b(?:t-shirt|tee)\b/i',$name)=>'T-Shirt',
        (bool)preg_match('/\b(?:mug|tumbler|bottle)\b/i',$name)=>'Drinkware',
        default=>'Other',
    };
}
function llama_shop_import_id(string $provider,mixed $id): string {
    $id=trim((string)$id);
    $valid=$provider==='printful'?preg_match('/^[1-9][0-9]{0,18}$/D',$id):preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$id);
    if (!$valid) throw new InvalidArgumentException('Invalid provider product identity.');
    return $id;
}
/** Use only the provider's product mockup thumbnail, never a private print file
 * or a blank product image. Unrecognized or oversized URLs are left for review. */
function llama_shop_import_thumbnail(string $provider,mixed $url): string {
    $url=trim((string)$url);
    if ($url===''||strlen($url)>255||!filter_var($url,FILTER_VALIDATE_URL)) return '';
    $parts=parse_url($url);$host=strtolower((string)($parts['host']??''));
    $domain=$provider.'.com';
    if (($parts['scheme']??'')!=='https'||isset($parts['user'])||isset($parts['pass'])||isset($parts['port'])
        ||($host!==$domain&&!str_ends_with($host,'.'.$domain))) return '';
    return $url;
}
function llama_shop_import_list(string $provider): array {
    llama_shop_import_provider($provider);
    $out=[];
    $products=$provider==='printful'?llama_printful_sync_products():llama_printify_products();
    foreach ($products as $p) {
        try {$id=llama_shop_import_id($provider,$p['id']??null);} catch (InvalidArgumentException $e) {continue;}
        $name=trim((string)($p['name']??$p['title']??''));
        if ($name==='') continue;
        $out[]=['id'=>$id,'name'=>$name,'thumbnail'=>llama_shop_import_thumbnail($provider,$provider==='printful'?($p['thumbnail_url']??''):llama_printify_product_thumbnail($p))];
    }
    usort($out,static fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
    return $out;
}
/** Catalog sizes/colors are actual variant attributes, not inferred from
 * a product title or expanded into a cartesian product. */
function llama_shop_import_pf_options(array $detail,?callable $fetch=null): array {
    $fetch??=static fn(int $id)=>llama_printful_request('GET','products/'.$id)['result']??[];
    $catalogs=[];$out=[];
    foreach ($detail['sync_variants']??[] as $row) {
        $id=(string)($row['id']??'');$color=trim((string)($row['color']??''));$size=trim((string)($row['size']??''));
        if ($color===''||$size==='') {
            $productId=(int)($row['product']['product_id']??0);$variantId=(int)($row['variant_id']??0);
            if ($productId>0&&$variantId>0) {
                if (!array_key_exists($productId,$catalogs)) {
                    try {$catalogs[$productId]=$fetch($productId);}catch(Throwable $e){$catalogs[$productId]=[];}
                }
                foreach ($catalogs[$productId]['variants']??[] as $v) if ((int)($v['id']??0)===$variantId) {
                    if ($color==='') $color=trim((string)($v['color']??''));
                    if ($size==='') $size=trim((string)($v['size']??''));
                    break;
                }
            }
        }
        $out[$id]=array_filter(['Color'=>$color,'Size'=>$size],static fn($v)=>$v!=='');
    }
    return $out;
}
function llama_shop_import_price_cents(mixed $value): ?int {
    $s=(string)$value;
    if (!preg_match('/^(\d{1,7})(?:\.(\d{1,2}))?$/D',$s,$m)) return null;
    $c=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    return $c>0?$c:null;
}
function llama_shop_import_printify_options(array $detail,array $variant): array {
    $ids=array_map('strval',(array)($variant['options']??[]));$out=[];$used=[];
    foreach ($detail['options']??[] as $option) {
        $name=trim((string)($option['name']??$option['type']??''));
        if ($name===''||isset($out[$name])) return [];
        foreach ($option['values']??[] as $value) {
            $id=(string)($value['id']??'');
            if ($id!==''&&in_array($id,$ids,true)) {
                if (isset($out[$name])||isset($used[$id])) return [];
                $out[$name]=trim((string)($value['title']??''));$used[$id]=true;
            }
        }
    }
    return count($used)===count($ids)?$out:[];
}
/** Normalize only the provider rows that can be fulfilled at an explicit
 * retail price. Disabled or unsynced rows are held, never created as offers. */
function llama_shop_import_plan(string $provider,string $id,array $detail,array $pfOptions=[]): array {
    llama_shop_import_provider($provider);$id=llama_shop_import_id($provider,$id);
    $product=$provider==='printful'?($detail['sync_product']??[]):$detail;
    if ((string)($product['id']??'')!==$id||!empty($product['is_ignored'])) throw new RuntimeException('Provider product is absent or ignored.');
    $name=trim((string)($product['name']??$product['title']??''));
    if ($name===''||mb_strlen($name)>200) throw new RuntimeException('Provider product has an invalid name.');
    $raw=$provider==='printful'?($detail['sync_variants']??[]):($detail['variants']??[]);
    if (!is_array($raw)||!$raw||count($raw)>100) throw new RuntimeException('No supported provider variants returned.');
    $rows=[];$held=[];$seen=[];$currencyReview=false;
    foreach ($raw as $v) {
        $vid=(string)($v['id']??'');$label=trim((string)($v['name']??$v['title']??''));
        if (!preg_match('/^[1-9][0-9]{0,18}$/D',$vid)||isset($seen[$vid])) throw new RuntimeException('Duplicate or invalid fulfillment variant identity.');
        $seen[$vid]=true;
        $enabled=$provider==='printful'?(!empty($v['synced'])&&empty($v['is_ignored'])&&(int)($v['variant_id']??0)>0):!empty($v['is_enabled']);
        if ($provider==='printful'&&isset($v['sync_product_id'])&&(string)$v['sync_product_id']!==$id) throw new RuntimeException('Variant belongs to another provider product.');
        $cents=$provider==='printful'?llama_shop_import_price_cents($v['retail_price']??''):filter_var($v['price']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>999999999]]);
        $currency=strtoupper(trim((string)($v['currency']??$product['currency']??'')));
        if (!$enabled||!$cents||($currency!==''&&$currency!=='USD')) {
            $held[]=['id'=>$vid,'name'=>$label,'reason'=>!$enabled?'Not enabled or synced':(!$cents?'No positive retail price':'Not USD')];continue;
        }
        if ($currency==='') $currencyReview=true;
        $options=$provider==='printful'?($pfOptions[$vid]??[]):llama_shop_import_printify_options($detail,$v);
        $active=$provider==='printful'?in_array(strtolower((string)($v['availability_status']??'')),['active','in_stock'],true):!empty($v['is_available']);
        $rows[]=['id'=>$vid,'name'=>$label,'sku'=>trim((string)($v['sku']??'')),'price_cents'=>(int)$cents,
            'active'=>$active,'options'=>$options,'currency'=>$currency];
    }
    if (!$rows) throw new RuntimeException('No enabled variants have a valid retail price. Review them at the provider.');
    // Fallback to the provider's exact variant title if structured option data
    // is incomplete, ambiguous, or inconsistent. Never invent size/color.
    $keys=array_keys($rows[0]['options']);$combos=[];$fallback=false;
    foreach ($rows as $v) {
        if (array_keys($v['options'])!==$keys||count($keys)>3||in_array('',$v['options'],true)) {$fallback=true;break;}
        $combo=mb_strtolower(json_encode($v['options'],JSON_THROW_ON_ERROR));
        if (isset($combos[$combo])) {$fallback=true;break;}
        $combos[$combo]=true;
    }
    if ($fallback||(!$keys&&count($rows)>1)) {
        $keys=['Variant'];$labels=[];
        foreach ($rows as &$v) {
            $label=$v['name'];
            if ($label===''||mb_strlen($label)>150||isset($labels[mb_strtolower($label)])) throw new RuntimeException('Provider variants have ambiguous option labels; review before importing.');
            $labels[mb_strtolower($label)]=true;$v['options']=['Variant'=>$label];
        }
        unset($v);
    }
    $groups=[];
    foreach ($keys as $key) {
        if ($key===''||mb_strlen($key)>100) throw new RuntimeException('Provider option name is too long.');
        $values=[];
        foreach ($rows as $v) {
            $value=(string)$v['options'][$key];
            if ($value===''||mb_strlen($value)>150) throw new RuntimeException('Provider option value is invalid.');
            $values[mb_strtolower($value)]??=$value;
        }
        if (count($values)>50) throw new RuntimeException('Provider has too many values in one option; review first.');
        $groups[$key]=array_values($values);
        foreach ($rows as &$v) $v['options'][$key]=$values[mb_strtolower($v['options'][$key])];
        unset($v);
    }
    foreach ($rows as &$v) {
        $v['name']=$v['options']?implode(' / ',$v['options']):($v['name']?:'Default');
        $v['name']=mb_substr($v['name'],0,200);
    }
    unset($v);
    $description=trim(strip_tags((string)($product['description']??'')));
    return ['provider'=>$provider,'id'=>$id,'name'=>$name,'type'=>llama_shop_import_type($name),'description'=>mb_substr($description,0,10000),
        'thumbnail'=>llama_shop_import_thumbnail($provider,$provider==='printful'?($product['thumbnail_url']??''):llama_printify_product_thumbnail($product)),
        'groups'=>$groups,'rows'=>$rows,'held'=>$held,'currency_review'=>$currencyReview];
}
function llama_shop_import_preview(string $provider,string $id): array {
    llama_shop_import_provider($provider);$id=llama_shop_import_id($provider,$id);
    if ($provider==='printful') {
        $d=llama_printful_sync_product((int)$id);
        return llama_shop_import_plan($provider,$id,$d,llama_shop_import_pf_options($d));
    }
    return llama_shop_import_plan($provider,$id,llama_printify_product($id));
}
function llama_shop_import_existing(PDO $db,string $provider,string $id): ?array {
    $q=$db->prepare('SELECT p.id,p.name,p.status FROM shop_product_variants v JOIN shop_products p ON p.id=v.product_id
        WHERE LOWER(v.fulfillment_provider)=? AND v.fulfillment_product_id=? LIMIT 1');
    $q->execute([$provider,$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
/** No provider writes: local product, exact existing variants, no generated
 * combinations; the complete draft and audit rows commit atomically. */
function llama_shop_import_create(PDO $db,int $actor,array $plan,string $type,bool $confirmUsd): int {
    if ($actor<1||$db->inTransaction()||!in_array($type,llama_shop_import_product_types(),true)) throw new InvalidArgumentException('Choose a product type and confirm the review.');
    if (!empty($plan['currency_review'])&&!$confirmUsd) throw new InvalidArgumentException('Confirm the provider retail prices are in US dollars.');
    $provider=llama_shop_import_provider($plan['provider']);$id=llama_shop_import_id($provider,$plan['id']);
    $lock='llama-shop-provider-draft';$q=$db->prepare('SELECT GET_LOCK(?,10)');$q->execute([$lock]);
    if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Product import is busy. Try again.');
    try {
        $db->beginTransaction();
        if (llama_shop_import_existing($db,$provider,$id)) throw new InvalidArgumentException('This provider product is already imported.');
        $q=$db->prepare('SELECT id FROM shop_products WHERE LOWER(name)=LOWER(?) LIMIT 1');$q->execute([$plan['name']]);
        if ($q->fetchColumn()) throw new InvalidArgumentException('A local product already has this name. Review it before importing a duplicate.');
        if ($provider==='printful') {
            $ids=array_column($plan['rows'],'id');
            $q=$db->prepare("SELECT id FROM shop_product_variants WHERE LOWER(fulfillment_provider)='printful' AND fulfillment_variant_id IN (".implode(',',array_fill(0,count($ids),'?')).") LIMIT 1");
            $q->execute($ids);if ($q->fetchColumn()) throw new InvalidArgumentException('A Printful variant is already mapped to another local product.');
        }
        $productId=admin_shop_create_product($db,$actor,['name'=>$plan['name'],'product_type'=>$type,'requires_shipping'=>1]);
        if ($plan['description']!=='') {$q=$db->prepare('UPDATE shop_products SET description=? WHERE id=?');$q->execute([$plan['description'],$productId]);}
        $optionIds=[];$values=[];$position=0;
        $q=$db->prepare('INSERT INTO shop_product_options (product_id,option_position,option_name) VALUES (?,?,?)');
        $v=$db->prepare('INSERT INTO shop_product_option_values (option_id,option_value,sort_order) VALUES (?,?,?)');
        foreach ($plan['groups'] as $name=>$group) {
            $q->execute([$productId,++$position,$name]);$optionIds[$name]=(int)$db->lastInsertId();
            foreach ($group as $sort=>$value) {$v->execute([$optionIds[$name],$value,$sort]);$values[$name][$value]=(int)$db->lastInsertId();}
        }
        $insert=$db->prepare('INSERT INTO shop_product_variants (product_id,sku,name,option_one_name,option_one_value,option_two_name,option_two_value,option_three_name,option_three_value,
            price_cents,currency,track_inventory,inventory_quantity,allow_backorder,fulfillment_type,fulfillment_provider,fulfillment_product_id,fulfillment_variant_id,fulfillment_data,is_active,sort_order)
            VALUES (?,?,?,?,?,?,?,?,?,?,"usd",0,0,0,"provider",?,?,?,?,?,?)');
        $link=$db->prepare('INSERT INTO shop_product_variant_values (variant_id,option_id,option_value_id,sort_order) VALUES (?,?,?,?)');
        $skuCheck=$db->prepare('SELECT id FROM shop_product_variants WHERE sku=? LIMIT 1');
        foreach ($plan['rows'] as $sort=>$row) {
            $sku=$row['sku'];$skuCheck->execute([$sku]);
            if ($sku===''||mb_strlen($sku)>120||$skuCheck->fetchColumn()) $sku=admin_shop_unique_sku($db,strtoupper($provider).'-'.$id.'-'.$row['id']);
            $slots=[];foreach ($row['options'] as $name=>$value) {$slots[]=$name;$slots[]=$value;}
            $slots=array_pad($slots,6,null);
            $data=json_encode(['storefront_availability'=>'standard','low_stock_threshold'=>5,'max_per_order'=>0,'provider_sku'=>$row['sku']],JSON_THROW_ON_ERROR);
            $insert->execute([$productId,$sku,$row['name'],...$slots,$row['price_cents'],$provider,$id,$row['id'],$data,(int)$row['active'],$sort+1]);
            $variantId=(int)$db->lastInsertId();$i=0;
            foreach ($row['options'] as $name=>$value) $link->execute([$variantId,$optionIds[$name],$values[$name][$value],$i++]);
        }
        if ($plan['thumbnail']!=='') {
            $q=$db->prepare('INSERT INTO shop_product_images (product_id,image_url,alt_text,is_primary,sort_order) VALUES (?,?,?,1,0)');
            $q->execute([$productId,$plan['thumbnail'],mb_substr($plan['name'],0,200)]);
            $q=$db->prepare('UPDATE shop_products SET primary_image_url=? WHERE id=?');$q->execute([$plan['thumbnail'],$productId]);
        }
        $saved=admin_shop_product($db,$productId);$variants=admin_shop_product_variants($db,$productId);
        if (($saved['status']??'')!=='draft'||count($variants)!==count($plan['rows'])) throw new RuntimeException('Draft verification failed.');
        foreach ($variants as $i=>$v) {
            $row=$plan['rows'][$i];
            if ((string)$v['fulfillment_product_id']!==$id||(string)$v['fulfillment_variant_id']!==$row['id']
                ||(int)$v['price_cents']!==$row['price_cents']||strtolower($v['fulfillment_provider'])!==$provider) throw new RuntimeException('Variant verification failed.');
        }
        admin_users_audit($db,$actor,null,'shop.provider_draft_imported','Imported provider draft and verified exact variants.',
            ['product_id'=>$productId,'provider'=>$provider,'provider_product_id'=>$id,'variants'=>count($variants),'held'=>count($plan['held'])]);
        $db->commit();return $productId;
    } catch(Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
    finally {$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
}
