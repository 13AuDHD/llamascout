<?php
declare(strict_types=1);

require_once __DIR__ . '/place-pricing.php';
require_once __DIR__ . '/place-report.php';

/** Use the same applicable, published answers as the authorized report. */
function llama_public_fee_report_values(array $data): array
{
    $values=[];
    $keys=array_merge(array_filter(array_column(llama_fee_policy_catalog(),'field')),['discounts_available']);
    // Applicability rules consume the canonical form-shaped input.
    $input=llama_place_report_form_input_from_data($data);
    foreach ($keys as $key) {
        if (llama_place_report_answer_state($data,$key)==='answered' && llama_place_report_question_applicable($input,$key)) {
            $field=llama_report_question($key);
            if ($field && in_array('place',$field['report_scopes'] ?? [],true)) $values[$key]=llama_place_report_get_path($data,(string)$field['storage']);
        }
    }
    return $values;
}

function llama_public_fee_site_values(array $answers,array $effectiveValues): array
{
    $values=[];
    foreach (array_merge(array_filter(array_column(llama_fee_policy_catalog(),'field')),['discounts_available']) as $key) {
        if (($answers[$key]['state'] ?? '')==='answered' && !empty($answers[$key]['recorded'])
            && llama_place_report_question_applicable($effectiveValues,$key)) $values[$key]=$answers[$key]['value'];
    }
    return $values;
}

/** Display a resolved policy, never expose internal Site or season selectors.
 * The supplied vehicle amount is the already resolved, authorized rate;
 * no additional queries, and never fall back to a different charge source. */
function llama_public_fee_details(array $doc,array $values,?int $siteId=null,?int $seasonId=null,?float $vehicleAmount=null): array
{
    $catalog=llama_fee_policy_catalog();
    $basisLabels=['unknown'=>'Billing basis not reported','reservation'=>'per reservation','stay'=>'per stay','night'=>'per night','day'=>'per day','week'=>'per week','month'=>'per month','season'=>'per season','person'=>'per person','person_night'=>'per person / night','person_day'=>'per person / day','vehicle'=>'per vehicle','vehicle_night'=>'per vehicle / night','vehicle_day'=>'per vehicle / day','extra_vehicle_night'=>'per extra vehicle / night','extra_vehicle_stay'=>'per extra vehicle / stay','pass'=>'per pass','kwh'=>'per kWh','gallon'=>'per gallon','percent'=>''];
    $statusLabels=['required'=>'Required','conditional'=>'Conditional','optional'=>'Optional','included'=>'Included in rate','not_charged'=>'Not charged','unknown'=>'Applicability not reported'];
    $approved=$values['discounts_available'] ?? [];
    if (is_string($approved)) $approved=json_decode($approved,true);
    if (!is_array($approved)) $approved=[];
    $fees=llama_fee_policies_for_target($doc,$siteId,$seasonId);
    $discounts=llama_discount_policies_for_target($doc,$approved,$siteId,$seasonId);
    $project=static function(array $row) use ($catalog,$values,$vehicleAmount,$basisLabels,$statusLabels,$doc): array {
        $amount=null;
        if ($row['amount_source']==='fixed') $amount=$row['amount'];
        elseif ($row['amount_source']==='report') {
            $raw=$values[$catalog[$row['kind']]['field']] ?? null;
            if (is_numeric($raw) && is_finite((float)$raw) && (float)$raw>=0) $amount=(float)$raw;
        } elseif ($row['amount_source']==='vehicle_rate' && ($doc['profile']['mode'] ?? 'detailed')==='detailed') $amount=$vehicleAmount;
        $waived=in_array($row['status'],['included','not_charged'],true);
        $text=$waived?$statusLabels[$row['status']]:($amount===null?'Amount not reported':($row['basis']==='percent'?rtrim(rtrim(number_format($amount,4,'.',''),'0'),'.').'%':llama_pricing_money($amount)));
        if (!$waived && $basisLabels[$row['basis']]!=='') $text.=' · '.$basisLabels[$row['basis']];
        $details=[];
        if ($row['included_vehicles']!==null) $details[]=$row['included_vehicles'].' vehicle(s) included';
        if ($row['valid_days']!==null) $details[]='Pass valid for '.$row['valid_days'].' days';
        if ($row['kind']==='tax' && $row['basis']==='percent') $details[]=match($row['tax_base']) {'lodging'=>'Tax on lodging','lodging_and_mandatory_fees'=>'Tax on lodging and mandatory fees',default=>'Taxable base not reported'};
        if ($row['kind']==='deposit') $details[]=match($row['refundability']) {'refundable'=>'Refundable deposit','partially_refundable'=>'Partially refundable deposit','nonrefundable'=>'Nonrefundable deposit',default=>'Refundability not reported'};
        if ($row['kind']==='discount') $details[]='Applies to '.llama_discount_policy_targets()[$row['discount_target']];
        return ['name'=>$row['name'],'scope'=>$row['site_ids']?'Site-specific':'Place-wide',
            'status'=>$statusLabels[$row['status']],'amount_label'=>$text,'details'=>$details,
            'condition'=>$row['condition'],'notes'=>$row['notes'],'source_url'=>$row['source_url'],'verified_on'=>$row['verified_on']];
    };
    return ['fees'=>array_map($project,$fees),'discounts'=>array_map($project,$discounts)];
}
