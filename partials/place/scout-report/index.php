<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3)
    . '/app/place-report.php';
require_once dirname(__DIR__, 3)
    . '/app/usfs-place-report.php';

 /*
 * Issue #41: every authorized viewer uses the same canonical Scout Report
 * renderer. The presentation source may contain the complete published Place
 * record, while the renderer independently decides which answers this viewer
 * may see. Never use a stripped Place object to invent a second report shape.
 */
$placeReportSource =
    is_array($placeReportSource ?? null)
        ? $placeReportSource
        : $place;

$placeReportCanViewCommunity =
    (bool) ($placeReportCanViewCommunity ?? true);

$placeReportData =
    llama_place_report_data_from_published_place(
        $placeReportSource,
        []
    );

if (empty($isDemoScoutReport) && !empty($placeReportSource['id'])) {
    try {
        $placeReportData =
            llama_place_report_data_from_current_place(
                db(),
                $placeReportSource
            );
    } catch (Throwable $exception) {
        // Keep the public Place readable if the current-answer store fails.
        // Only approved questions can render in the shared read-only view.
        llama_log_caught_exception($exception, 'scout-report.current-place');
    }
}

/*
 * M4: select one of this Place's approved named seasons. These are a view
 * over canonical answers, not additional reports. Any database migration
 * error should leave the normal Scout Report working.
 */
$publicReportSeasons = [];
$publicReportSeason = null;
$publicReportDate = null;
$publicSeasonAttribution = [];
$seasonAnswers = [];
if (empty($isDemoScoutReport) && !empty($placeReportSource['id'])) {
    try {
        require_once dirname(__DIR__, 3) . '/app/place-report/season-public.php';
        $seasonState = llama_public_season_selection(
            db(),
            (int) $placeReportSource['id'],
            $_GET['season'] ?? null,
            llama_closure_local_today((string)($placeReportSource['state']??'')),
            $_GET['season_date'] ?? null
        );
        $publicReportSeasons = (array) ($seasonState['seasons'] ?? []);
        $publicReportSeason = $seasonState['selected'] ?? null;
        $publicReportDate = $seasonState['preview_date'] ?? null;
        if (is_array($publicReportSeason)) {
            $seasonAnswers = llama_season_answers_for_target(
                db(),
                (int) $placeReportSource['id'],
                (int) $publicReportSeason['id'],
                [
                    'scope' => 'place',
                    'source' => 'place',
                    'id' => (int) $placeReportSource['id'],
                ]
            );
            $placeReportData = llama_public_season_project_place(
                $placeReportData, $seasonAnswers
            );
            foreach ($seasonAnswers as $key => $answer) {
                $publicSeasonAttribution[(string) $key] =
                    llama_public_season_source($answer);
            }
        }
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception, 'scout-report.public-season');
        $publicReportSeason = null;
        $publicReportDate = null;
        $publicReportSeasons = [];
        $publicSeasonAttribution = [];
    }
}

// Match the selected seasonal projection, not the normal Place snapshot.
if (is_array($publicReportSeason)) {
    $reportCompleteness = llama_place_report_published_place_completion(
        $placeReportData, count((array) ($placeReportSource['images'] ?? []))
    );
}

// Only Complete Access viewers may receive precise location-derived
// distances. Use the persisted Place point and the same local lookup as
// Add Place/Admin. No remote requests or changes to approved answers.
$publicNearestMatches = [];
if ($placeReportCanViewCommunity && empty($isDemoScoutReport) && !empty($placeReportSource['id'])) {
    try {
        require_once dirname(__DIR__, 3) . '/app/nearest-services.php';
        $nearest = llama_nearest_services(db(), $placeReportSource['latitude'] ?? null, $placeReportSource['longitude'] ?? null);
        foreach ($nearest['services'] as $service) {
            $key = $service['key'];
            if (llama_place_report_answer_state($placeReportData, $key) !== 'answered') continue;
            $label = llama_nearest_public_match_label($service['match'], (string) llama_place_report_display_value($placeReportData, $key));
            if ($label !== null) $publicNearestMatches[$key] = $label;
        }
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception, 'scout-report.nearest-services');
    }
}

$placeReportReadMode =
    'scout-report';

$compareReportHistoryUrl =
    !empty($isDemoScoutReport)
    || empty($place['slug'])
        ? ''
        : '/compare.php?mode=reports&place='
            . rawurlencode(
                (string) $place['slug']
            );
?>

<link
    rel="stylesheet"
    href="/css/site/features/place-report-form.css"
>

<section
    class="scout-report"
    aria-labelledby="scout-report-heading"
    data-question-inventory-review="<?= llama_place_report_full_inventory_review_enabled() ? '1' : '0' ?>"
>
    <header class="scout-report-header">
        <div>
            <p class="eyebrow">Member details</p>
            <h2 id="scout-report-heading">Scout Report</h2>
            <div
                class="place-report-completeness scout-report-completeness"
                title="How many Scout Report questions have been addressed. Known and Unknown responses count as addressed. Unanswered questions do not."
            >
                <i aria-hidden="true"><?= llama_icon('list-check') ?></i>
                <span>
                    Place report completeness
                    <?= (int) ($reportCompleteness['percent'] ?? 0) ?>%
                    <?php if (
                        isset(
                            $reportCompleteness['answered'],
                            $reportCompleteness['total']
                        )
                        && (int) $reportCompleteness['total'] > 0
                    ): ?>
                        ·
                        <?= (int) $reportCompleteness['answered'] ?>
                        /
                        <?= (int) $reportCompleteness['total'] ?>
                    <?php endif; ?>
                </span>
            </div>
        </div>

        <?php if ($compareReportHistoryUrl !== ''): ?>
            <a
                class="scout-report-history-link"
                href="<?= htmlspecialchars(
                    $compareReportHistoryUrl,
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>"
            >
                <i aria-hidden="true"><?= llama_icon('history') ?></i>
                Compare Reports
            </a>
        <?php endif; ?>
    </header>

    <p class="scout-report-summary" data-site-report-status role="status" aria-live="polite" hidden>Loading this Site’s Scout Report…</p>

    <section class="scout-report-area-context" data-area-report-context hidden>
        <p class="eyebrow">Resource Scout Report</p>
        <h3 data-area-report-name>Selected Resource</h3>
        <p data-area-report-status role="status" aria-live="polite">Loading this Resource’s Scout Report...</p>
    </section>

    <?php if ($publicReportSeasons || $publicReportDate):
        $reportViewLabel=$publicReportSeason['name']??'Normal report';
        $closedView=is_array($publicReportSeason)
            ? llama_season_place_closed($publicReportSeason,false,($seasonAnswers['seasonal_place_closed']['value']??null)===true)
            : ($publicReportDate!==null && llama_operating_calendar_has_dated_seasons($publicReportSeasons));
        $verifiedView=$publicReportDate!==null && !empty($calendarClosure)
            && llama_closure_is_active($calendarClosure,$publicReportDate)
            && (!empty($calendarClosure['closure_began']) || $publicReportDate>=($calendarToday??date('Y-m-d')));
        if ($verifiedView) $reportViewLabel='Verified closure'.(is_array($publicReportSeason)?' · '.$reportViewLabel:'');
        elseif ($closedView && !$publicReportSeason) $reportViewLabel='Closed period · Normal report';
        elseif ($closedView && $publicReportSeason && $reportViewLabel!=='Closed') $reportViewLabel.=' · Closed';
    ?>
        <div class="scout-report-season-context">
            <strong>Viewing <?= htmlspecialchars($reportViewLabel,ENT_QUOTES,'UTF-8') ?><?= $publicReportDate!==null?' · '.htmlspecialchars((new DateTimeImmutable($publicReportDate))->format('M j, Y'),ENT_QUOTES,'UTF-8'):'' ?></strong>
            <?php if (isset($calendarSeasons)): ?><a href="#operating-calendar">Change in calendar</a><?php endif; ?>
            <?php if ($closedView || $verifiedView): ?>
                <small><?= $publicReportSeason?'The Place is closed during this selected period.':'No published season-specific report for this period; normal answers are shown.' ?></small>
            <?php elseif ($publicReportDate!==null && !is_array($publicReportSeason)): ?>
                <small>No published season for this date; normal answers are shown.</small>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php
    require dirname(__DIR__, 2)
        . '/place-report/read-only.php';
    ?>

</section>
