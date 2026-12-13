<?php
declare(strict_types=1);

/** Shared US calendar, independent of campground prices and future branding.
 * Actual dates are the default. Federal observed dates are opt-in.
 * Federal definitions: 5 USC 6103 (nationwide annual holidays).
 */
function llama_calendar_events(): array
{
    static $events = [
        'new_years_day'=>['name'=>"New Year's Day",'kind'=>'federal','month'=>1,'day'=>1],
        'mlk_day'=>['name'=>'Martin Luther King Jr. Day','kind'=>'federal','month'=>1,'weekday'=>1,'nth'=>3],
        'presidents_day'=>['name'=>"Presidents' Day (Washington's Birthday)",'kind'=>'federal','month'=>2,'weekday'=>1,'nth'=>3],
        'memorial_day'=>['name'=>'Memorial Day','kind'=>'federal','month'=>5,'weekday'=>1,'nth'=>-1],
        'juneteenth'=>['name'=>'Juneteenth','kind'=>'federal','month'=>6,'day'=>19],
        'independence_day'=>['name'=>'Independence Day','kind'=>'federal','month'=>7,'day'=>4],
        'labor_day'=>['name'=>'Labor Day','kind'=>'federal','month'=>9,'weekday'=>1,'nth'=>1],
        'columbus_day'=>['name'=>'Columbus Day','kind'=>'federal','month'=>10,'weekday'=>1,'nth'=>2],
        'veterans_day'=>['name'=>'Veterans Day','kind'=>'federal','month'=>11,'day'=>11],
        'thanksgiving'=>['name'=>'Thanksgiving','kind'=>'federal','month'=>11,'weekday'=>4,'nth'=>4],
        'christmas_day'=>['name'=>'Christmas Day','kind'=>'federal','month'=>12,'day'=>25],
        'valentines_day'=>['name'=>"Valentine's Day",'kind'=>'event','month'=>2,'day'=>14],
        'earth_day'=>['name'=>'Earth Day','kind'=>'event','month'=>4,'day'=>22],
        'halloween'=>['name'=>'Halloween','kind'=>'event','month'=>10,'day'=>31],
        'national_llama_day'=>['name'=>'National Llama Day','kind'=>'event','month'=>12,'day'=>9],
        'christmas_eve'=>['name'=>'Christmas Eve','kind'=>'event','month'=>12,'day'=>24],
        'new_years_eve'=>['name'=>"New Year's Eve",'kind'=>'event','month'=>12,'day'=>31],
    ];
    return $events;
}

/** Civil calendar dates; no local timezone or external API dependency. */
function llama_calendar_event_date(string $id,int $year,bool $observed=false): string
{
    $event=llama_calendar_events()[$id]??null;
    if (!$event || $year<1 || $year>9999 || ($observed && $event['kind']!=='federal')) {
        throw new InvalidArgumentException('Invalid calendar event, year or observed-date choice.');
    }
    static $cache=[];
    $key=$id.':'.$year.':'.(int)$observed;
    if (isset($cache[$key])) return $cache[$key];
    $date=new DateTimeImmutable(sprintf('%04d-%02d-01',$year,$event['month']),new DateTimeZone('UTC'));
    if (isset($event['day'])) $date=$date->modify('+'.($event['day']-1).' days');
    elseif ($event['nth']===-1) {
        $date=$date->modify('last day of this month');
        $date=$date->modify('-'.(((int)$date->format('N')-$event['weekday']+7)%7).' days');
    } else {
        $offset=($event['weekday']-(int)$date->format('N')+7)%7+7*($event['nth']-1);
        $date=$date->modify('+'.$offset.' days');
    }
    if ($observed) {
        $date=match((int)$date->format('N')) {6=>$date->modify('-1 day'),7=>$date->modify('+1 day'),default=>$date};
    }
    return $cache[$key]=$date->format('Y-m-d');
}

/** Named holiday records hold a stable reference, never a guessed MM-DD. */
function llama_calendar_named_period(array $raw): array
{
    $id=$raw['calendar_event']??null;
    $observed=$raw['calendar_observed']??false;
    $event=is_string($id)?(llama_calendar_events()[$id]??null):null;
    if (!$event || !is_bool($observed) || ($observed && $event['kind']!=='federal')) {
        throw new InvalidArgumentException('Choose a valid named calendar event.');
    }
    return ['name'=>$event['name'].($observed?' (observed)':''),'start'=>'','end'=>'','recurring'=>true,
        'calendar_event'=>$id,'calendar_observed'=>$observed];
}

/** The observed New Year's Day may occur in the previous calendar year. */
function llama_calendar_named_occurrence(array $period,string $night): ?array
{
    $year=(int)substr($night,0,4);
    foreach ([$year-1,$year,$year+1] as $candidate) {
        if ($candidate<1||$candidate>9999) continue;
        $date=llama_calendar_event_date($period['calendar_event'],$candidate,$period['calendar_observed']??false);
        if ($date===$night) return [$date,$date];
    }
    return null;
}

/** Small preview payload for the existing Admin dialog. Actual calculation
 * stays in PHP, including cross-year observed dates. */
function llama_calendar_picker_events(int $year): array
{
    $out=[];
    foreach (llama_calendar_events() as $id=>$event) {
        $actual=[];$observed=[];
        foreach ([$year-1,$year,$year+1,$year+2] as $y) {
            $actual[]=llama_calendar_event_date($id,$y);
            if ($event['kind']==='federal') $observed[]=llama_calendar_event_date($id,$y,true);
        }
        $out[$id]=['name'=>$event['name'],'kind'=>$event['kind'],'actual'=>$actual,'observed'=>$observed];
    }
    return $out;
}
