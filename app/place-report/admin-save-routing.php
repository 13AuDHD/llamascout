<?php

declare(strict_types=1);

/** This request only commits staged gallery data, never questionnaire answers. */
function llama_admin_report_is_photo_only(string $action, bool $background, array $input): bool
{
    return $action === 'save-report' && $background
        && in_array($input['admin_photo_only'] ?? null, ['1', 1], true);
}

/**
 * One target kind per normal Admin report save.
 *
 * A mapped Facility uses the existing Area-scoped writer. A linked Facility
 * uses the separate save-linked-facility action, and Resources have their own
 * Admin editor. Photo-only requests use a separately verified gallery owner.
 *
 * Legacy/missing report modes fail closed instead of saving Place + Site +
 * Area in one request.
 *
 * @return list<'place'|'site'|'area'>
 */
function llama_admin_report_save_targets(string $mode, bool $photoOnly = false): array
{
    if ($photoOnly) {
        return [];
    }

    return match ($mode) {
        'place' => ['place'],
        'site' => ['site'],
        'facility', 'area' => ['area'],
        default => throw new InvalidArgumentException(
            'Select one Place, Site, or Facility report before saving.'
        ),
    };
}
