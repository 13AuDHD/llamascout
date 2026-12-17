<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/place-report.php';
require_once dirname(__DIR__) . '/ridb-site-answers.php';

function llama_place_report_campsite_feature_value(array $site, string $key): mixed
{
    $fallback = null;

    foreach ((array) ($site['features'] ?? []) as $feature) {
        if ((string) ($feature['feature_key'] ?? '') !== $key) {
            continue;
        }

        $value = $feature['feature_value'] ?? null;
        $provider = strtolower(trim((string) ($feature['source_provider'] ?? '')));

        if (str_contains($provider, 'llama scout')) {
            return $value;
        }

        if ($fallback === null) {
            $fallback = $value;
        }
    }

    return $fallback;
}

function llama_place_report_campsite_bool_form_value(mixed $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }

    if (is_bool($value)) {
        return $value ? '1' : '0';
    }

    $normalized = strtoupper(trim((string) $value));

    if (in_array($normalized, ['1', 'Y', 'YES', 'TRUE'], true)) {
        return '1';
    }

    if (in_array($normalized, ['0', 'N', 'NO', 'FALSE'], true)) {
        return '0';
    }

    return llama_place_report_unknown_token();
}

function llama_place_report_campsite_surface_form_value(mixed $value): ?string
{
    $text = strtolower(trim((string) $value));

    if ($text === '' || in_array($text, ['n/a', 'na', 'none'], true)) {
        return null;
    }

    return match (true) {
        str_contains($text, 'concrete') => 'concrete',
        str_contains($text, 'paved'),
        str_contains($text, 'asphalt') => 'paved',
        str_contains($text, 'loose gravel'), str_contains($text, 'loose-gravel') => 'loose-gravel',
        str_contains($text, 'gravel') => 'graded-gravel',
        str_contains($text, 'packed') && str_contains($text, 'dirt') => 'hard-packed-dirt',
        str_contains($text, 'dirt') => 'dirt',
        str_contains($text, 'sand') => 'sand',
        str_contains($text, 'rock') => 'rock',
        str_contains($text, 'grass') => 'grass',
        str_contains($text, 'mixed') => 'mixed',
        default => null,
    };
}

function llama_place_report_campsite_grade_form_value(mixed $value): ?string
{
    $text = strtolower(trim((string) $value));

    if ($text === '' || in_array($text, ['n/a', 'na', 'none'], true)) {
        return null;
    }

    return match (true) {
        str_contains($text, 'very steep') => 'very-steep',
        str_contains($text, 'steep') => 'steep',
        str_contains($text, 'moderate') => 'moderate',
        str_contains($text, 'slight') => 'slight',
        str_contains($text, 'level') => 'level',
        str_contains($text, 'var') => 'varies',
        default => null,
    };
}

function llama_place_report_campsite_electric_service_form_value(mixed $value): ?string
{
    return llama_ridb_site_answer_value('electric',(string)$value);
}

/**
 * RIDB lists officially permitted camping equipment per Site. A named Tent
 * entry is affirmative evidence for canonical tent suitability. Never infer
 * an RV/Trailer permission from Tent (the inverse requires its own evidence).
 *
 * This is the same feature collection used for the public equipment pills.
 */
function llama_place_report_campsite_permits_tent(array $site): bool
{
    foreach ((array) ($site['features'] ?? []) as $feature) {
        if ((string) ($feature['feature_key'] ?? '') !== 'permitted_equipment'
            || (int) ($feature['is_active'] ?? 1) !== 1) {
            continue;
        }
        $provider = strtolower(trim((string) ($feature['source_provider'] ?? '')));
        if (!str_contains($provider, 'ridb')
            && !str_contains($provider, 'recreation.gov')) {
            continue;
        }
        $name = strtolower(trim((string) ($feature['feature_value'] ?? '')));
        if (preg_match('/^tents?(?:\s+.*)?$/D', $name) === 1) {
            return true;
        }
    }
    return false;
}

/** Use exact source measurements, not driveway length or ambiguous old report answers. */
function llama_place_report_campsite_length_values(array $site): array
{
    $values = [];
    $isRidb = static fn (mixed $provider): bool =>
        str_contains(strtolower((string)$provider), 'ridb')
        || str_contains(strtolower((string)$provider), 'recreation.gov');
    $add = static function (string $key, mixed $raw) use (&$values): void {
        $length = llama_ridb_length_feet($raw);
        // A conflicting or invalid source is not an answer.
        $values[$key][] = $length;
    };
    $legacyCombined=$isRidb($site['source_provider'] ?? '') ? ($site['max_vehicle_length_ft']??null) : null;
    foreach ((array)($site['features'] ?? []) as $feature) {
        if ((int)($feature['is_active'] ?? 1) !== 1 || !$isRidb($feature['source_provider'] ?? '')) continue;
        $type = (string)($feature['feature_key'] ?? '');
        $qualifier = trim((string)($feature['qualifier'] ?? ''));
        if ($type === 'permitted_equipment') {
            $name = strtolower(trim((string)($feature['feature_value'] ?? '')));
            $key = match ($name) {
                'rv/motorhome', 'rv / motorhome', 'motorhome', 'motor home' => 'max_motorhome_length_feet',
                'trailer', 'travel trailer', 'camping trailer', 'travel trailer/camping trailer' => 'max_trailer_length_feet',
                default => null,
            };
            // Generic RV, fifth-wheel and pop-up limits may differ from
            // the explicitly reported motorhome or travel-trailer limit.
            if ($key !== null && preg_match('/^Maximum length:\\s*(.+)$/iD',$qualifier,$m)) {
                $add($key,$m[1]);
            }
            continue;
        }
        if ($type === 'source_attribute') {
            $type = (string)(llama_ridb_normalization_match($qualifier)['canonical'] ?? '');
        }
        $key = match ($type) {
            'max_vehicle_length' => 'max_combined_length_feet',
            'max_motorhome_length' => 'max_motorhome_length_feet',
            'max_trailer_length' => 'max_trailer_length_feet',
            default => null,
        };
        if ($key !== null) $add($key,$feature['feature_value'] ?? null);
    }
    if (!isset($values['max_combined_length_feet']) && $legacyCombined!==null) {
        $add('max_combined_length_feet',$legacyCombined);
    }
    $result = [];
    foreach (['max_combined_length_feet','max_motorhome_length_feet','max_trailer_length_feet'] as $key) {
        if (!isset($values[$key])) continue;
        $amounts=$values[$key];
        if (!in_array(null,$amounts,true) && count(array_unique($amounts,SORT_REGULAR)) === 1) {
            $result[$key] = (string)$amounts[0];
        }
    }
    return $result;
}

/** Resolve only imported utility answers; used by both pricing and the full questionnaire. */
function llama_place_report_campsite_utility_values(array $site): array
{
    $values=[];
    foreach (
        [
            'hookup_electric' => 'electric_hookup',
            'hookup_water' => 'water_hookup',
            'hookup_sewer' => 'sewer_hookup',
        ]
        as $fieldKey => $siteKey
    ) {
        $value = llama_place_report_campsite_bool_form_value($site[$siteKey] ?? null);

        if ($value !== null) {
            $values[$fieldKey] = $value;
        }
    }

    $electricService = llama_ridb_site_answer_value('electric',(string)($site['electric_service']??''));
    $hookupStatus = strtolower(trim((string) ($site['hookup_status'] ?? '')));
    $electric = $values['hookup_electric'] ?? null;
    $provider = strtolower(trim((string)($site['source_provider']??'')));
    $sourceUtilities=[];
    foreach ($site['features']??[] as $feature) {
        $source=strtolower(trim((string)($feature['source_provider']??'')));
        $key=(string)($feature['feature_key']??'');
        if ((int)($feature['is_active']??1)!==1 || !in_array($source,['ridb','recreation.gov / ridb'],true)) continue;
        if ($key==='source_attribute') $key=llama_ridb_normalization_match((string)($feature['qualifier']??''))['canonical']??$key;
        if (in_array($key,llama_ridb_site_utility_keys(),true)) {
            $sourceUtilities[$key][]=['value'=>$feature['feature_value']??''];
        }
    }
    $rawType=in_array($provider,['ridb','recreation.gov / ridb'],true)?(string)($site['raw_site_type']??''):'';
    if ($sourceUtilities) {
        // Fresh source evidence takes precedence over lossy provider-owned
        // summary columns. Direct Scout/Admin answers are resolved afterwards.
        $sourceHookups=llama_ridb_site_hookup_evidence($sourceUtilities,$rawType);
        foreach (['electric','water','sewer'] as $utility) {
            if (!in_array($utility,$sourceHookups['observed'],true)) continue;
            $field='hookup_'.$utility;
            unset($values[$field]);
            if ($sourceHookups[$utility]!==null) $values[$field]=$sourceHookups[$utility];
        }
        $electric=$values['hookup_electric']??null;
        if (in_array('electric',$sourceHookups['observed'],true)) $electricService=$sourceHookups['service'];
        $hookupStatus=''; // Never revive a stale summary after resolving source evidence.
        $values=array_replace($values,llama_ridb_site_utility_answers($sourceHookups));
    } else {
        $typeElectric=llama_ridb_site_type_electric($rawType);
        if ($typeElectric!==null && $electric!==null && $electric!==$typeElectric) {
            unset($values['hookup_electric']);
            $electric=null; $electricService=null; $hookupStatus='';
        } elseif ($electric===null && $typeElectric!==null) {
            $electric=$typeElectric;
            $values['hookup_electric']=$electric;
        }
    }
    if ($electric==='0' && $electricService===null) $electricService='none';
    if ($electric==='1' && $electricService===null && !$sourceUtilities) $electricService='unspecified';
    if ($electricService!==null && !($electric==='0' && $electricService!=='none')
        && !($electric==='1' && $electricService==='none')) {
        $values['hookup_electric_service']=$electricService;
    }
    // Status is a summary, not proof of unavailable individual utilities.
    $utilityValues=[$electric,$values['hookup_water']??null,$values['hookup_sewer']??null];
    if (in_array('1',$utilityValues,true) || ($electricService!==null && $electricService!=='none')) {
        $values['site_hookups_available']='1';
    } elseif ($utilityValues===['0','0','0']) {
        $values['site_hookups_available']='0';
    } elseif (in_array($hookupStatus,['full','electric_water','electric_only','water_only'],true)
        && !in_array('0',$utilityValues,true)) {
        $values['site_hookups_available']='1';
    } elseif ($hookupStatus==='none' && !in_array('1',$utilityValues,true)) {
        $values['site_hookups_available']='0';
    }

    return $values;
}

function llama_place_report_campsite_imported_form_values(array $site,bool $deriveFire=true): array
{
    $values = llama_place_report_campsite_length_values($site);

    $accessible = strtolower(trim((string) ($site['accessible_status'] ?? '')));

    if ($accessible === 'yes') {
        $values['site_accessible'] = '1';
    } elseif ($accessible === 'no') {
        $values['site_accessible'] = '0';
    }
    // Mapping/import placeholders (including the database default 'unknown')
    // are not an official accessibility designation. Leave the question unanswered.

    // RIDB facility-specific details are Site facts, not independent cards.
    // Do not add these as persisted duplicate answers; direct Scout/Admin
    // answers continue to override imported values in the canonical model.
    foreach ([
        'site_loop' => 'ridb_loop',
        'site_type_of_use' => 'ridb_type_of_use',
    ] as $canonicalKey => $ridbFeatureKey) {
        $value = trim((string) (
            llama_place_report_campsite_feature_value($site, $ridbFeatureKey) ?? ''
        ));
        if ($value !== '') {
            $values[$canonicalKey] = $canonicalKey === 'site_type_of_use'
                ? llama_place_report_site_use_value($value)
                : $value;
        }
    }

    // A canonical picnic unit establishes day-use, unless the source explicitly
    // provides a Type of use. Curated report values still override this baseline.
    if (!isset($values['site_type_of_use']) && ($site['site_type'] ?? '') === 'picnic_site') {
        $values['site_type_of_use'] = 'DAY-USE';
    }

    $simple = [
        'max_people' => 'max_people',
        'site_length_feet' => 'site_length_ft',
        'site_width_feet' => 'site_width_ft',
        'parking_length_feet' => 'driveway_length_ft',
        'overhead_clearance_feet' => 'overhead_clearance_ft',
        'tent_pad_length_feet' => 'tent_pad_length_ft',
        'tent_pad_width_feet' => 'tent_pad_width_ft',
    ];

    foreach ($simple as $fieldKey => $siteKey) {
        if (($site[$siteKey] ?? null) !== null && $site[$siteKey] !== '') {
            $values[$fieldKey] = (string) $site[$siteKey];
        }
    }

    $maxVehicles = (int) ($site['max_vehicles'] ?? 0);

    if ($maxVehicles > 0) {
        $values['vehicle_capacity'] = (string) $maxVehicles;
    }

    $surface = llama_place_report_campsite_surface_form_value($site['driveway_surface'] ?? null);

    if ($surface !== null) {
        $values['parking_surface'] = $surface;
    }

    $grade = llama_place_report_campsite_grade_form_value($site['driveway_grade'] ?? null);

    if ($grade !== null) {
        $values['parking_grade'] = $grade;
    }

    $tentPad = llama_place_report_campsite_bool_form_value($site['tent_pad'] ?? null);
    if ($tentPad !== null) $values['tent_pad']=$tentPad;
    $values=array_replace($values,llama_place_report_campsite_utility_values($site));

    $parkingStyle = strtolower(trim((string) ($site['parking_style'] ?? '')));

    if (in_array($parkingStyle,['pull_through','back_in','pull_in','parallel'],true)) {
        $values['pull_through'] = $parkingStyle === 'pull_through' ? '1' : '0';
        $values['back_in'] = $parkingStyle === 'back_in' ? '1' : '0';
        $values['parallel'] = $parkingStyle === 'parallel' ? '1' : '0';
    }

    /*
     * Imported campsite type provides the initial broad equipment suitability
     * values. Explicit Scout/Admin overrides loaded below still win.
     */
    $siteType = strtolower(trim((string) ($site['site_type'] ?? '')));
    $rawSiteType = strtoupper(trim((string) ($site['raw_site_type'] ?? '')));

    $isTentOnly =
        $siteType === 'tent_site'
        || str_contains($rawSiteType, 'TENT ONLY');

    $isEquestrian = $siteType === 'equestrian_site' || str_contains($rawSiteType, 'EQUESTRIAN')
        || preg_match('/\bHORSE\s+(?:CAMP|SITE)\b/',$rawSiteType) === 1;
    $isStandard = !$isEquestrian && (
        $siteType === 'mixed_site'
        || str_contains($rawSiteType, 'STANDARD'));

    $isRvOnly =
        $siteType === 'rv_site'
        || str_contains($rawSiteType, 'RV ONLY');

    // RIDB's explicit Tent permission (and its recorded tent-pad flag) are
    // positive Site-level evidence, even when the broad type says RV Site.
    // Keep raw source facts; manual Scout/Admin exceptions still override
    // this baseline through the existing canonical winner selection.
    $hasTentPermission = llama_place_report_campsite_permits_tent($site);
    $hasTentPad = llama_place_report_campsite_bool_form_value(
        $site['tent_pad'] ?? null
    ) === '1';

    if ($isTentOnly) {
        // "Tent Only" and "Walk-in Tent" do not permit an RV or trailer.
        $values['tent_camping_suitable'] = '1';
        $values['rv_suitable'] = '0';
    } elseif ($isStandard) {
        // Standard, including "Standard Nonelectric", allows the usual
        // combination of tent, RV, trailer and vehicle camping.
        $values['tent_camping_suitable'] = '1';
        $values['rv_suitable'] = '1';
    } elseif ($isRvOnly) {
        $values['rv_suitable'] = '1';
    }

    foreach (llama_ridb_site_equipment_permissions($site) as $key=>$permission) {
        if ($key==='site_allowed_setups' || !$isTentOnly || $key==='tent_camping_suitable') $values[$key]=$permission;
    }
    if ($hasTentPermission || $hasTentPad) {
        $values['tent_camping_suitable'] = '1';
    }

    foreach (
        [
            'capacity_size_rating',
            'site_rating',
            'condition_rating',
            'location_rating',
        ]
        as $featureKey
    ) {
        $value = llama_place_report_campsite_feature_value($site, $featureKey);

        if ($value !== null && trim((string) $value) !== '') {
            $values[$featureKey] = trim((string) $value);
        }
    }

    $double = llama_place_report_campsite_bool_form_value(
        llama_place_report_campsite_feature_value($site, 'double_driveway')
    );

    if ($double !== null) {
        // The retired yes/no question supplies positive parking-size evidence only.
        if ($double==='1') $values['parking_size']='double';
    }

    $hike = llama_place_report_campsite_feature_value($site, 'hike_in_distance');

    if (
        $hike !== null
        && preg_match('/-?\d+(?:\.\d+)?/', (string) $hike, $match) === 1
    ) {
        $values['hike_in_distance_feet'] = $match[0];
    }

    // Existing and newly imported feature rows become target-local answers.
    // No additional report, research run, cache download or write is required.
    $extracted = llama_ridb_site_feature_answers($site);
    foreach ($extracted['blocked'] as $key=>$_) unset($values[$key]);
    foreach ($extracted['facts'] as $key=>$fact) {
        $values[$key] = $fact['value'];
    }

    if ($deriveFire && ($values['amenity_fire_ring']??null)==='1' && !isset($extracted['blocked']['campfire_allowed'])) {
        $values['campfire_allowed']??='1';
    }
    return $values;
}


/** Imported facts are a baseline only; direct Scout overrides take precedence. */
function llama_place_report_campsite_answers(array $site, array $overrides = [],bool $deriveFire=true): array
{
    $answers = llama_place_report_campsite_imported_form_values($site,false);
    $ring=$overrides['amenity_fire_ring']??$answers['amenity_fire_ring']??null;
    if ($deriveFire && (string)$ring==='1' && !isset($answers['campfire_allowed'])
        && !isset(llama_ridb_site_feature_answers($site)['blocked']['campfire_allowed'])) {
        $answers['campfire_allowed']='1';
    }
    $number = trim((string) ($site['site_code'] ?? ''));
    if ($number !== '') { $answers['site_number'] = $number; }
    return array_replace($answers, $overrides);
}

