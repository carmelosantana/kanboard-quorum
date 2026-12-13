<?php
use Kanboard\Plugin\Quorum\Model\Slots;

$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id = $new ? 'quorum-new' : 'quorum-edit';
$text = static fn (string $key): string => is_string($values[$key] ?? null) ? $values[$key] : '';
$length = (int)($text('length') !== '' ? $text('length') : Slots::DEFAULT_LENGTH);
$times = is_array($values['times'] ?? null) ? array_values($values['times']) : [];
$count = min(Slots::MAX, max($rows, count($times)));
$invalid = static fn (string $key) => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="'.$id.'-'.str_replace('.', '-', $key).'-error"' : '';
$error = static fn (string $key) => isset($errors[$key])
    ? '<span class="quorum-error" id="'.$id.'-'.str_replace('.', '-', $key).'-error">'.$e($errors[$key]).'</span>' : '';
?>
<label class="quorum-span" for="<?= $id ?>-title">Title
    <input id="<?= $id ?>-title" name="title" maxlength="200" required value="<?= $e($text('title')) ?>"<?= $invalid('title') ?> placeholder="What are you meeting about?">
    <?= $error('title') ?>
</label>
<label for="<?= $id ?>-length">Length
    <select id="<?= $id ?>-length" name="length"<?= $invalid('length') ?>>
        <?php foreach (Slots::LENGTHS as $minutes): ?>
            <option value="<?= $minutes ?>"<?= $minutes === $length ? ' selected' : '' ?>><?= $e(Slots::lengthLabel($minutes)) ?></option>
        <?php endforeach ?>
    </select>
    <?= $error('length') ?>
</label>
<label for="<?= $id ?>-note">Note <small>optional</small>
    <textarea id="<?= $id ?>-note" name="note" maxlength="2000" rows="2"<?= $invalid('note') ?>><?= $e($text('note')) ?></textarea>
    <?= $error('note') ?>
</label>
<fieldset class="quorum-span quorum-times-input" data-quorum-max="<?= Slots::MAX ?>">
    <legend><?= $new ? 'Times to offer' : 'Add times' ?> <small>in <?= $e($zone) ?>, your Kanboard time zone</small></legend>
    <?= $error('times') ?>
    <?php for ($i = 0; $i < $count; $i++): $row = is_array($times[$i] ?? null) ? $times[$i] : []; ?>
        <div class="quorum-row">
            <label>Date <input type="date" name="times[<?= $i ?>][date]" value="<?= $e(is_string($row['date'] ?? null) ? $row['date'] : '') ?>"<?= $invalid('time.'.$i) ?>></label>
            <label>Start <input type="time" name="times[<?= $i ?>][time]" step="300" value="<?= $e(is_string($row['time'] ?? null) ? $row['time'] : '') ?>"<?= $invalid('time.'.$i) ?>></label>
            <?= $error('time.'.$i) ?>
        </div>
    <?php endfor ?>
    <button type="button" class="quorum-link" data-quorum-add hidden><i class="fa fa-plus" aria-hidden="true"></i> Add another time</button>
</fieldset>
