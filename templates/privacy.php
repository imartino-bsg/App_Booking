<!-- Modello da far verificare a un consulente privacy -->
<section class="card booking-card privacy">
    <h1>Informativa sulla privacy</h1>

    <h2>Titolare del trattamento</h2>
    <p>
        <?= $e($legalName) ?>
        <?php if ($vatNumber !== ''): ?><br>P. IVA <?= $e($vatNumber) ?><?php endif; ?>
        <?php if ($address !== ''): ?><br><?= $e($address) ?><?php endif; ?>
        <?php if ($email !== ''): ?><br>Email: <a href="mailto:<?= $e($email) ?>"><?= $e($email) ?></a><?php endif; ?>
    </p>

    <h2>Dati trattati</h2>
    <p>Nome, indirizzo email e numero di telefono, e i dati dei tuoi appuntamenti (data, ora, servizi, operatore).</p>

    <h2>Finalità</h2>
    <p>Gestire i tuoi appuntamenti e inviarti conferme, promemoria e comunicazioni su eventuali modifiche o annullamenti.</p>

    <h2>Base giuridica</h2>
    <p>Esecuzione del servizio da te richiesto (la prenotazione di un appuntamento).</p>

    <h2>Conservazione</h2>
    <p>I dati sono conservati per il tempo necessario a gestire gli appuntamenti e gli obblighi di legge, poi cancellati. Puoi chiederne la cancellazione in qualsiasi momento.</p>

    <h2>I tuoi diritti</h2>
    <p>Puoi chiedere l'accesso ai tuoi dati, la rettifica, la cancellazione, la limitazione o l'opposizione al trattamento, e la portabilità, scrivendo al titolare. Dalla tua area personale puoi anche chiedere la cancellazione dei dati. Hai inoltre il diritto di proporre reclamo al Garante per la protezione dei dati personali.</p>

    <h2>Servizi esterni</h2>
    <p>L'accesso avviene con il tuo account Google: Google ci comunica nome, indirizzo email e identificativo dell'account. Non usiamo cookie di profilazione né strumenti di analisi: solo cookie tecnici necessari al funzionamento del sito.</p>
</section>
