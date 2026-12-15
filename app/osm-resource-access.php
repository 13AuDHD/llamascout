<?php
declare(strict_types=1);

/** Access and usefulness are independent. A free fixture can be restricted. */
function llama_osm_access_tokens(array $tags,string $key='access'): array {
    return array_values(array_filter(array_map(static fn($v)=>strtolower(trim($v)),explode(';',(string)($tags[$key]??''))),static fn($v)=>$v!==''));
}
function llama_osm_access_restricted(array $tags): bool {
    $restricted=['private','no','customers','permit','members','residents','employees','students','staff','guests','registered_guests','ticket','ticket_holders','authorized','destination'];
    foreach (['access','toilets:access','drinking_water:access'] as $key)
        if (array_intersect(llama_osm_access_tokens($tags,$key),$restricted)) return true;
    return false;
}
function llama_osm_access_public(array $tags): bool {
    $tokens=llama_osm_access_tokens($tags);
    return $tokens && !array_diff($tokens,['yes','public','permissive']) && !llama_osm_access_restricted($tags)
        && trim((string)($tags['access:conditional']??''))==='';
}
function llama_osm_fixture_services(array $services): bool {
    return (bool)$services && !array_diff($services,['potable_water','water_fill','bottle_refill','toilet','shower','laundry','dump_station','trash','public_trash']);
}
function llama_osm_access_fixture_reason(array $tags,array $services): ?string {
    if (llama_osm_access_restricted($tags)) return 'Restricted source access; not a public standalone Resource.';
    if (($tags['llama:context:kind']??'')==='campground') return 'Campground facility; associate with its Place.';
    if (!llama_osm_fixture_services($services)) return null;
    if (trim((string)($tags['access:conditional']??''))!=='') return 'Conditional access; verify public availability.';
    $kind=$tags['llama:context:kind']??'';
    if (in_array($kind,['theme_park','water_park','zoo','resort','military'],true)) return 'Restricted or admission-based property; verify public access outside gates.';
    if (in_array($kind,['campus','school','mall','hospital','stadium'],true) && !llama_osm_access_public($tags)) return 'Mapped institutional property; review standalone usefulness.';
    return null;
}

/** Strong evidence for reversible cleanup, even when property polygons are
 * unavailable. Guest/customer access alone could be a campground facility. */
function llama_osm_access_archive_evidence(array $tags): bool {
    $kind=$tags['llama:context:kind']??'';
    if ($kind==='campground') return false;
    // A mapped admission-based property with an explicit entry fee or
    // access restriction is positive evidence, even if the fixture has no
    // own access tag. Explicit public visitor facilities still need review.
    if (in_array($kind,['theme_park','water_park','zoo','resort','military'],true)
        && !llama_osm_access_public($tags)
        && (llama_osm_access_restricted(['access'=>$tags['llama:context:access']??''])
            || ($tags['llama:context:fee']??'')==='yes')) return true;
    if (!llama_osm_access_restricted($tags)) return false;
    if (in_array($tags['llama:context:kind']??'',['campus','school','mall','hospital','stadium','theme_park','water_park','zoo','resort','military'],true)) return true;
    foreach (['access','toilets:access','drinking_water:access'] as $key)
        if (array_intersect(llama_osm_access_tokens($tags,$key),['students','employees','staff','members','residents','ticket','ticket_holders','authorized'])) return true;
    return false;
}
