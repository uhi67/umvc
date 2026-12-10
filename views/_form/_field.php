<?php
/**
 * This view renders a validated form field
 */

/** @var Field $field */

/** @var App $this */

use educalliance\umvc\App;
use educalliance\umvc\Field;

$hasErrors = $field->error ? 'has-error' : '';
?>
<div class="form-group form-field-normal field-<?= $field->type ?> <?= $field->divClass ?><?= $hasErrors ?>" <?= $field->renderOptions(
    $field->divOptions
) ?>>
    <?php if ($field->type != 'submit' && $field->label !== false): ?>
        <label for="<?= $field->id ?>" <?= $field->labelClass(
        ) ?>><?= $field->label ?><?= $field->requiredMark ?></label>
    <?php endif; ?>
    <?= $field->renderInput(); ?>
    <div class="field-error"><?= htmlspecialchars((string)$field->error, ENT_QUOTES) ?></div>
</div>
