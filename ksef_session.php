<?php
/**
 * KSeF 2.0 Session Management Page
 * Initialize, monitor, and terminate KSeF sessions
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Entity.php';
require_once __DIR__ . '/classes/KsefApi.php';
require_once __DIR__ . '/includes/auth.php';

requireAuth();

$pageTitle = 'Sesja KSeF 2.0';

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

// Get session history
$db = Database::getInstance();
$sessionHistory = $db->fetchAll(
    "SELECT * FROM ksef_sessions WHERE entity_id = ? ORDER BY started_at DESC LIMIT 10",
    [$entityId]
);

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1><i class="fas fa-plug me-2"></i> Sesja KSeF 2.0</h1>
    <a href="dashboard.php?entity_id=<?= $entityId ?>" class="btn btn-outline-secondary">
        <i class="fas fa-arrow-left me-1"></i> Powrot
    </a>
</div>

<!-- Entity Info -->
<div class="card mb-4">
    <div class="card-body">
        <div class="row">
            <div class="col-md-4">
                <strong>Podmiot:</strong> <?= sanitize($entity->getName()) ?>
            </div>
            <div class="col-md-3">
                <strong>NIP:</strong> <?= sanitize(formatNip($entity->getTaxId())) ?>
            </div>
            <div class="col-md-3">
                <strong>Srodowisko:</strong>
                <span class="badge bg-<?= $entity->getKsefEnvironment() === 'prod' ? 'danger' : 'warning' ?>">
                    <?= strtoupper($entity->getKsefEnvironment()) ?>
                </span>
            </div>
            <div class="col-md-2">
                <strong>Certyfikat:</strong>
                <?php if ($entity->hasCertificate()): ?>
                <span class="badge bg-success">Zaladowany</span>
                <?php else: ?>
                <span class="badge bg-danger">Brak</span>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Session Status -->
<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0">Status sesji</h5>
    </div>
    <div class="card-body">
        <div id="session-status">
            <?php if ($hasSession): ?>
            <div class="alert alert-success">
                <h5><i class="fas fa-check-circle me-2"></i> Sesja aktywna</h5>
                <p class="mb-1"><strong>Wygasa:</strong> <?= formatDate($entity->getKsefTokenExpiry(), 'Y-m-d H:i:s') ?></p>
                <?php if ($entity->getKsefSessionReference()): ?>
                <p class="mb-0"><strong>Ref:</strong> <code><?= sanitize($entity->getKsefSessionReference()) ?></code></p>
                <?php endif; ?>
            </div>
            <div class="d-flex gap-2">
                <button class="btn btn-info" onclick="checkSessionStatus()">
                    <i class="fas fa-sync-alt me-1"></i> Sprawdz status
                </button>
                <button class="btn btn-warning" onclick="terminateSession()">
                    <i class="fas fa-stop-circle me-1"></i> Zakoncz sesje
                </button>
                <a href="ksef_fetch_form.php?entity_id=<?= $entityId ?>" class="btn btn-success">
                    <i class="fas fa-cloud-download-alt me-1"></i> Pobierz faktury
                </a>
                <button class="btn btn-primary" onclick="getUpo()">
                    <i class="fas fa-file-download me-1"></i> Pobierz UPO
                </button>
            </div>
            <?php else: ?>
            <div class="alert alert-secondary">
                <h5><i class="fas fa-times-circle me-2"></i> Brak aktywnej sesji</h5>
                <p class="mb-0">Zainicjuj sesje aby rozpoczac prace z KSeF 2.0.</p>
            </div>

            <?php if ($entity->getAuthMethod() === 'certificate' && $entity->hasCertificate()): ?>
            <div class="mt-3">
                <h6>Inicjalizacja sesji certyfikatem</h6>
                <div class="mb-3">
                    <label for="cert_password" class="form-label">Haslo certyfikatu</label>
                    <input type="password" class="form-control" id="cert_password" style="max-width: 400px;">
                    <div class="form-text">Podaj haslo do certyfikatu PFX/P12</div>
                </div>
                <button class="btn btn-primary" onclick="initSessionCertificate()" id="btn-init-cert">
                    <i class="fas fa-plug me-1"></i> Inicjuj sesje certyfikatem
                </button>
            </div>
            <?php elseif ($entity->getAuthMethod() === 'token'): ?>
            <div class="mt-3">
                <h6>Inicjalizacja sesji tokenem</h6>
                <div class="mb-3">
                    <label for="auth_token" class="form-label">Token autoryzacyjny</label>
                    <input type="text" class="form-control" id="auth_token" style="max-width: 600px;">
                    <div class="form-text">Token z portalu KSeF</div>
                </div>
                <button class="btn btn-primary" onclick="initSessionToken()" id="btn-init-token">
                    <i class="fas fa-plug me-1"></i> Inicjuj sesje tokenem
                </button>
            </div>
            <?php else: ?>
            <div class="alert alert-warning mt-3">
                <i class="fas fa-exclamation-triangle me-1"></i>
                Brak skonfigurowanego certyfikatu. Przejdz do
                <a href="entity_form.php?id=<?= $entityId ?>">ustawien podmiotu</a> aby zaladowac certyfikat.
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>

        <div id="session-log" class="mt-3" style="display:none;">
            <pre class="bg-dark text-light p-3 rounded" id="log-content" style="max-height: 300px; overflow-y: auto;"></pre>
        </div>
    </div>
</div>

<!-- Session History -->
<?php if (!empty($sessionHistory)): ?>
<div class="card">
    <div class="card-header">
        <h5 class="mb-0">Historia sesji</h5>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Referencja</th>
                        <th>Metoda</th>
                        <th>Rozpoczeto</th>
                        <th>Zakonczono</th>
                        <th>Wyslane</th>
                        <th>Pobrane</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sessionHistory as $session): ?>
                    <tr>
                        <td><code><?= sanitize(substr($session['session_reference'], 0, 20)) ?>...</code></td>
                        <td><span class="badge bg-info"><?= sanitize($session['auth_method']) ?></span></td>
                        <td><?= formatDate($session['started_at'], 'Y-m-d H:i') ?></td>
                        <td><?= $session['terminated_at'] ? formatDate($session['terminated_at'], 'Y-m-d H:i') : '-' ?></td>
                        <td><?= (int) $session['invoices_sent'] ?></td>
                        <td><?= (int) $session['invoices_received'] ?></td>
                        <td>
                            <span class="badge bg-<?= $session['status'] === 'active' ? 'success' : 'secondary' ?>">
                                <?= sanitize($session['status']) ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
const entityId = <?= $entityId ?>;
const apiBase = '/api/session.php';

function log(msg) {
    const el = document.getElementById('log-content');
    const logDiv = document.getElementById('session-log');
    logDiv.style.display = 'block';
    el.textContent += new Date().toLocaleTimeString() + ' - ' + msg + '\n';
    el.scrollTop = el.scrollHeight;
}

async function initSessionCertificate() {
    const btn = document.getElementById('btn-init-cert');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Laczenie...';

    try {
        // Step 1: Get challenge
        log('Pobieranie wyzwania autoryzacyjnego...');
        const challengeResp = await fetch(`${apiBase}?action=challenge&entity_id=${entityId}`);
        const challengeData = await challengeResp.json();

        if (!challengeData.success) {
            throw new Error(challengeData.error || 'Blad pobierania challenge');
        }
        log('Otrzymano challenge: ' + challengeData.challenge.substring(0, 20) + '...');

        // Step 2: Init session with certificate
        log('Inicjalizacja sesji z certyfikatem...');
        const certPassword = document.getElementById('cert_password').value;

        const formData = new FormData();
        formData.append('action', 'init_signed');
        formData.append('entity_id', entityId);
        formData.append('challenge', challengeData.challenge);
        formData.append('timestamp', challengeData.timestamp);
        formData.append('cert_password', certPassword);

        const initResp = await fetch(apiBase, { method: 'POST', body: formData });
        const initData = await initResp.json();

        if (!initData.success) {
            throw new Error(initData.error || 'Blad inicjalizacji sesji');
        }

        log('Sesja zainicjowana pomyslnie!');
        log('Ref: ' + initData.referenceNumber);
        log('Wygasa: ' + initData.expiry);

        setTimeout(() => location.reload(), 1500);
    } catch (err) {
        log('BLAD: ' + err.message);
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-plug me-1"></i> Inicjuj sesje certyfikatem';
    }
}

async function initSessionToken() {
    const btn = document.getElementById('btn-init-token');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Laczenie...';

    try {
        log('Pobieranie wyzwania autoryzacyjnego...');
        const challengeResp = await fetch(`${apiBase}?action=challenge&entity_id=${entityId}`);
        const challengeData = await challengeResp.json();

        if (!challengeData.success) {
            throw new Error(challengeData.error || 'Blad pobierania challenge');
        }

        log('Inicjalizacja sesji z tokenem...');
        const authToken = document.getElementById('auth_token').value;

        const formData = new FormData();
        formData.append('action', 'init_token');
        formData.append('entity_id', entityId);
        formData.append('auth_token', authToken);
        formData.append('challenge', challengeData.challenge);
        formData.append('timestamp', challengeData.timestamp);

        const initResp = await fetch(apiBase, { method: 'POST', body: formData });
        const initData = await initResp.json();

        if (!initData.success) {
            throw new Error(initData.error || 'Blad inicjalizacji sesji');
        }

        log('Sesja zainicjowana pomyslnie!');
        setTimeout(() => location.reload(), 1500);
    } catch (err) {
        log('BLAD: ' + err.message);
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-plug me-1"></i> Inicjuj sesje tokenem';
    }
}

async function checkSessionStatus() {
    try {
        log('Sprawdzanie statusu sesji...');
        const resp = await fetch(`${apiBase}?action=status&entity_id=${entityId}`);
        const data = await resp.json();

        if (data.success) {
            log('Kod przetwarzania: ' + data.processingCode);
            log('Opis: ' + data.processingDescription);
            log('Wyslane elementy: ' + data.numberOfElementsSent);
        } else {
            log('Blad: ' + (data.error || 'Nieznany blad'));
        }
    } catch (err) {
        log('BLAD: ' + err.message);
    }
}

async function terminateSession() {
    if (!confirm('Czy na pewno chcesz zakonczyc sesje KSeF?')) return;

    try {
        log('Konczenie sesji...');
        const resp = await fetch(`${apiBase}?action=terminate&entity_id=${entityId}`);
        const data = await resp.json();

        if (data.success) {
            log('Sesja zakonczona pomyslnie.');
            setTimeout(() => location.reload(), 1500);
        } else {
            log('Blad: ' + (data.error || 'Nie udalo sie zakonczyc sesji'));
        }
    } catch (err) {
        log('BLAD: ' + err.message);
    }
}

async function getUpo() {
    try {
        log('Pobieranie UPO...');
        const resp = await fetch(`${apiBase}?action=upo&entity_id=${entityId}`);
        const data = await resp.json();

        if (data.success) {
            log('UPO pobrane pomyslnie.');
            // Download UPO as file
            const blob = new Blob([data.upo], { type: 'application/xml' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'UPO_' + (data.referenceNumber || 'unknown') + '.xml';
            a.click();
        } else {
            log('Blad: ' + (data.error || 'Nie udalo sie pobrac UPO'));
        }
    } catch (err) {
        log('BLAD: ' + err.message);
    }
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
