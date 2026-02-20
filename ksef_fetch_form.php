<?php
/**
 * KSeF 2.0 - Formularz pobierania faktur
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Entity.php';
require_once __DIR__ . '/classes/KsefApi.php';
require_once __DIR__ . '/includes/auth.php';

requireAuth();

$pageTitle = 'Pobieranie faktur z KSeF';

$entityId = (int) ($_GET['entity_id'] ?? getSelectedEntity());

if (!$entityId || !userHasEntityAccess($entityId)) {
    setFlashMessage('error', 'Nie masz dostepu do tego podmiotu');
    redirect('dashboard.php');
}

$entity = new Entity();
if (!$entity->loadById($entityId)) {
    setFlashMessage('error', 'Podmiot nie znaleziony');
    redirect('dashboard.php');
}

$ksefApi = new KsefApi($entity);
$hasSession = $ksefApi->hasActiveSession();

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1><i class="fas fa-cloud-download-alt me-2"></i> Pobieranie faktur z KSeF</h1>
    <a href="dashboard.php?entity_id=<?= $entityId ?>" class="btn btn-outline-secondary">
        <i class="fas fa-arrow-left me-1"></i> Powrot
    </a>
</div>

<?php if (!$hasSession): ?>
<div class="alert alert-warning">
    <h5><i class="fas fa-exclamation-triangle me-2"></i> Brak aktywnej sesji KSeF</h5>
    <p>Aby pobrac faktury, musisz najpierw zainicjowac sesje z KSeF 2.0.</p>
    <a href="ksef_session.php?entity_id=<?= $entityId ?>" class="btn btn-primary">
        <i class="fas fa-plug me-1"></i> Inicjuj sesje KSeF
    </a>
</div>
<?php else: ?>

<div class="card mb-4">
    <div class="card-body">
        <div class="row align-items-center">
            <div class="col-md-6">
                <strong>Podmiot:</strong> <?= sanitize($entity->getName()) ?> (NIP: <?= sanitize(formatNip($entity->getTaxId())) ?>)
            </div>
            <div class="col-md-3">
                <span class="badge bg-success">Sesja aktywna</span>
                <small class="ms-2">Wygasa: <?= formatDate($entity->getKsefTokenExpiry(), 'H:i') ?></small>
            </div>
            <div class="col-md-3 text-end">
                <span class="badge bg-<?= $entity->getKsefEnvironment() === 'prod' ? 'danger' : 'warning' ?>">
                    <?= strtoupper($entity->getKsefEnvironment()) ?>
                </span>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0">Parametry pobierania</h5>
    </div>
    <div class="card-body">
        <form id="fetch-form">
            <div class="row mb-3">
                <div class="col-md-4">
                    <label for="date_from" class="form-label">Data od</label>
                    <input type="date" class="form-control" id="date_from" value="<?= date('Y-m-d', strtotime('-30 days')) ?>">
                </div>
                <div class="col-md-4">
                    <label for="date_to" class="form-label">Data do</label>
                    <input type="date" class="form-control" id="date_to" value="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-md-4">
                    <label for="subject_type" class="form-label">Typ zapytania</label>
                    <select class="form-select" id="subject_type">
                        <option value="subject2">Faktury zakupowe (otrzymane)</option>
                        <option value="subject1">Faktury sprzedazowe (wystawione)</option>
                    </select>
                </div>
            </div>
            <div class="row mb-3">
                <div class="col-md-4">
                    <label for="nip_filter" class="form-label">NIP kontrahenta (opcjonalnie)</label>
                    <input type="text" class="form-control" id="nip_filter" placeholder="np. 1234567890">
                </div>
            </div>
            <button type="button" class="btn btn-success" onclick="fetchInvoices()" id="btn-fetch">
                <i class="fas fa-download me-1"></i> Pobierz faktury z KSeF
            </button>
        </form>
    </div>
</div>

<div id="fetch-results" style="display:none;">
    <div class="card">
        <div class="card-header"><h5 class="mb-0">Wyniki synchronizacji</h5></div>
        <div class="card-body" id="results-content"></div>
    </div>
</div>

<div id="progress-log" class="mt-4" style="display:none;">
    <div class="card">
        <div class="card-header"><h5 class="mb-0">Log</h5></div>
        <div class="card-body p-0">
            <pre class="bg-dark text-light p-3 mb-0" id="log-content" style="max-height: 300px; overflow-y: auto;"></pre>
        </div>
    </div>
</div>

<script>
const entityId = <?= $entityId ?>;

function log(msg) {
    const el = document.getElementById('log-content');
    document.getElementById('progress-log').style.display = 'block';
    el.textContent += new Date().toLocaleTimeString() + ' - ' + msg + '\n';
    el.scrollTop = el.scrollHeight;
}

async function fetchInvoices() {
    const btn = document.getElementById('btn-fetch');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Pobieranie...';

    const dateFrom = document.getElementById('date_from').value + 'T00:00:00';
    const dateTo = document.getElementById('date_to').value + 'T23:59:59';
    const subjectType = document.getElementById('subject_type').value;
    const nip = document.getElementById('nip_filter').value;

    log('Rozpoczynam synchronizacje faktur z KSeF...');

    try {
        let url = `/api/fetch_invoices.php?entity_id=${entityId}&date_from=${encodeURIComponent(dateFrom)}&date_to=${encodeURIComponent(dateTo)}&subject_type=${subjectType}`;
        if (nip) url += '&nip=' + encodeURIComponent(nip);

        const resp = await fetch(url);
        const data = await resp.json();

        if (data.success) {
            log('Zaimportowano: ' + data.imported + ', Pominieto: ' + data.skipped);
            if (data.errors) data.errors.forEach(e => log('BLAD: ' + e));

            document.getElementById('results-content').innerHTML = `
                <div class="alert alert-success">
                    <p><strong>Znaleziono:</strong> ${data.total} | <strong>Zaimportowano:</strong> ${data.imported} | <strong>Pominieto:</strong> ${data.skipped}</p>
                </div>
                <a href="invoices.php?entity_id=${entityId}" class="btn btn-primary">Przejdz do faktur</a>`;
            document.getElementById('fetch-results').style.display = 'block';
        } else {
            log('BLAD: ' + (data.error || 'Nieznany blad'));
            document.getElementById('results-content').innerHTML = `<div class="alert alert-danger">${data.error}</div>`;
            document.getElementById('fetch-results').style.display = 'block';
        }
    } catch (err) {
        log('BLAD SIECI: ' + err.message);
    }

    btn.disabled = false;
    btn.innerHTML = '<i class="fas fa-download me-1"></i> Pobierz faktury z KSeF';
}
</script>

<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
