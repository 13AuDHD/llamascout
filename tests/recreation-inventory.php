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
$a='2027-04-01T00:00:00Z';
$b='2027-04-02T00:00:00Z';
$calendar = llama_rec_month('2027-04',[11=>['campsite_id'=>'11','availabilities'=>[$a=>'Available',$b=>'Not Reservable'],
    'quantities'=>[$a=>1]],12=>['campsite_id'=>'12','availabilities'=>[$a=>'Available'],'quantities'=>[$a=>0]]]);
rec_expect($calendar===[11=>['2027-04-01'=>'Available','2027-04-02'=>'Not reservable']]);
echo "Recreation inventory OK\n";
