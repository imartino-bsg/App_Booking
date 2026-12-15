<?php
/**
 * @var string $salonName
 * @var ?string $heroUrl
 * @var string $description
 * @var array<string, list<array{name:string, price:?string, duration:string}>> $categories
 * @var list<array{name:string, photoUrl:string}> $team
 * @var list<array{day:string, text:string}> $hours
 * @var list<array{text:string, reason:?string}> $closures
 */
?>
<div class="showcase">
<?php if ($heroUrl !== null): ?>
    <img class="hero" src="<?= $e($heroUrl) ?>" alt="<?= $e($salonName) ?>">
<?php endif; ?>

    <a class="button primary book-now" href="<?= $e($basePath) ?>/prenota">Prenota ora</a>

<?php if ($description !== ''): ?>
    <section class="about">
        <p><?= nl2br($e($description)) ?></p>
    </section>
<?php endif; ?>

<?php if ($categories !== []): ?>
    <section class="services">
        <h2>Servizi</h2>
<?php foreach ($categories as $category => $items): ?>
        <h3><?= $e((string) $category) ?></h3>
        <ul class="service-list">
<?php foreach ($items as $item): ?>
            <li>
                <span class="service-name"><?= $e($item['name']) ?></span>
                <span class="service-meta"><?= $e($item['duration']) ?><?= $item['price'] !== null ? ' · ' . $e($item['price']) : '' ?></span>
            </li>
<?php endforeach; ?>
        </ul>
<?php endforeach; ?>
    </section>
<?php endif; ?>

<?php if ($team !== []): ?>
    <section class="team">
        <h2>Il team</h2>
        <ul class="team-list">
<?php foreach ($team as $member): ?>
            <li>
                <img src="<?= $e($member['photoUrl']) ?>" alt="" width="96" height="96" loading="lazy">
                <span><?= $e($member['name']) ?></span>
            </li>
<?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

    <section class="hours">
        <h2>Orari</h2>
        <dl class="hours-list">
<?php foreach ($hours as $h): ?>
            <dt><?= $e($h['day']) ?></dt>
            <dd><?= $e($h['text']) ?></dd>
<?php endforeach; ?>
        </dl>
<?php foreach ($closures as $c): ?>
        <p class="closure-notice" role="note"><strong><?= $e($c['text']) ?></strong><?= $c['reason'] !== null ? ' – ' . $e($c['reason']) : '' ?></p>
<?php endforeach; ?>
    </section>

<?php if ($address !== '' || $phoneUrl !== null || $whatsappUrl !== null || $instagramUrl !== null): ?>
    <section class="contacts">
        <h2>Dove siamo</h2>
<?php if ($address !== ''): ?>
        <p class="address"><?= $e($address) ?></p>
        <p><a class="button secondary" href="<?= $e((string) $mapsUrl) ?>" rel="noopener">Apri in Google Maps</a></p>
<?php endif; ?>
        <ul class="contact-links">
<?php if ($phoneUrl !== null): ?>
            <li><a class="button secondary" href="<?= $e($phoneUrl) ?>">Telefono: <?= $e($phone) ?></a></li>
<?php endif; ?>
<?php if ($whatsappUrl !== null): ?>
            <li><a class="button secondary" href="<?= $e($whatsappUrl) ?>" rel="noopener">WhatsApp</a></li>
<?php endif; ?>
<?php if ($instagramUrl !== null): ?>
            <li><a class="button secondary" href="<?= $e($instagramUrl) ?>" rel="noopener">Instagram</a></li>
<?php endif; ?>
        </ul>
    </section>
<?php endif; ?>

    <footer class="showcase-footer">
<?php if ($legalName !== '' || $vatNumber !== ''): ?>
        <p><?= $e($legalName) ?><?= $legalName !== '' && $vatNumber !== '' ? ' · ' : '' ?><?= $vatNumber !== '' ? 'P. IVA ' . $e($vatNumber) : '' ?></p>
<?php endif; ?>
        <p>
            <a href="<?= $e($basePath) ?>/privacy">Privacy</a> ·
            <a href="<?= $e($basePath) ?>/admin">Area riservata</a>
        </p>
    </footer>
</div>
