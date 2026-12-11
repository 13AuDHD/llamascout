<?php
declare(strict_types=1);
require_once __DIR__ . '/research-scout-pilot.php';
require_once __DIR__ . '/ridb-site-answers.php';

function llama_research_individual_site_fields(bool $broad=false): array
{
    $editable = array_fill_keys(admin_place_campsite_field_keys(),true);
    $fields = [];
    foreach (llama_place_report_fields_for_scope('site') as $key=>$field) {
        if (!isset($editable[$key])) continue;
        $question = llama_research_inventory_question($field,'site',$broad);
        if ($question !== null) $fields[$key] = $question;
    }
    return $fields;
}

/** Research applies the same source translation as the normal Site baseline. */
function llama_research_individual_extract(array $attrs,array $record): array
{
    $facts = llama_ridb_site_answer_extract([['raw'=>$record,'attrs'=>$attrs]])['facts'];
    foreach ($facts as &$fact) unset($fact['source_label']);
    unset($fact);
    return $facts;
}
