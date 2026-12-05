<?php
// One visit applies to this contribution, never to every Site in the Place.
$visitLengthOptions = llama_report_question('visit_length_of_stay')['options'];
?>
<details class="contribution-section place-update-observation-section" open>
    <summary><span><i aria-hidden="true"><?= llama_icon('calendar-check') ?></i> Visit Details</span>
        <small>When you personally observed these changes</small></summary>
    <div class="contribution-section-body">
        <div class="contribution-grid" data-scout-card-group="Visit Details" data-scout-card-key="visit_details">
            <label class="contribution-field">
                <span>Date Visited *</span>
                <input type="date" name="visited_at" value="<?= $e($visitedAtValue) ?>" required>
            </label>
            <label class="contribution-field">
                <span>Length of Stay *</span>
                <select name="visit_length_of_stay" required>
                    <option value="">Select...</option>
                    <?php foreach ($visitLengthOptions as $value => $label): ?>
                        <option value="<?= $e($value) ?>" <?= (string)$value === $visitLengthValue ? 'selected' : '' ?>><?= $e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <label class="contribution-field contribution-field-wide" data-scout-card-step="Notes for the reviewer">
            <span>Notes for the reviewer</span>
            <textarea name="contributor_notes" rows="4" placeholder="Explain what changed, what you personally observed, or anything the moderator should verify."><?= $e($contributorNotesValue) ?></textarea>
        </label>
    </div>
</details>
