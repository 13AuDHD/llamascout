<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/place-report.php';
require_once __DIR__ . '/scoped-answers.php';
require_once __DIR__ . '/report-targets.php';
require_once __DIR__ . '/campsite-baseline.php';
require_once dirname(__DIR__) . '/place-campsites.php';

/** Compose a resolved Site with its imported baseline without writing either. */
function llama_place_report_with_campsite_baseline(array $resolved, array $site): array
{
    $resolved['overrides'] =
        (array) ($resolved['direct'] ?? []);

    $resolved['baseline'] =
        llama_place_report_campsite_answers(
            $site,[],false
        );

    // Infer ordinary use only after checking the actual ring and all
    // inherited and direct rules. A ring does not override a fire ban.
    $ring=$resolved['overrides']['amenity_fire_ring']??$resolved['baseline']['amenity_fire_ring']??null;
    if ((string)$ring==='1' && !array_key_exists('campfire_allowed',$resolved['inherited']??[])
        && !array_key_exists('campfire_allowed',$resolved['overrides'])
        && !array_key_exists('campfire_allowed',$resolved['baseline'])
        && !isset(llama_ridb_site_feature_answers($site)['blocked']['campfire_allowed'])) {
        $resolved['baseline']['campfire_allowed']='1';
    }

    $resolved['direct'] =
        array_replace(
            $resolved['baseline'],
            $resolved['overrides']
        );

    $resolved['values'] =
        array_replace(
            (array) ($resolved['inherited'] ?? []),
            $resolved['direct']
        );

    $siteId =
        (int) ($site['id'] ?? 0);

    $provider =
        trim(
            (string) (
                $site['source_provider']
                ?? ''
            )
        );

    $externalId =
        trim(
            (string) (
                $site['source_external_id']
                ?? ''
            )
        );

    foreach ($resolved['direct'] as $key => $_value) {
        $isOverride =
            array_key_exists(
                $key,
                $resolved['overrides']
            );

        $featureSource = null;
        if (!$isOverride) {
            // Feature-backed questions can have their own provider and date.
            // The remaining imported baseline questions use the Site facts
            // record and its source_updated_at value.
            foreach ((array) ($site['features'] ?? []) as $feature) {
                $sourceKey = match ((string) $key) {
                    'site_loop' => 'ridb_loop',
                    'site_type_of_use' => 'ridb_type_of_use',
                    default => (string) $key,
                };
                if ((string) ($feature['feature_key'] ?? '') !== $sourceKey
                    || (!is_array($_value) && (string) ($feature['feature_value'] ?? '') !== (string) $_value)) {
                    continue;
                }
                $featureProvider = trim((string) ($feature['source_provider'] ?? ''));
                if ($featureProvider === '' || str_contains(strtolower($featureProvider), 'llama scout')) {
                    continue;
                }
                $featureSource = $feature;
                break;
            }
        }

        $effectiveProvider = !$isOverride
            ? (trim((string) ($featureSource['source_provider'] ?? '')) ?: $provider)
            : '';

        $baselineImported =
            !$isOverride
            && $effectiveProvider !== ''
            && !str_contains(strtolower($effectiveProvider), 'llama scout');

        $resolved['provenance'][$key] = [
            'scope' =>
                'site',

            'source' =>
                'campsite_record',

            'id' =>
                $siteId,

            'origin_type' =>
                $isOverride
                    ? 'scoped_override'
                    : 'campsite_baseline',

            'imported' =>
                $baselineImported,

            'provider' =>
                !$isOverride
                    ? (trim((string) ($featureSource['source_provider'] ?? '')) ?: ($provider ?: null))
                    : null,

            'external_id' =>
                !$isOverride && $externalId !== ''
                    ? $externalId
                    : null,

            'source_updated_at' =>
                $baselineImported
                    ? ($featureSource['source_updated_at'] ?? $site['source_updated_at'] ?? null)
                    : null,
        ];
    }

    // A Site's own Type of use takes priority over inherited general
    // permission; preserve explicit Site permission, including permit/No.
    $permission=$resolved['direct']['overnight_camping_allowed']??null;
    $default=llama_place_report_overnight_default($resolved['direct']);
    if ($default!==null&&!in_array((string)$permission,['0','1','2','3'],true)
            &&($default==='0'||!in_array((string)($resolved['values']['overnight_camping_allowed']??''),['0','2','3'],true))) {
        $resolved['values']['overnight_camping_allowed']=$default;
        $resolved['provenance']['overnight_camping_allowed']=['scope'=>'site','source'=>'campsite_record','id'=>$siteId,'origin_type'=>'derived_overnight_use'];
    }
    return $resolved;
}

/** Caller verifies authentication, access and target; this service owns answer composition. */
function llama_place_report_target_model(PDO $db, int $placeId, array $target): array
{
    // The canonical Place reader owns legacy fallback, V3 precedence,
    // Unknown state, and normalization. Area and Site inheritance must not
    // build a second, independently interpreted Place answer map.
    $placeValues = [];
    foreach (llama_place_report_current_place_answers($db, $placeId) as $key => $answer) {
        if (empty($answer['recorded'])) {
            continue;
        }
        $placeValues[$key] = llama_place_report_current_answer_legacy_value($answer);
    }

    $scope = (string) $target['scope'];
    $source = (string) $target['source'];
    $id = (int) $target['id'];
    $resolved = llama_scoped_report_effective_answers($db, $placeId,
        $placeValues, $scope, $id, $source,
        !empty($target['parent_area_id']) ? (int) $target['parent_area_id'] : null);
    $resolved['overrides'] = $resolved['direct'];
    if ($scope === 'site' && $source === 'campsite_record') {
        $site = llama_place_campsite($db, $placeId, $id);
        if (!$site) { throw new InvalidArgumentException('Site not found.'); }
        $resolved = llama_place_report_with_campsite_baseline($resolved, $site);
    }
    return $resolved;
}
