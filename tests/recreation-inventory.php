<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__).'/app/recreation-refresh.php';
function rec_expect(bool $ok): void {
    if (!$ok) throw new LogicException('Failed test at line '.debug_backtrace()[0]['line']);
}
$site = ['facility_id'=>'1','campsite_id'=>'11','type_of_use'=>'Overnight','campsite_type'=>'STANDARD ELECTRIC',
    'is_deactivated'=>false,'fee_templates'=>['Walk In'=>'north']];
$season = ['facility_id'=>'1','season_type'=>'Walk In','season_start'=>'2027-04-01T00:00:00Z',
    'season_end'=>'2027-04-30T00:00:00Z','price_map'=>['north'=>0,'south'=>20],'rate_map'=>[]];
foreach ($season['price_map'] as $key=>$price) {
    $season['rate_map'][$key] = ['template_id'=>$key,'site_type'=>'STANDARD ELECTRIC','per_night'=>$price];
}
$sites = [$site,['campsite_id'=>'12','fee_templates'=>['Walk In'=>'south']]+$site,
    ['campsite_id'=>'13','fee_templates'=>[]]+$site,['campsite_id'=>'14','campsite_type'=>'MANAGEMENT']+$site,
    ['campsite_id'=>'15','facility_id'=>'2']+$site,['campsite_id'=>'16','is_deactivated'=>true]+$site];
$rates = llama_rec_rates('1',$sites,[$season]);
rec_expect(count($rates)===3 && $rates[11]['rates']===[['2027-04-01','2027-04-30',0]]);
rec_expect($rates[12]['rates'][0][2]===2000 && !$rates[13]['rates']);
$season['rate_map']['south']['per_person']=10;
rec_expect(!llama_rec_rates('1',$sites,[$season])[12]['rates']);
// Allen Springs style: two templates, a $2 holiday increment and a
// future fee that becomes effective between the two published periods.
unset($season['rate_map']['south']['per_person']);
$season['rate_map']['south']['holiday']=2;
$season['rate_map']['south']['weekend']=3;
$future=$season['rate_map']['south'];
$future['per_night']=24;
$future['effective_date']='2027-05-01T00:00:00Z';
$season['rate_map']['south']['future_fees']=$future;
$may=array_replace($season,['season_start'=>'2027-05-01T00:00:00Z','season_end'=>'2027-05-31T00:00:00Z']);
$rates=llama_rec_rates('1',$sites,[$season,$may]);
rec_expect($rates[12]['rates']===[['2027-04-01','2027-04-30',2000,2300,2200],['2027-05-01','2027-05-31',2400,2700,2600]]);
rec_expect($rates[11]['rates'][0]===['2027-04-01','2027-04-30',0]);
$may['rate_map']['south']['future_fees']['effective_date']='2027-05-15T00:00:00Z';
rec_expect(!llama_rec_rates('1',$sites,[$may])[12]['rates']);
$a='2027-04-01T00:00:00Z';
$b='2027-04-02T00:00:00Z';
$calendar = llama_rec_month('2027-04',[11=>['campsite_id'=>'11','availabilities'=>[$a=>'Available',$b=>'Not Reservable'],
    'quantities'=>[$a=>1]],12=>['campsite_id'=>'12','availabilities'=>[$a=>'Available'],'quantities'=>[$a=>0]]]);
rec_expect($calendar===[11=>['2027-04-01'=>'Available','2027-04-02'=>'Not reservable']]);
echo "Recreation inventory OK\n";

$full=['name'=>'Peak Season','start'=>'2026-01-01','end'=>'2026-12-31'];
$next=['name'=>'Peak Season','start'=>'2027-01-01','end'=>'2027-12-31'];
rec_expect(llama_rec_annual([$full,$next],'2026-12-17'));
rec_expect(!llama_rec_annual([$next],'2026-12-17'));
rec_expect(!llama_rec_annual([$full,['name'=>'Closed']+$next],'2026-12-17'));
rec_expect(!llama_rec_annual([['name'=>'Closed']+$full],'2026-12-17'));
rec_expect(!llama_rec_annual([$full,['start'=>'2027-05-14','end'=>'2027-09-18']+$next],'2026-12-17'));
rec_expect(!llama_rec_annual([$full,$full],'2026-12-17'));
$amenities=llama_ridb_place_amenity_columns('It has vault toilets, drinking water, picnic tables, and fire rings.');
rec_expect($amenities===['toilets'=>1,'toilet_type'=>'pit','potable_water'=>1,'picnic_table'=>1,'fire_ring'=>1]);
rec_expect(!llama_camp_site_defaults('Most sites have a fire ring.',true));
rec_expect(!llama_camp_site_defaults('Each site has a rock fire ring.',true));
rec_expect(!llama_camp_site_defaults('Each site has a fire ring.',false));
rec_expect(!llama_camp_site_defaults('Fires are allowed in fire rings.',true));
rec_expect(llama_camp_site_defaults('Every campsite has a steel fire ring.',false)[0]['attribute_value']==='Yes');
rec_expect(llama_camp_site_defaults('Each site has no fire ring.',true)[0]['attribute_value']==='No');

// Brick House Campground's live metadata has a valid ID but a blank timezone.
$brickHouse='10145499';
$brickInfo=['facility_id'=>$brickHouse,'state'=>'South Carolina','facility_time_zone'=>''];
$brickSite=array_replace($site,['facility_id'=>$brickHouse]);
$brickSeason=array_replace($season,['facility_id'=>$brickHouse]);
$brickFetch=static fn($path)=>match($path) {
    "campgrounds/$brickHouse"=>['campground'=>$brickInfo],
    "campgrounds/$brickHouse/rates"=>['rates_list'=>[$brickSeason]],
    "campgrounds/$brickHouse/campsites"=>['campsites'=>[$brickSite]],
};
$brickData=llama_rec_download($brickHouse,'rates',$brickFetch);
rec_expect($brickData['zone']==='America/New_York');
rec_expect(llama_rec_download($brickHouse,'rates',$brickFetch,static function (): never {
    throw new LogicException('A provider state must not trigger a local lookup.');
})['zone']==='America/New_York');

// Tom Merrill has a verified Louisiana place link even if upstream blanks both fields.
$tom='10052170';
$tomSite=array_replace($site,['facility_id'=>$tom]);
$tomFetch=static fn($path)=>match($path) {
    "campgrounds/$tom"=>['campground'=>['facility_id'=>$tom,'state'=>'','facility_time_zone'=>'']],
    "campgrounds/$tom/rates"=>['rates_list'=>[]],
    "campgrounds/$tom/campsites"=>['campsites'=>[$tomSite]],
};
rec_expect(llama_rec_download($tom,'rates',$tomFetch,static fn()=> 'Louisiana')['zone']==='America/Chicago');
foreach (['','Florida'] as $linkedState) {
    try {
        llama_rec_download($tom,'rates',$tomFetch,static fn()=> $linkedState);
        rec_expect(false);
    } catch (UnexpectedValueException $expected) {}
}

rec_expect($brickData['sites'][11]['rates']===[['2027-04-01','2027-04-30',0]]);
rec_expect(llama_rec_facility_zone(['state'=>'CO'])->getName()==='America/Denver');
rec_expect(llama_rec_facility_zone(['state'=>'Florida','facility_time_zone'=>'America/Chicago'])->getName()==='America/Chicago');
foreach (['Florida','Arizona',''] as $ambiguous) {
    try {
        llama_rec_facility_zone(['state'=>$ambiguous,'facility_time_zone'=>'']);
        rec_expect(false);
    } catch (UnexpectedValueException $expected) {}
}
try {
    llama_rec_download($brickHouse,'rates',static fn($path)=>['campground'=>['facility_id'=>'999','state'=>'SC']]);
    rec_expect(false);
} catch (UnexpectedValueException $expected) {
    rec_expect($expected->getMessage()==='Missing or mismatched campground');
}

// Barnes Field provider values are increments, not total tier prices.
// Forest Service fee description confirms 50, 61, 72, 83, 94 per group.
$groupSite=array_replace($site,['campsite_type'=>'GROUP STANDARD NONELECTRIC',
    'fee_templates'=>['Peak'=>'group','Walk In'=>'group'],
    'attributes'=>[['attribute_code'=>'max_num_people','attribute_value'=>'40'],
                   ['attribute_code'=>'min_num_people','attribute_value'=>'1']]]);
$groupRate=['template_id'=>'group','site_type'=>'GROUP STANDARD NONELECTRIC','per_night'=>0,'per_person'=>0,
    'group_fees'=>[1=>50,11=>11,21=>11,31=>11,41=>11]];
$groupSeason=array_replace($season,['season_type'=>'Peak','price_map'=>['group'=>0],'rate_map'=>['group'=>$groupRate]]);
$groupData=llama_rec_rates('1',[$groupSite],[$groupSeason]);
rec_expect(!$groupData[11]['rates'] && array_column($groupData[11]['group_rates'][0]['tiers'],'cents')===[5000,6100,7200,8300]);
rec_expect(array_column($groupData[11]['group_rates'][0]['tiers'],'max_people')===[10,20,30,40]);
$short=$groupSite;$short['attributes'][0]['attribute_value']='10';
rec_expect(llama_rec_rates('1',[$short],[$groupSeason])[11]['group_rates'][0]['tiers']===[['min_people'=>1,'max_people'=>10,'cents'=>5000]]);
$walk=array_replace($groupSeason,['season_type'=>'Walk In']);
$walkData=llama_rec_rates('1',[$groupSite],[$walk]);
rec_expect(!$walkData[11]['rates'] && !$walkData[11]['group_rates'] && $walkData[11]['fee_evidence'][0][2]==='paid');
rec_expect(llama_rec_import_fee_status($walkData,llama_rec_periods('1',[$walk]))==='paid');
rec_expect(llama_rec_import_fee_status($walkData,[])===null);
rec_expect(llama_rec_camping_rate_status(['per_night'=>0,'per_person'=>12])==='paid');
rec_expect(llama_rec_camping_rate_status(['per_night'=>0,'group_fees'=>[2=>10]])===null);
rec_expect(llama_rec_import_fee_status([['unit'=>'day','fee_evidence'=>[['2027-04-01','2027-04-30','paid']]]],llama_rec_periods('1',[$walk]))===null);
rec_expect(llama_rec_import_fee_status([['unit'=>'night','fee_evidence'=>[['2027-04-01','2027-04-30','free']]]],llama_rec_periods('1',[$walk]))===null);
$groupSchedule=llama_rec_tier_schedule([['period'=>['season_id'=>42],'tiers'=>$groupData[11]['group_rates'][0]['tiers']]], [['season_id'=>43,'price'=>25]]);
rec_expect(count($groupSchedule)===4 && $groupSchedule[2]['seasons'][1]==['season_id'=>42,'price'=>72]);
echo "Recreation group fees and classification OK\n";
