<?php

declare(strict_types=1);

/**
 * Admin Campsite Pricing. One screen owns Place operating seasons,
 * individual Site availability and nightly rates, plus holiday dates.
 * Place seasonal closures remain canonical Scout Report questions.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/admin-users.php';
require_once dirname(__DIR__) . '/app/place-campsites.php';
require_once dirname(__DIR__) . '/app/place-pricing.php';
require_once dirname(__DIR__) . '/app/place-report/season-definitions.php';
require_once dirname(__DIR__) . '/app/admin-campsite-pricing.php';
require_once dirname(__DIR__) . '/app/admin-reservation-rules.php';
require_once dirname(__DIR__) . '/app/admin-fee-policies.php';
require_once dirname(__DIR__) . '/app/admin-occupancy-pricing.php';
require_once dirname(__DIR__) . '/app/place-report/season-public.php';
require_once dirname(__DIR__) . '/app/place-report/current-answers.php';

// Apply the Admin permission check before either a JSON reader or writer.
$adminUser = moderation_require_admin();
$db = db();
$actorId = (int) ($adminUser['id'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || strlen($raw) > 24000) {
            throw new InvalidArgumentException('The pricing change is too large.');
        }
        $input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($input) || !in_array(
            (string) ($input['action'] ?? ''), ['save', 'save-holidays', 'save-season', 'save-group', 'save-profile', 'save-report-facts', 'save-bulk-availability', 'save-listing', 'save-reservation-rule', 'save-occupancy-pricing', 'save-fee-policy'], true
        )) {
            throw new InvalidArgumentException('Invalid pricing save request.');
        }
        if (!moderation_verify_csrf((string) ($input['csrf_token'] ?? ''))) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Your Admin session expired. Reload before saving.']);
            exit;
        }
        if ($input['action'] === 'save-fee-policy') {
            if (!is_array($input['change'] ?? null)) throw new InvalidArgumentException('Invalid fee policy change.');
            $result=admin_cpr_save_fee_policy($db,(int)($input['place_id'] ?? 0),$actorId,
                (string)($input['fee_version'] ?? ''),$input['change']);
        } elseif ($input['action'] === 'save-occupancy-pricing') {
            if (!is_array($input['change'] ?? null)) throw new InvalidArgumentException('Invalid group-size pricing change.');
            $result = admin_cpr_save_occupancy($db,(int)($input['place_id'] ?? 0),$actorId,
                (string)($input['occupancy_version'] ?? ''),$input['change']);
        } elseif ($input['action'] === 'save-reservation-rule') {
            if (!is_array($input['change'] ?? null)) throw new InvalidArgumentException('Invalid rule change.');
            $result = llama_admin_reservation_save($db, (int) ($input['place_id'] ?? 0), $actorId,
                (string) ($input['rule_version'] ?? ''), $input['change']);
        } elseif ($input['action'] === 'save-listing') {
            if (!is_bool($input['listed'] ?? null) || !is_bool($input['expected_listed'] ?? null)) {
                throw new InvalidArgumentException('Invalid listing state.');
            }
            $result = admin_cpr_save_listing($db,(int)($input['place_id'] ?? 0),
                (int)($input['site_id'] ?? 0),$actorId,$input['listed'],$input['expected_listed']);
        } elseif ($input['action'] === 'save-bulk-availability') {
            $result = admin_cpr_save_bulk_availability($db, (int) ($input['place_id'] ?? 0),
                (int) ($input['season_id'] ?? 0), $actorId, $input['site_ids'] ?? null,
                (string) ($input['availability'] ?? ''), (string) ($input['availability_version'] ?? ''),
                $input['rates'] ?? [], (string) ($input['rate_version'] ?? ''));
        } elseif ($input['action'] === 'save-report-facts') {
            if (!is_array($input['changes'] ?? null) || array_is_list($input['changes'])) {
                throw new InvalidArgumentException('Invalid Scout Report changes.');
            }
            $result = admin_cpr_save_report_facts($db, (int) ($input['place_id'] ?? 0), $actorId,
                (string) ($input['report_version'] ?? ''), $input['changes']);
        } elseif ($input['action'] === 'save-profile') {
            if (!is_array($input['profile'] ?? null) || array_is_list($input['profile'])) {
                throw new InvalidArgumentException('Invalid pricing profile.');
            }
            $result = admin_cpr_save_profile($db, (int) ($input['place_id'] ?? 0), $actorId,
                (string) ($input['profile_version'] ?? ''), $input['profile']);
        } elseif ($input['action'] === 'save-group') {
            $result = admin_cpr_save_rate_group(
                $db,
                (int) ($input['place_id'] ?? 0),
                $actorId,
                (string) ($input['group_version'] ?? ''),
                (array) ($input['group'] ?? [])
            );
        } elseif ($input['action'] === 'save-season') {
            if (!isset($input['season']) || !is_array($input['season'])
                || array_is_list($input['season'])) {
                throw new InvalidArgumentException('Invalid Place season definition.');
            }
            $result = admin_cpr_save_season(
                $db,
                (int) ($input['place_id'] ?? 0),
                $actorId,
                (string) ($input['season_version'] ?? ''),
                $input['season']
            );
        } elseif ($input['action'] === 'save-holidays') {
            if (!isset($input['holidays']) || !is_array($input['holidays'])
                || !array_is_list($input['holidays'])) {
                throw new InvalidArgumentException('Invalid holiday calendar.');
            }
            $result = admin_cpr_save_holidays(
                $db,
                (int) ($input['place_id'] ?? 0),
                (int) ($input['site_id'] ?? 0),
                $actorId,
                (string) ($input['version'] ?? ''),
                $input['holidays']
            );
        } else {
            $result = admin_cpr_save(
                $db,
                (int) ($input['place_id'] ?? 0),
                (int) ($input['site_id'] ?? 0),
                $actorId,
                (string) ($input['version'] ?? ''),
                (array) ($input['changes'] ?? [])
            );
        }
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        $status = $exception instanceof RuntimeException
            && (int) $exception->getCode() === 409 ? 409
            : ($exception instanceof InvalidArgumentException || $exception instanceof JsonException ? 422 : 500);
        http_response_code($status);
        if ($status === 500) {
            llama_log_caught_exception($exception, 'admin.campsite_pricing.save');
        }
        echo json_encode([
            'success' => false,
            'message' => $status === 500
                ? 'The pricing change could not be saved. Existing rates were not changed.'
                : $exception->getMessage(),
        ], JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');

    $respond = static function (array $data, int $status = 200): never {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    };

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        $respond(['ok' => false, 'error' => 'Read-only request required.'], 405);
    }

    try {
        $action = (string) $_GET['ajax'];

        if ($action === 'search') {
            $query = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
            $where = '';
            $values = [];
            if ($query !== '') {
                $where = 'WHERE p.name LIKE ? OR p.slug LIKE ? OR p.city LIKE ? OR p.state LIKE ? OR CAST(p.id AS CHAR) = ?';
                $like = '%' . $query . '%';
                $values = [$like, $like, $like, $like, $query];
            }
            $stmt = $db->prepare(
                'SELECT p.id, p.name, p.slug, p.city, p.state
                 FROM places p ' . $where . '
                 ORDER BY p.name ASC, p.id ASC LIMIT 18'
            );
            $stmt->execute($values);
            $respond(['ok' => true, 'places' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []]);
        }

        $placeId = filter_var($_GET['place_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$placeId || $placeId < 1) {
            $respond(['ok' => false, 'error' => 'Choose an existing Place.'], 400);
        }
        $stmt = $db->prepare('SELECT id, name, slug, city, state FROM places WHERE id = ? LIMIT 1');
        $stmt->execute([$placeId]);
        $place = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($place)) {
            $respond(['ok' => false, 'error' => 'Place not found.'], 404);
        }

        if ($action === 'bulk-availability') {
            $respond(['ok'=>true,'availability'=>admin_cpr_bulk_availability_snapshot(
                $db, $placeId, (int) ($_GET['season_id'] ?? 0))]);
        }

        if ($action === 'place') {
            $pickerSites = llama_place_campsites($db, $placeId, null, true);
            $rawSites = array_values(array_filter($pickerSites, static fn(array $site): bool => (int)$site['is_active'] === 1));
            $seasons = llama_seasons_for_place($db, $placeId);
            $document = llama_pricing_document($db, ['id'=>$placeId]);
            $contexts = llama_pricing_effective_site_contexts($db,$placeId,$pickerSites,$document);
            $sites = [];
            foreach ($pickerSites as $site) {
                $siteId = (int) ($site['id'] ?? 0);
                if ($siteId < 1) continue;
                $context = llama_pricing_site_context($contexts[$siteId] ?? $site);
                $context['place_type'] = $place['type'] ?? '';
                $unit = llama_pricing_site_unit($context);
                [$rates,$conflict] = admin_cpr_resolve_season_rates($document,$context,$unit,array_merge([['id'=>0]],$seasons));
                if (!empty($document['invalid']) || $conflict || ($document['profile']['mode'] ?? 'detailed') !== 'detailed') $rates = [];
                $number = trim((string) ($site['site_code'] ?? ''));
                $name = trim((string) ($site['site_name'] ?? ''));
                $label = $name !== '' ? $name : ($number !== '' ? 'Site ' . $number : 'Site #' . $siteId);
                $sites[] = [
                    'id' => $siteId,
                    'label' => $label,
                    'number' => $number,
                    'loop' => trim((string) ($context['pricing_loop'] ?? '')),
                    'name' => $name,
                    'type' => (string) ($site['site_type'] ?? ''),
                    'layout' => (string) ($site['parking_style'] ?? ''),
                    'hookups' => (string) ($context['hookup_status'] ?? ''),
                    'electric' => (string) ($context['electric_service'] ?? ''),
                    'electric_hookup' => $context['electric_hookup'] ?? null,
                    'water_hookup' => $context['water_hookup'] ?? null,
                    'sewer_hookup' => $context['sewer_hookup'] ?? null,
                    'rate_unit' => $unit,
                    'listed' => (int)$site['is_active'] === 1,
                    'capacity' => (string)($context['pricing_category'] ?? ''),
                    'picker_rates' => (object)$rates,
                    'max_people' => $site['max_people'] ?? null,
                    'max_vehicles' => $site['max_vehicles'] ?? null,
                ];
            }
            $allSeasons = llama_seasons_for_place($db, $placeId, true);
            $seasonVersion = admin_cpr_season_version($db, $placeId);
            // Retain older Scout Report dates as reconciliation evidence.
            // Dated Manage Seasons definitions own the consumer calendar.
            require_once dirname(__DIR__) . '/app/operating-calendar.php';
            $managedCalendar = llama_operating_calendar_has_dated_seasons($allSeasons);
            $placeAnswers = llama_place_report_current_place_answers($db, $placeId);
            $closureAnswer = (array) ($placeAnswers['seasonal_closure'] ?? []);
            $closureReported = ($closureAnswer['state'] ?? '') === 'answered'
                && in_array($closureAnswer['value'] ?? null, [true, 1, '1'], true);
            $closureBegins = (string) (
                $placeAnswers['season_ends']['value'] ?? ''
            );
            $closureEnds = (string) (
                $placeAnswers['season_begins']['value'] ?? ''
            );
            $respond([
                'ok' => true,
                'place' => $place,
                'pricing_profile' => admin_cpr_profile_snapshot($db, $placeId),
                'report_facts' => admin_cpr_report_snapshot($db, $placeId),
                'reservation_rules' => llama_admin_reservation_snapshot($document),
                'fee_policies' => admin_cpr_fee_snapshot($document),
                'occupancy_pricing' => admin_cpr_occupancy_snapshot($document),
                'sites' => $sites,
                'rate_groups' => admin_cpr_group_catalog(
                    $db, $placeId, $rawSites
                ),
                'pricing_holidays' => (array) (
                    llama_pricing_document($db, ['id' => $placeId])['holidays'] ?? []
                ),
                'place_closure' => [
                    'managed_calendar' => $managedCalendar,
                    'reported' => $closureReported,
                    'begins' => $closureBegins,
                    'ends' => $closureEnds,
                ],
                'season_version' => $seasonVersion,
                'calendar_ready' => llama_season_year_columns_ready($db),
                'all_seasons' => array_map(static fn(array $s): array => [
                    'id' => (int) $s['id'],
                    'name' => (string) $s['name'],
                    'start' => (string) ($s['start_mmdd'] ?? ''),
                    'end' => (string) ($s['end_mmdd'] ?? ''),
                    'default' => (bool) ($s['is_default'] ?? false),
                    'active' => (bool) ($s['is_active'] ?? false),
                    'recurring' => (bool) ($s['is_recurring'] ?? 1),
                    'starts_on' => (string) ($s['starts_on'] ?? ''),
                    'ends_on' => (string) ($s['ends_on'] ?? ''),
                    'sort_order' => (int) ($s['sort_order'] ?? 0),
                    'notes' => (string) ($s['notes'] ?? ''),
                    'source_url' => (string) ($s['source_url'] ?? ''),
                ], $allSeasons),
                'seasons' => array_map(static fn(array $s): array => [
                    'id' => (int) $s['id'],
                    'name' => (string) $s['name'],
                    'start' => (string) ($s['start_mmdd'] ?? ''),
                    'end' => (string) ($s['end_mmdd'] ?? ''),
                    'default' => (bool) ($s['is_default'] ?? false),
                    'recurring' => (bool) ($s['is_recurring'] ?? 1),
                    'starts_on' => (string) ($s['starts_on'] ?? ''),
                    'ends_on' => (string) ($s['ends_on'] ?? ''),
                ], $seasons),
            ]);
        }

        if ($action === 'group-preview') {
            $category = (string) ($_GET['category'] ?? '');
            $hookups = (string) ($_GET['hookups'] ?? '');
            $layout = (string) ($_GET['layout'] ?? '');
            $siteType = (string) ($_GET['site_type'] ?? '');
            if (!in_array($category, ['', 'single', 'double', 'group'], true)
                || !in_array($hookups, ['', 'none', 'electric', 'full'], true)
                || !in_array($layout, ['', 'pull_through', 'back_in', 'pull_in', 'parallel'], true)
                || !in_array($siteType, ['', 'tent_site', 'rv_site', 'mixed_site', 'equestrian_site'], true)) {
                $respond(['ok' => false, 'error' => 'Choose valid Site matching attributes.'], 400);
            }
            $matches = admin_cpr_matching_sites(
                $db, $placeId, $category, $hookups, $layout, $siteType
            );
            $respond([
                'ok' => true,
                'matched_count' => count($matches['sites']),
                'uncertain_count' => $matches['uncertain'],
            ]);
        }

        if ($action === 'site') {
            $siteId = filter_var($_GET['site_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$siteId || $siteId < 1) {
                $respond(['ok' => false, 'error' => 'Choose an existing Site.'], 400);
            }
            $snapshot = admin_cpr_snapshot($db, $placeId, $siteId);
            $rate = $snapshot['rate'];
            $respond([
                'ok' => true,
                'site_id' => $siteId,
                'version' => $snapshot['version'],
                'rate_conflict' => $snapshot['rate_conflict'],
                'rate_unit' => $snapshot['unit'],
                'rate' => $rate === null ? null : [
                    'name' => (string) ($rate['name'] ?? ''),
                    'weekday' => $rate['price'] ?? null,
                    'weekend' => $rate['weekend_price'] ?? null,
                    'holiday' => $rate['holiday_price'] ?? null,
                    'seasons' => array_values((array) ($rate['seasons'] ?? [])),
                ],
                'availability' => $snapshot['availability'],
                'rates_by_season' => $snapshot['rates_by_season'],
                'vehicle_by_season' => $snapshot['vehicle_by_season'],
                'weekend_days' => (array) ($snapshot['document']['weekend_days'] ?? [5, 6]),
                'holidays' => (array) ($snapshot['document']['holidays'] ?? []),
            ]);
        }

        $respond(['ok' => false, 'error' => 'Unknown data request.'], 400);
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception, 'admin.campsite_pricing', [
            'action' => (string) ($_GET['ajax'] ?? ''),
            'place_id' => (int) ($_GET['place_id'] ?? 0),
        ]);
        $respond(['ok' => false, 'error' => 'Pricing data could not be loaded.'], 500);
    }
}

$adminPageTitle = 'Rates & Closures';
$adminPageEyebrow = 'Place Administration';
$adminActiveNav = 'campsite_pricing';

require __DIR__ . '/_header.php';
?>
<div class="cpr" id="cpr" data-cpr-endpoint="/campsite-pricing.php">
    <input type="hidden" id="cpr-csrf"
           value="<?= htmlspecialchars(moderation_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <p class="cpr-intro">Search for a Place to manage its pricing information. Select Sites to edit rates. If no seasons are known, enter base rates without dates.</p>

    <div class="cpr-card cpr-search-panel">
        <div class="cpr-search-row">
            <label for="cpr-place-search">Search place</label>
            <div class="cpr-place-search-wrap">
                <span class="cpr-search-icon" aria-hidden="true"><?= llama_icon('search') ?></span>
                <input id="cpr-place-search" type="search" autocomplete="off"
                       placeholder="Find a Place by name, slug, or location"
                       role="combobox" aria-autocomplete="list"
                       aria-expanded="false" aria-controls="cpr-place-results">
                <div id="cpr-place-results" class="cpr-search-results" role="listbox" hidden></div>
            </div>
            <span class="cpr-search-hint">Choose a Place first</span>
        </div>
        <div id="cpr-closure-link-wrap" class="cpr-place-actions" hidden>
            <a id="cpr-screenshot-import-link" class="cpr-ghost" href="/research-rates-ai.php?screenshots=1" target="_blank" rel="noopener noreferrer">Research Scout</a>
            <a id="cpr-place-link" class="cpr-ghost" href="/places.php">Manage Place</a>
            <a id="cpr-closure-link" class="cpr-ghost" href="/closed-places.php">Manage verified closures</a>
        </div>
        <!-- Internal selection adapter for the existing editors and deep links.
             The visible picker is the Site control. -->
        <select id="cpr-site" hidden tabindex="-1" aria-hidden="true" disabled><option value=""></option></select>
    </div>

    <section class="cpr-card cpr-profile" id="cpr-site-picker" hidden>
        <h2><?= llama_icon('calendar') ?> Select Sites</h2>
        <fieldset id="cpr-picker-fields" disabled>
            <div class="cpr-picker-filters">
                <label>Pricing schedule<select id="cpr-bulk-season"></select></label>
                <label id="cpr-loop-filter-wrap" hidden>Loop<select id="cpr-loop-filter"><option value="">All loops</option></select></label>
            </div>
            <div class="cpr-bulk-actions">
                <button type="button" class="cpr-ghost" id="cpr-bulk-all">Select all</button>
                <button type="button" class="cpr-ghost" id="cpr-bulk-multiple" aria-pressed="false">Select Multiple</button>
                <button type="button" class="cpr-ghost" id="cpr-bulk-none">Clear</button>
                <span id="cpr-bulk-count" aria-live="polite"></span>
                <span id="cpr-matching-count" class="cpr-matching-count" aria-live="polite"></span>
            </div>
            <div class="cpr-picker-head" role="group" aria-label="Sort Sites">
                <?php foreach (['listed'=>'Listed','site'=>'Site','loop'=>'Loop','type'=>'Type','utilities'=>'Utilities','capacity'=>'Capacity','availability'=>'Availability','price'=>'Price'] as $key=>$label): ?>
                    <button type="button" data-picker-sort="<?= $key ?>"><?= $label ?></button>
                <?php endforeach; ?>
            </div>
            <div id="cpr-bulk-sites" class="cpr-bulk-sites" role="group" aria-label="Select specific Sites"></div>
        </fieldset>
        <div id="cpr-bulk-panel" hidden>
        <fieldset id="cpr-bulk-fields" disabled>
            <label>Availability for selected Sites
                <select id="cpr-bulk-method">
                    <option value="">Leave unchanged</option>
                    <option value="reservation_required">Reservation required</option>
                    <option value="reservation_optional">Reservation optional</option>
                    <option value="reservable">Reservable (requirement not reported)</option>
                    <option value="fcfs">First-come, first-served</option>
                    <option value="available">Available (not reservable)</option>
                    <option value="unavailable">Unavailable (seasonal closure)</option>
                </select>
            </label>
            <div id="cpr-bulk-rates" class="cpr-bulk-rates">
                <h3 id="cpr-bulk-rate-title">Rates for selected Sites</h3>
                <p id="cpr-bulk-rate-description">Blank fields keep each Site's existing price. Enter 0 for free camping (or no extra vehicle fee).</p>
                <?php foreach (['weekday'=>'Weekday Rate','weekend'=>'Weekend Rate','holiday'=>'Holiday Rate','vehicle'=>'Extra Vehicle Fee'] as $key => $label): ?>
                    <label><span><?= $label ?> ($/<span id="cpr-bulk-rate-<?= $key ?>-unit">night</span>)</span>
                        <input id="cpr-bulk-rate-<?= $key ?>" type="number" min="0" max="999999.99" step="0.01"
                            inputmode="decimal" placeholder="Leave unchanged">
                    </label>
                <?php endforeach; ?>
            </div>
            <p id="cpr-bulk-rate-help" hidden>Save Detailed as the Place pricing method to edit exact rates.</p>
            <button type="button" class="cpr-save" id="cpr-bulk-save" disabled>Save selected Sites</button>
        </fieldset>
        </div>
        <p id="cpr-bulk-status" role="status"></p>
    </section>

    <section class="cpr-card cpr-profile" id="cpr-profile" hidden>
        <h2><?= llama_icon('tag') ?> Place pricing</h2>
        <p>Choose how camping prices are reported for this Place.</p>
        <fieldset id="cpr-profile-fields" disabled>
            <div class="cpr-profile-pair">
                <label>Camping fee classification
                    <select id="cpr-profile-fee">
                        <option value="">Automatic (use existing evidence)</option>
                        <option value="free">Free</option><option value="paid">Paid</option>
                        <option value="mixed">Mixed free and paid</option><option value="unknown">Unknown</option>
                    </select>
                </label>
                <label>Pricing method
                    <select id="cpr-profile-mode">
                        <option value="detailed">Detailed</option>
                        <option value="estimated">Estimated</option>
                        <option value="contact">Contact for pricing</option>
                    </select>
                </label>
            </div>
            <div id="cpr-profile-ranges" hidden>
                <p>Enter any known minimum or maximum. Leave unknown amounts blank. Rates are estimates, not booking quotes.</p>
                <?php foreach (['night'=>'Nightly','week'=>'Weekly','month'=>'Monthly'] as $unit => $label): ?>
                    <div class="cpr-profile-range">
                        <strong><?= $label ?></strong>
                        <label>From ($)<input id="cpr-profile-<?= $unit ?>-min" type="number" min="0" max="999999.99" step="0.01" inputmode="decimal" placeholder="Unknown"></label>
                        <label>To ($)<input id="cpr-profile-<?= $unit ?>-max" type="number" min="0" max="999999.99" step="0.01" inputmode="decimal" placeholder="Unknown"></label>
                    </div>
                <?php endforeach; ?>
            </div>
            <label>Pricing notes<textarea id="cpr-profile-notes" rows="3" maxlength="2000" placeholder="Rates vary by Site, season or length of stay."></textarea></label>
            <div class="cpr-profile-pair">
                <label>Pricing source or official website<input id="cpr-profile-url" type="url" placeholder="https://"></label>
                <label>Last verified<input id="cpr-profile-verified" type="date"></label>
            </div>
            <div class="cpr-profile-actions">
                <button type="button" class="cpr-ghost" id="cpr-profile-cancel">Discard changes</button>
                <button type="button" class="cpr-save" id="cpr-profile-save" disabled>Save Place pricing</button>
            </div>
        </fieldset>
        <p id="cpr-profile-status" role="status"></p>
    </section>



    <div class="cpr-editor-layout" id="cpr-editor-layout">
        <aside class="cpr-card cpr-seasons">
            <h2><?= llama_icon('calendar') ?> Seasons &amp; Holidays</h2>
            <p>Define seasons and holiday dates for this Place.</p>
            <div class="cpr-calendar-actions">
                <button type="button" id="cpr-manage-seasons" class="cpr-ghost" disabled>
                    <?= llama_icon('settings') ?> Manage Seasons
                </button>
                <button type="button" id="cpr-manage-holidays" class="cpr-ghost" disabled>
                    <?= llama_icon('calendar') ?> Manage Holidays
                </button>
            </div>
            <div id="cpr-seasons-list" class="cpr-seasons-list" aria-label="Seasons and holidays">
                <p class="cpr-muted">Select a Place to load its seasons and holidays.</p>
            </div>
        </aside>
        <div class="cpr-main-column">
            <section class="cpr-card cpr-season-editor" id="cpr-season-editor" hidden>
                <div class="cpr-season-heading">
                    <h2 id="cpr-season-title">Select a Site</h2>
                    <button type="button" class="cpr-ghost" id="cpr-edit-season" disabled>
                        <?= llama_icon('edit') ?> Edit Season
                    </button>
                </div>
                <div class="cpr-season-top">
                    <label>Start date<input type="text" id="cpr-start" placeholder="MM-DD" maxlength="5" disabled></label>
                    <span class="cpr-date-dash" aria-hidden="true">−</span>
                    <label>End date<input type="text" id="cpr-end" placeholder="MM-DD" maxlength="5" disabled></label>
                    <fieldset class="cpr-status-field" id="cpr-status-field" disabled>
                        <legend>Availability for this Site <span title="These states are separate from Place-wide closure."><?= llama_icon('info-circle') ?></span></legend>
                        <div class="cpr-segments" id="cpr-availability">
                            <button type="button" data-availability="available" aria-pressed="false">Not reservable</button>
                            <button type="button" data-availability="reservation_required" aria-pressed="false">Reservation required</button>
                            <button type="button" data-availability="reservation_optional" aria-pressed="false">Reservation optional</button>
                            <button type="button" data-availability="reservable" aria-pressed="false" title="Reservations accepted; requirement not reported">Reservable</button>
                            <button type="button" data-availability="fcfs" aria-pressed="false">FCFS</button>
                            <button type="button" data-availability="unavailable" aria-pressed="false">Unavailable</button>
                        </div>
                    </fieldset>
                </div>

                <div class="cpr-rate-panel">
                    <h3 id="cpr-rates-title">Rates for selected Site</h3>
                    <p id="cpr-published-rates" hidden></p>
                    <p id="cpr-rate-help">Set separate prices for weekday, weekend, and holiday stays in this season.</p>
                    <div class="cpr-rate-types">
                        <span>Site / Rate Type</span>
                        <div class="cpr-segments" role="group" aria-label="Camping Site type">
                            <button type="button" data-equipment="tent_site" aria-pressed="false">Tent only</button>
                            <button type="button" data-equipment="rv_site" aria-pressed="false">RV</button>
                            <button type="button" data-equipment="mixed_site" aria-pressed="false">Tent / RV</button>
                            <button type="button" data-equipment="equestrian_site" aria-pressed="false">Equestrian</button>
                        </div>
                        <div class="cpr-segments" role="group" aria-label="Site capacity">
                            <button type="button" data-capacity="single" aria-pressed="false">Single</button>
                            <button type="button" data-capacity="double" aria-pressed="false">Double</button>
                            <button type="button" data-capacity="group" aria-pressed="false">Group</button>
                        </div>
                        <div class="cpr-segments" role="group" aria-label="Parking style">
                            <button type="button" data-layout="back_in" aria-pressed="false">Back-in</button>
                            <button type="button" data-layout="pull_through" aria-pressed="false">Pull-through</button>
                        </div>
                        <div class="cpr-segments" role="group" aria-label="Utilities">
                            <button type="button" data-utility="none" aria-pressed="false">Non-electric</button>
                            <button type="button" data-utility="electric" aria-pressed="false">Electric</button>
                            <button type="button" data-utility="full" aria-pressed="false">Hookups</button>
                        </div>
                    </div>
                    <div class="cpr-rate-rows" id="cpr-exact-rates">
                        <?php foreach ([
                            ['weekday', 'calendar', 'Weekday Rate', 'Typically Sunday through Thursday'],
                            ['weekend', 'calendar', 'Weekend Rate', 'Typically Friday and Saturday'],
                            ['holiday', 'star', 'Holiday Rate', 'Designated holidays, separate from weekends'],
                            ['vehicle', 'car', 'Extra Vehicle', 'Per additional vehicle, per night'],
                            ['group', 'users', 'Group Surcharge', 'Per night, when used as a group Site'],
                        ] as [$key, $icon, $label, $description]): ?>
                            <label class="cpr-rate-row" for="cpr-rate-<?= $key ?>">
                                <span class="cpr-rate-label"><?= llama_icon($icon) ?>
                                    <span><strong><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></strong>
                                        <small><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></small>
                                    </span>
                                </span>
                                <span class="cpr-money"><b>$</b><input id="cpr-rate-<?= $key ?>"
                                     data-cpr-rate="<?= $key ?>" type="number" min="0" max="999999.99"
                                     step="0.01" inputmode="decimal" placeholder="—" disabled></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </section>


        </div>
    </div>
    <footer class="cpr-footer">
        <p class="cpr-save-status" id="cpr-save-status" role="status">
            Choose a Place and Sites to manage pricing. Changes save to existing Llama Scout records.
        </p>
        <div>
            <button type="button" class="cpr-ghost" id="cpr-cancel">Cancel</button>
            <button type="button" class="cpr-save" id="cpr-save" disabled>Save Pricing</button>
        </div>
    </footer>

    <section class="cpr-card cpr-profile" id="cpr-report-facts" hidden>
        <h2><?= llama_icon('tag') ?> Reservations</h2>
        <p>These answers are shared with the Place Scout Report. Site-specific overrides remain independent. Edit Site discounts and extra vehicle fee observations, membership and entrance/parking fees in the Site Scout Report (individual, Multiple Sites or All Sites).</p>
        <fieldset id="cpr-report-fields" disabled>
            <h3>Reservation details</h3>
            <div id="cpr-report-reservations" class="cpr-report-grid"></div>
            <div class="cpr-profile-actions">
                <button type="button" class="cpr-ghost" id="cpr-report-cancel">Discard changes</button>
                <button type="button" class="cpr-save" id="cpr-report-save" disabled>Save Scout Report answers</button>
            </div>
        </fieldset>
        <p id="cpr-report-status" role="status"></p>
    </section>

    <section class="cpr-card cpr-profile" id="cpr-occupancy-pricing" hidden>
        <h2>Group-size pricing</h2>
        <div id="cpr-occupancy-list"></div>
        <button type="button" class="cpr-ghost" id="cpr-occupancy-add">Add group-size rates</button>
        <h3>Extended-stay pricing</h3>
        <div id="cpr-extended-list"></div>
        <button type="button" class="cpr-ghost" id="cpr-extended-add">Add extended-stay rate</button>
        <p id="cpr-occupancy-status" role="status"></p>
    </section>

<dialog class="cpr-holiday-dialog cpr-season-dialog" id="cpr-occupancy-dialog" aria-labelledby="cpr-occupancy-title">
    <form class="cpr-holiday-modal cpr-detail-modal" id="cpr-occupancy-form" method="dialog">
        <header><h2 id="cpr-occupancy-title">Group-size pricing</h2></header>
        <p id="cpr-occupancy-sites"></p>
        <button type="button" class="cpr-ghost" id="cpr-occupancy-use-selection">Use current Site selection</button>
        <label>Rate name<input id="cpr-occupancy-name" maxlength="120" required></label>
        <label>Rate unit<select id="cpr-occupancy-unit">
            <option value="night">Per night</option><option value="day">Per day</option>
            <option value="week">Per week</option><option value="month">Per month</option>
            <option value="stay">Per stay</option><option value="season">Per season</option>
        </select></label>
        <label id="cpr-extended-scope-wrap" hidden>Applies to<select id="cpr-extended-scope"><option value="place">Entire Place</option><option value="selected">Selected Sites</option></select></label>
        <fieldset id="cpr-stay-terms" hidden>
            <legend>Extended-stay terms</legend>
            <label>Billing period<select id="cpr-stay-basis"></select></label>
            <label id="cpr-stay-period-wrap" hidden>Nights per billing period<input id="cpr-stay-period" type="number" min="1" max="3660" step="1"></label>
            <div class="cpr-report-grid">
                <label>Minimum qualifying nights<input id="cpr-stay-min" type="number" min="1" max="3660" step="1"></label>
                <label>Maximum qualifying nights<input id="cpr-stay-max" type="number" min="1" max="3660" step="1"></label>
            </div>
            <small>These limits describe when this rate applies, not the property's maximum stay rule.</small>
        </fieldset>
        <div id="cpr-occupancy-tiers"></div>
        <button type="button" class="cpr-ghost" id="cpr-occupancy-add-tier">Add group-size tier</button>
        <label>Notes<textarea id="cpr-occupancy-notes" maxlength="1000" rows="2"></textarea></label>
        <label>Official source<input type="url" id="cpr-occupancy-source" maxlength="2048"></label>
        <label>Verified on<input type="date" id="cpr-occupancy-verified"></label>
        <div class="cpr-holiday-actions">
            <button type="button" class="cpr-ghost" id="cpr-occupancy-cancel">Cancel</button>
            <button type="submit" class="cpr-save" id="cpr-occupancy-save">Save group-size rates</button>
        </div>
        <p id="cpr-occupancy-dialog-status" role="status"></p>
    </form>
</dialog>

    <section class="cpr-card cpr-profile" id="cpr-fee-policies" hidden>
        <h2>Additional fees</h2>
        <div id="cpr-fee-list"></div>
        <button type="button" class="cpr-ghost" id="cpr-fee-add">Add fee policy</button>
        <p id="cpr-fee-status" role="status"></p>
    </section>

<dialog class="cpr-holiday-dialog cpr-season-dialog" id="cpr-fee-dialog" aria-labelledby="cpr-fee-title">
    <form class="cpr-holiday-modal cpr-detail-modal" id="cpr-fee-form" method="dialog">
        <header><h2 id="cpr-fee-title">Additional fee</h2></header>
        <label>Category<select id="cpr-fee-kind"></select></label>
        <label>Fee name<input id="cpr-fee-name" maxlength="120" required></label>
        <label>Applies to<select id="cpr-fee-scope"><option value="place">Entire Place</option><option value="selected">Selected Sites</option></select></label>
        <p id="cpr-fee-sites"></p>
        <label>Operating seasons<select id="cpr-fee-seasons" multiple size="4"></select></label>
        <small>No selection applies to all seasons. A Site-specific policy takes precedence over a Place policy; a seasonal policy replaces the normal policy at the same scope.</small>
        <div id="cpr-fee-discount-wrap" hidden>
            <label>Discount category<select id="cpr-fee-discount-category"></select></label>
            <label>Applies to charge<select id="cpr-fee-discount-target"></select></label>
            <small>Uses Discounts Available in the existing Scout Report. Document eligibility and exclusions; do not assume every visitor qualifies or discounts can be combined.</small>
        </div>
        <button type="button" class="cpr-ghost" id="cpr-fee-use-selection" hidden>Use current Site selection</button>
        <label>Applicability<select id="cpr-fee-applicability"><option value="unknown">Not reported</option><option value="required">Required</option><option value="conditional">Conditional</option><option value="optional">Optional</option><option value="included">Included in rate</option><option value="not_charged">Not charged</option></select></label>
        <label>Billing basis<select id="cpr-fee-basis"></select></label>
        <label>Amount source<select id="cpr-fee-amount-source"></select></label>
        <p id="cpr-fee-amount-help" class="cpr-muted"></p>
        <label id="cpr-fee-amount-wrap">Amount<input id="cpr-fee-amount" type="number" min="0" max="999999.99" step=".01" inputmode="decimal"></label>
        <label id="cpr-fee-vehicles-wrap" hidden>Vehicles included<input id="cpr-fee-vehicles" type="number" min="0" max="1000" step="1"></label>
        <label id="cpr-fee-validity-wrap" hidden>Pass validity (days)<input id="cpr-fee-validity" type="number" min="1" max="3660" step="1"></label>
        <label id="cpr-fee-tax-wrap" hidden>Taxable amount<select id="cpr-fee-tax-base"><option value="unknown">Not reported</option><option value="lodging">Lodging only</option><option value="lodging_and_mandatory_fees">Lodging and mandatory fees</option></select></label>
        <label id="cpr-fee-refund-wrap" hidden>Refundability<select id="cpr-fee-refund"><option value="unknown">Not reported</option><option value="refundable">Refundable</option><option value="partially_refundable">Partially refundable</option><option value="nonrefundable">Nonrefundable</option></select></label>
        <label>Conditions<input id="cpr-fee-condition" maxlength="500"></label>
        <label>Notes<textarea id="cpr-fee-notes" maxlength="1000" rows="2"></textarea></label>
        <label>Official source<input id="cpr-fee-source" type="url" maxlength="2048"></label>
        <label>Verified on<input id="cpr-fee-verified" type="date"></label>
        <div class="cpr-holiday-actions">
            <button type="button" class="cpr-ghost" id="cpr-fee-cancel">Cancel</button>
            <button type="submit" class="cpr-save" id="cpr-fee-save">Save fee policy</button>
        </div>
        <p id="cpr-fee-dialog-status" role="status"></p>
    </form>
</dialog>

    <section class="cpr-card cpr-profile" id="cpr-reservation-rules" hidden>
        <h2>Reservation requirements</h2>
        <div id="cpr-reservation-rule-list"></div>
        <button type="button" class="cpr-ghost" id="cpr-rule-add">Add requirement</button>
        <p id="cpr-rule-status" role="status"></p>
    </section>

<dialog class="cpr-holiday-dialog cpr-season-dialog" id="cpr-rule-dialog" aria-labelledby="cpr-rule-title">
    <form class="cpr-holiday-modal cpr-detail-modal" id="cpr-rule-form" method="dialog">
        <header><h2 id="cpr-rule-title">Reservation requirement</h2></header>
        <label>Rule name<input id="cpr-rule-name" maxlength="120" required placeholder="Weekend minimum"></label>
        <label>Applies to<select id="cpr-rule-scope"><option value="place">Entire Place</option><option value="selected">Selected Sites</option></select></label>
        <div id="cpr-rule-site-summary"></div>
        <button type="button" class="cpr-ghost" id="cpr-rule-use-selection" hidden>Use current Site selection</button>
        <label>Operating seasons<select id="cpr-rule-seasons" multiple size="4"></select></label>
        <small>No selection means all seasons.</small>
        <label>When<select id="cpr-rule-when"><option value="always">Any reservation</option><option value="weekdays">Selected nights of the week</option><option value="holiday">Selected holidays</option><option value="dates">Specific date range</option></select></label>
        <label id="cpr-rule-trigger-wrap">Applies based on<select id="cpr-rule-trigger"><option value="any_night">Any included night</option><option value="arrival">Arrival night</option></select></label>
        <fieldset id="cpr-rule-weekdays" hidden><legend>Nights of the week</legend>
            <?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $index => $day): ?>
                <label><input type="checkbox" value="<?= $index + 1 ?>"> <?= $day ?></label>
            <?php endforeach; ?>
        </fieldset>
        <label id="cpr-rule-holidays-wrap" hidden>Holidays<select id="cpr-rule-holidays" multiple size="4"></select></label>
        <div id="cpr-rule-dates" hidden>
            <label><input type="checkbox" id="cpr-rule-recurring"> Repeat annually</label>
            <label>First night<input id="cpr-rule-start" type="text" maxlength="10" placeholder="YYYY-MM-DD"></label>
            <label>Last night (inclusive)<input id="cpr-rule-end" type="text" maxlength="10" placeholder="YYYY-MM-DD"></label>
        </div>
        <label id="cpr-rule-holiday-block-wrap" hidden>Holiday night block<select id="cpr-rule-holiday-block">
            <option value="">Use selected holiday dates</option>
            <option value="three_night_weekend">Three-night holiday weekend (weekday-dependent)</option>
        </select></label>
        <small id="cpr-rule-holiday-block-help" hidden>Use named calendar holidays. Friday or Saturday holiday: Thursday through Saturday nights. Sunday or Monday holiday: Friday through Sunday nights. Tuesday through Thursday holidays have no specified weekend block.</small>
        <label id="cpr-rule-together-wrap" hidden><input type="checkbox" id="cpr-rule-together"> All selected nights must be reserved together</label>
        <label>Minimum consecutive nights<input id="cpr-rule-minimum" type="number" min="1" max="3660" step="1" placeholder="Not specified"></label>
        <label>Replaces other requirements<select id="cpr-rule-overrides" multiple size="4"></select></label>
        <small>Leave empty to add to existing requirements. Select only rules this exception replaces on matching nights. Leave the minimum and required nights blank to waive the selected rules.</small>
        <div class="cpr-profile-pair">
            <label>Effective from (optional)<input type="date" id="cpr-rule-effective-from"></label>
            <label>Effective through (optional)<input type="date" id="cpr-rule-effective-through"></label>
        </div>
        <label>Notes / exceptions<textarea id="cpr-rule-notes" maxlength="1000" rows="3"></textarea></label>
        <label>Official source<input type="url" id="cpr-rule-source" maxlength="2048"></label>
        <label>Verified on<input type="date" id="cpr-rule-verified"></label>
        <p class="cpr-muted">Reported requirements only. Matching rules supplement each other unless explicitly replaced. Maximum stay remains in the Scout Report.</p>
        <div class="cpr-holiday-actions">
            <button type="button" class="cpr-ghost" id="cpr-rule-cancel">Cancel</button>
            <button type="submit" class="cpr-save" id="cpr-rule-save">Save requirement</button>
        </div>
        <p id="cpr-rule-dialog-status" role="status"></p>
    </form>
</dialog>

<dialog class="cpr-holiday-dialog cpr-season-dialog" id="cpr-season-dialog"
        aria-labelledby="cpr-season-dialog-title">
    <form class="cpr-holiday-modal" id="cpr-season-form" method="dialog">
        <header>
            <h2 id="cpr-season-dialog-title">Add Season</h2>
            <p>Define the operating seasons for this Place here. Each Site's rates and
               availability are edited in this same pricing screen.</p>
        </header>
        <label class="cpr-season-dialog-label">
            <span>Choose season</span>
            <select id="cpr-season-choose">
                <option value="">New season</option>
            </select>
        </label>
        <label class="cpr-season-dialog-label">
            <span>Season type</span>
            <select id="cpr-season-name" required>
                <option value="" disabled selected>Choose a season type</option>
                <?php foreach (llama_season_type_names(true) as $seasonTypeName): ?>
                    <option value="<?= htmlspecialchars($seasonTypeName, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($seasonTypeName, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="cpr-season-repeat-label">
            <input type="checkbox" id="cpr-season-repeat">
            <span>Repeat these season dates every year</span>
        </label>
        <div class="cpr-season-dialog-dates">
            <label class="cpr-season-dialog-label">
                <span id="cpr-season-start-label">Starts (with year)</span>
                <input type="date" id="cpr-season-start" placeholder="YYYY-MM-DD">
            </label>
            <label class="cpr-season-dialog-label">
                <span id="cpr-season-end-label">Ends (with year)</span>
                <input type="date" id="cpr-season-end" placeholder="YYYY-MM-DD">
            </label>
        </div>
        <div class="cpr-season-dialog-flags">
            <label><input type="checkbox" id="cpr-season-active" checked> Active season</label>
            <label><input type="checkbox" id="cpr-season-default"> Use when no dated season matches</label>
        </div>
        <p class="cpr-muted">A specific-year season applies only during those exact
           dates. Check Repeat annually for recurring MM-DD dates.
           The same season type can be used for separate, non-overlapping dates.
           Closed seasons and dates outside all operating seasons are closed.
           Existing Site rates stay attached when dates or season types change.</p>
        <div class="cpr-holiday-actions">
            <button type="button" class="cpr-ghost" id="cpr-season-cancel">Cancel</button>
            <button type="submit" class="cpr-save" id="cpr-season-save">Save Season</button>
        </div>
        <p class="cpr-save-status" id="cpr-season-status" role="status"></p>
    </form>
</dialog>

<dialog class="cpr-holiday-dialog" id="cpr-holiday-dialog" aria-labelledby="cpr-holiday-title">
    <div class="cpr-holiday-modal">
        <header>
            <h2 id="cpr-holiday-title">Manage Holidays</h2>
            <p>Define the dates that use each Site's holiday rate. This calendar is shared by the entire Place.</p>
        </header>
        <details id="cpr-calendar-events" data-events="<?= htmlspecialchars(json_encode(llama_calendar_picker_events((int)date('Y')), JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8') ?>">
            <summary>Choose named holidays and events</summary>
            <p>Select only the events that use holiday pricing or reservation rules at this Place. Actual dates are used unless you choose the federal observed date.</p>
            <div class="cpr-calendar-event-choices">
                <?php foreach (llama_calendar_events() as $eventId => $event): ?>
                    <label><input type="checkbox" data-calendar-event="<?= htmlspecialchars($eventId, ENT_QUOTES, 'UTF-8') ?>"> <?= htmlspecialchars($event['name'], ENT_QUOTES, 'UTF-8') ?></label>
                <?php endforeach; ?>
            </div>
        </details>
        <div id="cpr-holiday-rows" class="cpr-holiday-rows"></div>
        <div class="cpr-holiday-actions">
            <button type="button" class="cpr-ghost" id="cpr-holiday-add">
                <?= llama_icon('plus') ?> Add holiday dates
            </button>
            <div>
                <button type="button" class="cpr-ghost" id="cpr-holiday-cancel">Cancel</button>
                <button type="button" class="cpr-save" id="cpr-holiday-save">Save holiday dates</button>
            </div>
        </div>
        <p class="cpr-save-status" id="cpr-holiday-status" role="status"></p>
    </div>
</dialog>
</div>
<script defer src="https://llamascout.com/js/admin/campsite-pricing.js?v=<?= (int) filemtime(dirname(__DIR__) . '/js/admin/campsite-pricing.js') ?>"></script>
<?php require __DIR__ . '/_footer.php'; ?>

