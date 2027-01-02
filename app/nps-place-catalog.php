<?php
declare(strict_types=1);

/** Campground physical-address states are authoritative for this browse filter.
 * If absent, use the park's state coverage without inventing a campground state. */
function llama_nps_catalog_states(): array {
    return ['AL'=>'Alabama','AK'=>'Alaska','AZ'=>'Arizona','AR'=>'Arkansas','CA'=>'California','CO'=>'Colorado','CT'=>'Connecticut','DE'=>'Delaware','DC'=>'District of Columbia','FL'=>'Florida','GA'=>'Georgia','HI'=>'Hawaii','ID'=>'Idaho','IL'=>'Illinois','IN'=>'Indiana','IA'=>'Iowa','KS'=>'Kansas','KY'=>'Kentucky','LA'=>'Louisiana','ME'=>'Maine','MD'=>'Maryland','MA'=>'Massachusetts','MI'=>'Michigan','MN'=>'Minnesota','MS'=>'Mississippi','MO'=>'Missouri','MT'=>'Montana','NE'=>'Nebraska','NV'=>'Nevada','NH'=>'New Hampshire','NJ'=>'New Jersey','NM'=>'New Mexico','NY'=>'New York','NC'=>'North Carolina','ND'=>'North Dakota','OH'=>'Ohio','OK'=>'Oklahoma','OR'=>'Oregon','PA'=>'Pennsylvania','RI'=>'Rhode Island','SC'=>'South Carolina','SD'=>'South Dakota','TN'=>'Tennessee','TX'=>'Texas','UT'=>'Utah','VT'=>'Vermont','VA'=>'Virginia','WA'=>'Washington','WV'=>'West Virginia','WI'=>'Wisconsin','WY'=>'Wyoming','AS'=>'American Samoa','GU'=>'Guam','MP'=>'Northern Mariana Islands','PR'=>'Puerto Rico','VI'=>'U.S. Virgin Islands'];
}
function llama_nps_catalog_state_scope(array $addresses,string $coverage): array {
    $allowed=llama_nps_catalog_states();$physical=[];
    foreach($addresses as $a){
        if(!is_array($a)||strcasecmp((string)($a['type']??''),'Physical')!==0)continue;
        $code=strtoupper(trim((string)($a['stateCode']??'')));
        if(isset($allowed[$code]))$physical[$code]=true;
    }
    if($physical){$codes=array_keys($physical);sort($codes);return ['states'=>$codes,'basis'=>'address'];}
    $codes=[];foreach(explode(',',$coverage) as $value){$code=strtoupper(trim($value));if(isset($allowed[$code]))$codes[$code]=true;}
    $codes=array_keys($codes);sort($codes);return ['states'=>$codes,'basis'=>$codes?'park':'unknown'];
}
function llama_nps_catalog_page(array $rows,string $query,string $state,int $page): array {
    $query=trim($query);$state=strtoupper(trim($state));
    if($state!==''&&$state!=='UNKNOWN'&&!isset(llama_nps_catalog_states()[$state]))throw new InvalidArgumentException('Choose a valid state filter.');
    $filtered=array_values(array_filter($rows,static function($r)use($query,$state){
        if($state==='UNKNOWN'&&$r['states'])return false;
        if($state!==''&&$state!=='UNKNOWN'&&!in_array($state,$r['states'],true))return false;
        return $query===''||mb_stripos((string)$r['record_name'],$query)!==false||strcasecmp((string)$r['park_code'],$query)===0||strcasecmp((string)$r['record_id'],$query)===0;
    }));
    $total=count($filtered);$pages=max(1,(int)ceil($total/30));$page=max(1,min($page,$pages));
    return ['rows'=>array_slice($filtered,($page-1)*30,30),'total'=>$total,'page'=>$page,'pages'=>$pages];
}
function llama_nps_catalog_browse(PDO $cache,string $query,string $state,int $page): array {
    $parks=[];
    $q=$cache->query("SELECT park_code,record_name,JSON_UNQUOTE(JSON_EXTRACT(source_json,'$.states')) AS coverage FROM nps_raw_records WHERE resource_type='parks'");
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        $key=strtolower((string)$r['park_code']);
        $parks[$key]=['name'=>(string)$r['record_name'],'coverage'=>(string)($r['coverage']??'')];
    }
    // Only small identity/address metadata is read, not the complete JSON records.
    $q=$cache->query("SELECT record_id,park_code,record_name,source_hash,JSON_EXTRACT(source_json,'$.addresses') AS addresses FROM nps_raw_records WHERE resource_type='campgrounds' ORDER BY record_name,record_id,park_code");
    $rows=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        $park=$parks[strtolower((string)$r['park_code'])]??[];
        $addresses=json_decode((string)$r['addresses'],true);
        $scope=llama_nps_catalog_state_scope(is_array($addresses)?$addresses:[],(string)($park['coverage']??''));
        unset($r['addresses']);$rows[]=$r+$scope+['park_name'=>$park['name']??''];
    }
    $result=llama_nps_catalog_page($rows,$query,$state,$page);$result['catalog_total']=count($rows);return $result;
}
