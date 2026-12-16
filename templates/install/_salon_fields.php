<?php
/**
 * Campi del salone, comuni a procedura guidata e sezione tecnica.
 * @var array<string,string> $values @var array<string,string> $errors @var string $logoUrl anteprima del logo attuale ('' se non c'è)
 */
$err = static fn (string $k): string => $errors[$k] ?? '';
?>
    <label>Nome del salone
        <input type="text" name="salon_name" value="<?= $e($values['salon_name']) ?>" maxlength="120" required>
        <?php if ($m = $err('salon_name')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Colore principale
        <input type="color" name="color_primary" value="<?= $e($values['color_primary']) ?>">
        <?php if ($m = $err('color_primary')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Colore d'accento
        <input type="color" name="color_accent" value="<?= $e($values['color_accent']) ?>">
        <?php if ($m = $err('color_accent')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Font
        <select name="font">
<?php foreach (\App\Install\ConfigForm::FONTS as $key => $label): ?>
            <option value="<?= $e($key) ?>"<?= $values['font'] === $key ? ' selected' : '' ?>><?= $e($label) ?></option>
<?php endforeach; ?>
        </select>
        <?php if ($m = $err('font')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Logo (JPG, PNG o WebP, massimo 5 MB; facoltativo)
        <?php if ($logoUrl !== ''): ?><img class="thumb" src="<?= $e($logoUrl) ?>" alt="" height="64"><?php endif; ?>
        <input type="file" name="logo" accept="image/jpeg,image/png,image/webp">
        <?php if ($m = $err('logo')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Indirizzo del sito (esempio: https://www.salone.it)
        <input type="url" name="base_url" value="<?= $e($values['base_url']) ?>" required>
        <?php if ($m = $err('base_url')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Fuso orario
        <input type="text" name="timezone" value="<?= $e($values['timezone']) ?>" list="timezones" required>
        <datalist id="timezones"><option value="Europe/Rome"></option></datalist>
        <?php if ($m = $err('timezone')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
