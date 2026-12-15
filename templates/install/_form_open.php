<?php /** Apertura comune dei form della procedura: CSRF e numero del passo. */ ?>
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="step" value="<?= (int) $step ?>">
