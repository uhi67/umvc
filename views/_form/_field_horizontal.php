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
<div id="form-<?= $field->id ?>"
     class="form-group row field-<?= $field->type ?> <?= $field->divClass ?><?= $hasErrors ?>" <?= $field->renderOptions(
    $field->divOptions
) ?>>
    <?php if ($field->label !== false): ?>
        <label for="<?= $field->id ?>" <?= $field->labelClass() ?>>
            <?= $field->type != 'submit' ? $field->label : '' ?>
            <?= $field->requiredMark ?>
        </label>
    <?php endif; ?>
    <?php if ($field->notice): ?>
        <div <?= $field->noticeClass() ?>>
            <?= $field->notice; ?>
        </div>
    <?php endif; ?>
    <div class="<?= $field->form->wrapperClass ?>">
        <?= $field->renderInput(); ?>
        <div class="field-error"><?= htmlspecialchars((string)$field->error, ENT_QUOTES) ?></div>
        <div class="field-hint"><?= $field->hint ?></div>
    </div>
</div>
