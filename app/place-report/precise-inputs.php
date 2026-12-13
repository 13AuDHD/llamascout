<?php
declare(strict_types=1);

/** Separate the native input from the historical field/storage identity. */
function llama_place_report_precise_metadata(array $field): array
{
    $key = (string) ($field['key'] ?? '');
    $feet = ['site_length_feet','site_width_feet','parking_length_feet','tent_pad_length_feet',
        'tent_pad_width_feet','overhead_clearance_feet','parking_clearance_feet',
        'walking_distance_from_vehicle','facility_hose_length'];
    $miles = ['nearest_town','nearest_fuel','nearest_ev_charging','nearest_propane',
        'nearest_alcohol_sales','nearest_grocery','nearest_water','nearest_toilet','nearest_hospital'];
    $counts = ['max_people','vehicle_capacity','stay_limit_days','visit_length_of_stay'];
    $times = ['check_in_begins','checkout_ends','generator_quiet_hours_begin','generator_quiet_hours_end',
        'place_quiet_hours_begin','place_quiet_hours_end','place_opening_time','place_closing_time',
        'place_gate_opening_time','place_gate_closing_time','approach_gate_opens','approach_gate_closes',
        'service_laundry_last_load'];
    if (in_array($key, $times, true)) {
        $field['precise_control'] = 'time';
        $field['step'] = '60';
        // Old road hour keys were integers. Keep their familiar labels while
        // using the same HH:MM canonical values as every other clock field.
        if (in_array($key, ['approach_gate_opens','approach_gate_closes'], true)) {
            $hours = [];
            foreach ((array) ($field['options'] ?? []) as $hour => $label) {
                $hours[sprintf('%02d:00', (int) $hour)] = $label;
            }
            $field['options'] = $hours;
        }
        $field['precise_options'] = array_intersect_key((array) ($field['options'] ?? []),
            array_flip(['anytime','sunrise','sunset']));
    } elseif (in_array($key, $feet, true) || in_array($key, $miles, true)
        || in_array($key, $counts, true) || $key === 'generator_max_run_hours') {
        $whole = in_array($key, $counts, true);
        $field['precise_control'] = 'number';
        $field['step'] = $whole ? '1' : '0.01';
        $field['decimal_places'] = $whole ? 0 : 2;
        $field['inputmode'] = $whole ? 'numeric' : 'decimal';
        $field['min'] = $whole ? 1 : 0;
        $field['max'] = $whole ? 100000 : 10000;
        $field['measurement_unit'] = in_array($key,$feet,true) ? 'ft'
            : (in_array($key,$miles,true) ? 'mi'
            : (in_array($key,['stay_limit_days','visit_length_of_stay'],true) ? 'days'
            : ($key === 'generator_max_run_hours' ? 'hours' : '')));
        $field['precise_options'] = array_intersect_key((array) ($field['options'] ?? []),
            array_flip(['unlimited','overnight','permit-limit','varies-by-season','other',
                'at-vehicle','no_hose','On site','on-site','on_site']));
        if ($key === 'stay_limit_days') $field['measurement_units']=['days'=>'Days','nights'=>'Nights'];
        if ($key === 'vehicle_capacity') {
            $field['options']['11'] = '11 vehicles';
            $field['legacy_values']['10+'] = '10+ vehicles (exact count not recorded)';
        }
    } elseif (($field['type'] ?? '') === 'number') {
        $field['inputmode'] ??= (string) ($field['step'] ?? '') === '1' ? 'numeric' : 'decimal';
        if (in_array((string) ($field['step'] ?? ''), ['.01','0.01'], true)) {
            $field['decimal_places'] ??= 2;
        }
    }
    return $field;
}

function llama_place_report_precise_form_value(array $field, string $value): string
{
    if (in_array($value,['unknown',llama_place_report_unknown_token(),
        llama_place_report_unanswered_token()],true)) return '';
    if (($field['precise_control'] ?? '') === 'time') {
        return llama_place_report_clock_value($field,$value) ?? $value;
    }
    if (($field['measurement_unit'] ?? '') === 'mi'
        && preg_match('/^(\d+(?:\.\d+)?) miles?$/iD',$value,$match)) return $match[1];
    return $value;
}

function llama_place_report_precise_legacy_value(array $field, string $value): bool
{
    return !is_numeric($value) && $value !== 'unknown'
        && (array_key_exists($value,(array) ($field['options'] ?? []))
            || array_key_exists($value,(array) ($field['legacy_values'] ?? [])));
}

/** One submitted input, plus an unnamed selector for non-numeric/time answers. */
function llama_place_report_render_precise_input(
    array $field,string $name,mixed $value,bool $required=false,string $id=''
): void {
    $e = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES,'UTF-8');
    $kind = $field['precise_control'];
    $value = llama_place_report_precise_form_value($field,is_scalar($value) ? (string)$value : '');
    $stayUnits=($field['key']??'')==='stay_limit_days';
    $nightValue=$stayUnits&&preg_match('/^([1-9][0-9]{0,5}) nights?$/D',$value,$nightMatch);
    $native = $nightValue || $value === '' || ($kind === 'number' ? is_numeric($value)
        : (bool) preg_match('/^\d{2}:\d{2}(?::\d{2})?$/D',$value));
    $options = (array) ($field['precise_options'] ?? []);
    $legacy = (array) ($field['legacy_values'] ?? []) + (array) ($field['options'] ?? []);
    $unit = (string) ($field['measurement_unit'] ?? '');
    $entryLabel = $kind === 'time' ? 'Time' : match ($unit) {
        'ft' => 'Feet',
        'mi' => 'Miles',
        'days' => 'Days',
        'hours' => 'Hours',
        default => match ($field['key'] ?? '') {
            'max_people' => 'People',
            'vehicle_capacity' => 'Vehicles',
            default => 'Number',
        },
    };
    // Pure numeric fields with units already in the heading need no extra
    // control. If a selector is needed, put the unit in its first option.
    $showUnit = $unit !== '' && !preg_match('/\('.preg_quote($unit,'/').'\)/i', (string) $field['label']);
    if (!$native && !isset($options[$value])) $options[$value] = $legacy[$value] ?? ('Recorded: '.$value);
    ?>
    <div data-precise-control="<?= $e($kind) ?>"
        data-precise-key="<?= $e($field['key'] ?? '') ?>"
        data-precise-show-unit="<?= $showUnit ? '1' : '0' ?>"
        data-precise-labels="<?= $e(json_encode($legacy,JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
        <?php if ($stayUnits): ?>
            <input data-precise-value type="text" name="<?= $e($name) ?>" value="<?= $e($value) ?>" hidden readonly style="display:none" aria-label="<?= $e($field['label']) ?>">
            <input data-precise-number type="number" <?= $id!==''?'id="'.$e($id).'"':'' ?> value="<?= $e($nightValue?$nightMatch[1]:($native?$value:'')) ?>"
                min="1" max="100000" step="1" inputmode="numeric" aria-label="<?= $e($field['label']) ?>" <?= $required?'required':'' ?> <?= !$native?'hidden disabled':'' ?>>
        <?php else: ?>
        <input data-precise-value
            <?= $id !== '' ? 'id="'.$e($id).'"' : '' ?>
            name="<?= $e($name) ?>" type="<?= $native ? $e($kind) : 'text' ?>"
            value="<?= $e($value) ?>" aria-label="<?= $e($field['label']) ?>"
            <?= $required ? 'required' : '' ?>
            <?= !$native ? 'hidden readonly style="display:none"' : '' ?>
            <?php foreach (['min','max','step','inputmode'] as $attr): ?>
                <?= isset($field[$attr]) ? $attr.'="'.$e($field[$attr]).'"' : '' ?>
            <?php endforeach; ?>>
        <?php endif; ?>
        <select data-precise-mode aria-label="<?= $e($field['label']) ?> answer type"
            <?= !$options && !$showUnit ? 'hidden style="display:none"' : '' ?>>
            <option value=""><?= $e($entryLabel) ?></option>
            <?php if ($stayUnits): ?><option value="__nights_unit__" <?= $nightValue?'selected':'' ?>>Nights</option><?php endif; ?>
            <?php foreach ($options as $token => $label): ?>
                <option value="<?= $e($token) ?>"
                    <?= !$native && (string)$token === $value ? 'selected' : '' ?>
                    <?= !array_key_exists($token,(array) ($field['precise_options'] ?? [])) ? 'data-precise-recorded' : '' ?>
                ><?= $e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php
}

function llama_place_report_precise_input_script(): void
{
    static $loaded=false;
    if ($loaded) return;
    $loaded=true;
    ?>
    <link rel="stylesheet" href="https://llamascout.com/css/site/features/precise-input.css?v=<?= (int)filemtime(dirname(__DIR__,2).'/css/site/features/precise-input.css') ?>">
    <script defer src="https://llamascout.com/js/precise-input.js?v=<?= (int)filemtime(dirname(__DIR__,2).'/js/precise-input.js') ?>"></script>
    <?php
}
