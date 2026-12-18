<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/operating-calendar.php';
require_once dirname(__DIR__, 2) . '/app/place-report/season-public.php';

$placeManagedOperatingCalendar = false;
try {
    $calendarToday = llama_closure_local_today((string) ($place['state'] ?? ''));
    $calendarCurrentYear = (int) substr($calendarToday, 0, 4);
    $calendarInput = $_GET['calendar_year'] ?? '';
    $calendarYear = is_string($calendarInput) && preg_match('/^\d{4}$/D', $calendarInput)
        ? (int) $calendarInput : $calendarCurrentYear;
    $calendarYear = max(1900, min(2100, $calendarYear));
    $calendarSeasons = llama_seasons_for_place($db, (int) $place['id']);
    $calendarClosure = llama_public_place_closure_record($db, (int) $place['id']);
    if (!$calendarSeasons && !$calendarClosure) return;
    $calendarFacts=llama_operating_calendar_facts($db,(int)$place['id']);
    $operatingSeasons=llama_season_operating_schedule($calendarSeasons);
    $roadSeasons=llama_season_road_access_schedule($calendarSeasons);
    $calendarViews=[['calendar'=>llama_operating_calendar_year($operatingSeasons,$calendarFacts,$calendarClosure,$calendarYear,$calendarToday),
        'road'=>!empty(llama_season_road_access_schedule($operatingSeasons)),'id'=>'operating-calendar']];
    if ($roadSeasons && !llama_season_road_access_schedule($operatingSeasons)) {
        $calendarViews[]=['calendar'=>llama_operating_calendar_year($roadSeasons,$calendarFacts,$calendarClosure,$calendarYear,$calendarToday),
            'road'=>true,'id'=>'road-access-calendar'];
    }
} catch (Throwable $exception) {
    llama_log_caught_exception($exception, 'place.operating-calendar');
    return;
}
$placeManagedOperatingCalendar = llama_operating_calendar_has_dated_seasons($calendarSeasons);
$calendarLabels = ['scheduled' => 'Scheduled season', 'reservable' => 'Reservable by default',
    'first_come' => 'FCFS by default', 'verified_closed' => 'Verified closure',
    'season_closed' => 'Closed', 'unreported' => 'No published season',
    'peak' => 'Peak Season', 'off_peak' => 'Off-Peak Season', 'fcfs' => 'FCFS Season'];
$calendarState = static fn(array $segment): string => $segment['state'] === 'scheduled'
    ? (in_array($segment['type'], ['peak', 'off_peak', 'fcfs'], true)
        ? $segment['type'] : ($segment['method'] ?? 'scheduled')) : $segment['state'];
$calendarDateLabel = static fn(string $date): string => (new DateTimeImmutable($date))->format('M j');
$calendarHref = static function (int $year) use ($place): string {
    $query = ['slug' => $place['slug'], 'calendar_year' => $year];
    foreach (['season','site'] as $key) {
        if (isset($_GET[$key]) && is_string($_GET[$key]) && preg_match('/^\d{1,10}$/D', $_GET[$key])) {
            $query[$key] = $_GET[$key];
        }
    }
    return '/place.php?' . http_build_query($query) . '#operating-calendar';
};
foreach ($calendarViews as $view):
    $calendar=$view['calendar'];$roadAccessCalendar=$view['road'];$calendarId=$view['id'];
?>
<section class="place-section operating-calendar" id="<?= place_h($calendarId) ?>" aria-labelledby="<?= place_h($calendarId) ?>-heading">
    <header class="oc-header">
        <h2 id="<?= place_h($calendarId) ?>-heading"><?= $roadAccessCalendar?'Road Access Calendar':'Operating Calendar' ?></h2>
        <nav class="oc-year" aria-label="Calendar year">
            <?php if ($calendarYear > 1900): ?><a href="<?= place_h($calendarHref($calendarYear - 1)) ?>" aria-label="Previous calendar year">&#8249;</a><?php endif; ?>
            <strong><?= $calendarYear ?></strong>
            <?php if ($calendarYear < 2100): ?><a href="<?= place_h($calendarHref($calendarYear + 1)) ?>" aria-label="Next calendar year">&#8250;</a><?php endif; ?>
        </nav>
    </header>
    <div class="oc-summary">
        <?php if ($calendar['first'] !== null): ?>
            <span><?= $roadAccessCalendar?'Scheduled vehicle access':'Scheduled operating period' ?></span>
            <?php if ($calendar['scheduled_days'] === $calendar['days']): ?>
                <strong>Scheduled year-round</strong>
            <?php else: ?>
                <strong><?= place_h($calendarDateLabel($calendar['first'])) ?> to <?= place_h($calendarDateLabel($calendar['last'])) ?></strong>
                <small><?= (int) $calendar['scheduled_days'] ?> scheduled operating days</small>
            <?php endif; ?>
        <?php elseif ($calendar['managed']): ?>
            <strong>No scheduled operating days in <?= $calendarYear ?></strong>
        <?php else: ?>
            <strong>No scheduled opening dates published for <?= $calendarYear ?></strong>
        <?php endif; ?>
    </div>
    <svg class="oc-timeline" viewBox="0 0 <?= $calendar['days'] ?> 62" role="img" aria-labelledby="<?= place_h($calendarId) ?>-timeline-title">
        <title id="<?= place_h($calendarId) ?>-timeline-title">Annual operating timeline; dates and statuses are listed below.</title>
        <rect class="oc-unreported" x="0" y="25" width="<?= $calendar['days'] ?>" height="20" rx="4"/>
        <?php for ($month = 1; $month <= 12; ++$month):
            $monthDate = new DateTimeImmutable(sprintf('%04d-%02d-01', $calendarYear, $month));
            $x = (int) $monthDate->format('z');
            $center = $x + (int) $monthDate->format('t') / 2;
        ?>
            <text x="<?= $center ?>" y="16" text-anchor="middle"><?= place_h($monthDate->format('M')) ?></text>
            <line x1="<?= $x ?>" x2="<?= $x ?>" y1="22" y2="53"/>
        <?php endfor; ?>
        <?php foreach ($calendar['segments'] as $segment): if ($segment['state'] === 'unreported') continue; ?>
            <rect class="oc-<?= place_h($calendarState($segment)) ?>" x="<?= $segment['offset'] ?>" y="25" width="<?= $segment['days'] ?>" height="20"/>
        <?php endforeach; ?>
    </svg>
    <div class="oc-legend">
        <?php foreach (array_unique(array_map($calendarState, $calendar['segments'])) as $state): ?>
            <span><i class="oc-<?= place_h($state) ?>" aria-hidden="true"></i><?= place_h($calendarLabels[$state]) ?></span>
        <?php endforeach; ?>
    </div>
    <div class="oc-periods">
        <?php foreach ($calendar['segments'] as $segment): $state = $calendarState($segment); ?>
            <div class="oc-period">
                <i class="oc-<?= place_h($state) ?>" aria-hidden="true"></i>
                <div>
                    <strong><?= place_h($segment['name']) ?></strong>
                    <small><?= place_h($calendarDateLabel($segment['start'])) ?><?= $segment['start'] !== $segment['end'] ? ' to ' . place_h($calendarDateLabel($segment['end'])) : '' ?></small>
                </div>
                <?php if ($segment['name'] !== $calendarLabels[$state]): ?><span><?= place_h($calendarLabels[$state]) ?></span><?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <p class="oc-note"><?= $roadAccessCalendar?'Official vehicle access dates do not establish camping permission or actual road conditions. Check vehicle restrictions and current closures.':'Normal operating dates, not live booking availability. Individual Sites may have different rates, reservation methods or closures.' ?></p>
</section>
<?php endforeach; ?>

