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
/** The traveller-facing policy is stricter than a site's own access tag:
 * access=yes inside an admission area does not establish free entry.
 * Exact property context takes precedence over owner/name hints. */
function llama_osm_access_venue(array $tags): string {
    $kind=(string)($tags['llama:context:kind']??'');
    if ($kind!=='') return $kind;
    $tourism=strtolower(trim((string)($tags['tourism']??'')));
    if (in_array($tourism,['camp_site','caravan_site'],true)) return 'campground';
    if (in_array($tourism,['hotel','motel','guest_house','hostel','resort','theme_park','zoo'],true)) return in_array($tourism,['hotel','motel','guest_house','hostel'],true)?'hotel':$tourism;
    if (in_array($tags['amenity']??'',['university','college'],true) || in_array($tags['building']??'',['university','college'],true)) return 'campus';
    if (in_array($tags['amenity']??'',['school','kindergarten'],true) || ($tags['building']??'')==='school') return 'school';
    if (($tags['leisure']??'')==='stadium' || ($tags['building']??'')==='stadium') return 'stadium';
    if (in_array($tags['aeroway']??'',['aerodrome','terminal','gate'],true)) return 'airport';
    if (in_array($tags['building']??'',['hotel','motel','terminal'],true)) return ($tags['building']==='terminal'?'airport':'hotel');
    // Explicit original property/owner labels, not generated Resource
    // street names or nearby landmarks. Keep named campground exceptions.
    $labels=implode(' ',array_map(static fn($k)=>(string)($tags[$k]??''),['name','operator','brand','official_name']));
    // An address-like label does not identify the venue that owns a fixture.
    $labels=preg_replace('~\\b(?:airport|hotel|motel|zoo|theme park|water park|universal studios|university|college|school|stadium|disney springs|sea ?world)\\s+(?:road|rd\\.?|street|st\\.?|avenue|ave\\.?|drive|dr\\.?|boulevard|blvd\\.?|lane|ln\\.?|way)\\b~i','',$labels)??$labels;
    if (preg_match('~\\b(?:campground|camp ground|rv park|fort wilderness)\\b~i',$labels)) return '';
    if (preg_match('~\\b(?:university|college|campus)\\b~i',$labels)) return 'campus';
    if (preg_match('~\\b(?:school)\\b~i',$labels)) return 'school';
    if (preg_match('~\\bstadium\\b~i',$labels)) return 'stadium';
    if (preg_match('~\\b(?:airport|aerodrome|air terminal)\\b~i',$labels)) return 'airport';
    if (preg_match('~\\b(?:hotel|motel|guest house|hostel|inn & suites)\\b~i',$labels)) return 'hotel';
    if (preg_match('~\\b(?:universal studios|universal orlando|islands of adventure|epic universe|theme park|amusement park|magic kingdom|epcot|disney.s hollywood studios|disney.s animal kingdom|typhoon lagoon|blizzard beach|sea ?world|walt disney world|disney springs|disneyland)\\b~i',$labels)) return 'theme_park';
    if (preg_match('~\\b(?:zoo|zoological park)\\b~i',$labels)) return 'zoo';
    if (preg_match('~\\bwater park\\b~i',$labels)) return 'water_park';
    return '';
}

function llama_osm_access_venue_hold(array $tags): bool {
    $kind=llama_osm_access_venue($tags);
    // The surrounding venue takes precedence over access=yes on a fixture.
    // Campgrounds retain their separate, parent-linked facility path.
    if (in_array($kind,['theme_park','water_park','zoo','resort','military','hotel','airport','campus','school','stadium'],true)) return true;
    return in_array($kind,['mall','hospital'],true) && !llama_osm_access_public($tags);
}

/** A tap is plumbing, not by itself a traveller-facing water service.
 * Keep explicit water points (including labeled non-potable fills) and real
 * bottle refill fixtures; do not mistake maintenance taps for fill stations. */
function llama_osm_water_fixture_reason(array $tags,array $services): ?string {
    if (!array_intersect($services,['water_fill','bottle_refill'])) return null;
    $get=static fn($key)=>strtolower(trim((string)($tags[$key]??'')));
    $tank=$get('amenity')==='water_point' || $get('water_point')==='yes' || $get('waterway')==='water_point';
    $refill=$get('fountain')==='bottle_refill' || $get('drinking_water:refill')==='yes'
        || ($get('amenity')==='drinking_water' && $get('bottle')==='yes');
    if ($get('fountain')==='bubbler' && !$refill && !$tank)
        return 'Bubbler; not a supported fill or refill station.';
    if ($refill && $get('drinking_water')==='no')
        return 'Non-drinking-water refill; verify its intended use.';
    if ($get('man_made')==='water_tap' && !$tank && !$refill) {
        if ($get('drinking_water')==='no') return 'Non-drinking-water tap; no evidence of a traveller fill station.';
        if ($get('drinking_water')!=='yes' || (!llama_osm_access_public($tags)
            && ($tags['llama:context:kind']??'')!=='campground'))
            return 'Unconfirmed water tap; verify public fill access and drinking water.';
    }
    return null;
}

function llama_osm_access_fixture_reason(array $tags,array $services): ?string {
    if (llama_osm_access_restricted($tags)) return 'Restricted source access; not a public standalone Resource.';
    if (($tags['llama:context:kind']??'')==='campground') return 'Campground facility; associate with its Place.';
    $kind=llama_osm_access_venue($tags);
    if (in_array($kind,['theme_park','water_park','zoo','resort','military','hotel','airport','campus','school','stadium'],true)
        && llama_osm_access_venue_hold($tags)) return in_array($kind,['campus','school','stadium'],true)
        ? 'Mapped institutional property; review standalone usefulness.'
        : 'Restricted or admission-based property; verify public access outside gates.';
    if (!llama_osm_fixture_services($services)) return null;
    if (trim((string)($tags['access:conditional']??''))!=='') return 'Conditional access; verify public availability.';
    if (llama_osm_access_venue_hold($tags)) return in_array($kind,['campus','school','mall','hospital','stadium'],true)
        ? 'Mapped institutional property; review standalone usefulness.'
        : 'Restricted or admission-based property; verify public access outside gates.';
    return null;
}

/** Strong evidence for reversible cleanup, even when property polygons are
 * unavailable. Guest/customer access alone could be a campground facility. */
function llama_osm_access_archive_evidence(array $tags): bool {
    $kind=$tags['llama:context:kind']??'';
    if ($kind==='campground' || llama_osm_access_venue($tags)==='campground') return false;
    // Venue membership is sufficient to withhold an unverified fixture.
    // access=yes at a fixture is not proof of access through a paid gate.
    if (llama_osm_access_venue_hold($tags)) return true;
    if (!llama_osm_access_restricted($tags)) return false;
    if (in_array($tags['llama:context:kind']??'',['campus','school','mall','hospital','stadium','theme_park','water_park','zoo','resort','military'],true)) return true;
    foreach (['access','toilets:access','drinking_water:access'] as $key)
        if (array_intersect(llama_osm_access_tokens($tags,$key),['students','employees','staff','members','residents','ticket','ticket_holders','authorized'])) return true;
    return false;
}
