<?php
/**
 * Dashboard - KSeF 2.0 Invoice Manager
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Entity.php';
require_once __DIR__ . '/classes/Invoice.php';
require_once __DIR__ . '/includes/auth.php';

requireAuth();

$pageTitle = 'Dashboard';

$db = Database::getInstance();
$user = new User();
$user->loadById($_SESSION['user_id']);
$entity = new Entity();
$invoice = new Invoice();

$userEntities = $user->getUserEntities();

$selectedEntityId = null;
if (isset($_GET['entity_id']) && !empty($_GET['entity_id'])) {
    $selectedEntityId = (int)$_GET['entity_id'];
    setSelectedEntity($selectedEntityId);
} else {
    $selectedEntityId = getSelectedEntity();
    if ($selectedEntityId === null && !empty($userEntities)) {
        $selectedEntityId = $userEntities[0]['id'];
        setSelectedEntity($selectedEntityId);
    }
}

$summaryData = [
    'total_invoices' => 0,
    'new_invoices' => 0,
    'exported_invoices' => 0,
    'sent_invoices' => 0,
    'total_entities' => count($userEntities),
    'last_sync' => 'Nigdy'
];

$recentInvoices = [];

if ($selectedEntityId) {
    $entity->loadById($selectedEntityId);

    $summaryData['total_invoices'] = $invoice->countInvoicesByEntity($selectedEntityId);
    $summaryData['new_invoices'] = $invoice->countInvoicesByEntity($selectedEntityId, ['exported' => false]);
    $summaryData['exported_invoices'] = $invoice->countInvoicesByEntity($selectedEntityId, ['exported' => true]);
    $summaryData['sent_invoices'] = $invoice->countInvoicesByEntity($selectedEntityId, ['send_status' => 'accepted']);

    $lastSync = $db->fetchRow(
        "SELECT created_at FROM activity_logs WHERE action = 'sync_invoices' AND entity_id = ? ORDER BY created_at DESC LIMIT 1",
        [$selectedEntityId]
    );
    if ($lastSync) {
        $summaryData['last_sync'] = formatDate($lastSync['created_at'], 'Y-m-d H:i');
    }

    $recentInvoices = $invoice->getInvoicesByEntity($selectedEntityId, [], 1, 5);
}

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0">Dashboard</h1>

    <?php if (!empty($userEntities)): ?>
    <div class="entity-selector">
        <form action="" method="get" class="d-flex align-items-center">
            <label for="entity_id" class="me-2">Podmiot:</label>
            <select name="entity_id" id="entity_id" class="form-select" onchange="this.form.submit()">
                <?php foreach ($userEntities as $entityItem): ?>
                <option value="<?= $entityItem['id'] ?>" <?= $selectedEntityId == $entityItem['id'] ? 'selected' : '' ?>>
                    <?= sanitize($entityItem['name']) ?> (<?= sanitize($entityItem['tax_id']) ?>)
                </option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>
    <?php endif; ?>
</div>

<?php if (empty($userEntities)): ?>
<div class="alert alert-info">
    <h4 class="alert-heading">Witamy w KSeF 2.0 Invoice Manager!</h4>
    <p>Nie masz jeszcze dostepu do zadnych podmiotow. Skontaktuj sie z administratorem.</p>
</div>
<?php elseif ($selectedEntityId): ?>

<!-- Session Status Banner -->
<?php if (!$entity->hasValidKsefToken()): ?>
<div class="alert alert-warning d-flex align-items-center mb-4">
    <i class="fas fa-exclamation-triangle fa-2x me-3"></i>
    <div class="flex-grow-1">
        <strong>Brak aktywnej sesji KSeF</strong> - Zainicjuj sesje aby pobierac i wysylac faktury.
    </div>
    <a href="ksef_session.php?entity_id=<?= $entity->getId() ?>" class="btn btn-warning ms-3">
        <i class="fas fa-plug me-1"></i> Inicjuj sesje
    </a>
</div>
<?php else: ?>
<div class="alert alert-success d-flex align-items-center mb-4">
    <i class="fas fa-check-circle fa-2x me-3"></i>
    <div class="flex-grow-1">
        <strong>Sesja KSeF aktywna</strong> - Wygasa: <?= formatDate($entity->getKsefTokenExpiry(), 'Y-m-d H:i') ?>
    </div>
    <a href="ksef_session.php?entity_id=<?= $entity->getId() ?>" class="btn btn-outline-success ms-3">
        <i class="fas fa-cog me-1"></i> Zarzadzaj
    </a>
</div>
<?php endif; ?>

<div class="row">
    <div class="col-md-6 col-lg-3 mb-4">
        <div class="card border-primary h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="text-muted mb-2">Wszystkie faktury</h6>
                        <h3 class="mb-0"><?= $summaryData['total_invoices'] ?></h3>
                    </div>
                    <i class="fas fa-file-invoice fa-2x text-primary"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-6 col-lg-3 mb-4">
        <div class="card border-success h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="text-muted mb-2">Nowe faktury</h6>
                        <h3 class="mb-0"><?= $summaryData['new_invoices'] ?></h3>
                    </div>
                    <i class="fas fa-file-circle-plus fa-2x text-success"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-6 col-lg-3 mb-4">
        <div class="card border-info h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="text-muted mb-2">Wyeksportowane</h6>
                        <h3 class="mb-0"><?= $summaryData['exported_invoices'] ?></h3>
                    </div>
                    <i class="fas fa-file-export fa-2x text-info"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-6 col-lg-3 mb-4">
        <div class="card border-warning h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="text-muted mb-2">Wyslane do KSeF</h6>
                        <h3 class="mb-0"><?= $summaryData['sent_invoices'] ?></h3>
                    </div>
                    <i class="fas fa-paper-plane fa-2x text-warning"></i>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-6 mb-4">
        <div class="card h-100">
            <div class="card-header">
                <h5 class="mb-0">Informacje o podmiocie</h5>
            </div>
            <div class="card-body">
                <table class="table">
                    <tbody>
                        <tr><th width="35%">Nazwa</th><td><?= sanitize($entity->getName()) ?></td></tr>
                        <tr><th>NIP</th><td><?= sanitize(formatNip($entity->getTaxId())) ?></td></tr>
                        <tr>
                            <th>Srodowisko KSeF</th>
                            <td>
                                <span class="badge bg-<?= $entity->getKsefEnvironment() === 'prod' ? 'danger' : ($entity->getKsefEnvironment() === 'test' ? 'warning' : 'info') ?>">
                                    <?= strtoupper(sanitize($entity->getKsefEnvironment())) ?>
                                </span>
                            </td>
                        </tr>
                        <tr>
                            <th>Certyfikat</th>
                            <td>
                                <?php if ($entity->hasCertificate()): ?>
                                <span class="badge bg-success">Zaladowany</span>
                                <?php else: ?>
                                <span class="badge bg-danger">Brak</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th>Sesja KSeF</th>
                            <td>
                                <?php if ($entity->hasValidKsefToken()): ?>
                                <span class="badge bg-success">Aktywna</span>
                                <small class="ms-2">do <?= formatDate($entity->getKsefTokenExpiry(), 'H:i') ?></small>
                                <?php else: ?>
                                <span class="badge bg-danger">Nieaktywna</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr><th>Ostatnia synchronizacja</th><td><?= sanitize($summaryData['last_sync']) ?></td></tr>
                    </tbody>
                </table>

                <div class="d-flex mt-3 flex-wrap gap-2">
                    <a href="ksef_session.php?entity_id=<?= $entity->getId() ?>" class="btn btn-primary">
                        <i class="fas fa-plug me-1"></i> Sesja KSeF
                    </a>
                    <a href="ksef_fetch_form.php?entity_id=<?= $entity->getId() ?>" class="btn btn-success">
                        <i class="fas fa-cloud-download-alt me-1"></i> Pobierz faktury
                    </a>
                    <a href="invoices.php?entity_id=<?= $entity->getId() ?>" class="btn btn-outline-primary">
                        <i class="fas fa-file-invoice me-1"></i> Faktury
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-6 mb-4">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0">Ostatnie faktury</h5>
                <a href="invoices.php?entity_id=<?= $entity->getId() ?>" class="btn btn-sm btn-outline-primary">Wszystkie</a>
            </div>
            <div class="card-body p-0">
                <?php if (!empty($recentInvoices)): ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th>Numer</th>
                                <th>Data</th>
                                <th>Kontrahent</th>
                                <th>Kwota</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentInvoices as $inv): ?>
                            <tr>
                                <td>
                                    <a href="invoice_details.php?id=<?= $inv['id'] ?>">
                                        <?= sanitize($inv['invoice_number']) ?>
                                    </a>
                                </td>
                                <td><?= formatDate($inv['issue_date']) ?></td>
                                <td>
                                    <small><?= sanitize(truncateText($inv['seller_name'], 20)) ?></small><br>
                                    <small class="text-muted"><?= sanitize(truncateText($inv['buyer_name'], 20)) ?></small>
                                </td>
                                <td><?= formatMoney($inv['total_gross'], $inv['currency']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <div class="p-4 text-center">
                    <p class="text-muted mb-0">Brak faktur.</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-12 mb-4">
        <div class="card">
            <div class="card-header"><h5 class="mb-0">Szybkie akcje</h5></div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-3">
                        <a href="ksef_session.php?entity_id=<?= $entity->getId() ?>" class="btn btn-outline-primary w-100 p-3">
                            <i class="fas fa-plug fa-2x mb-2"></i><br>Sesja KSeF
                        </a>
                    </div>
                    <div class="col-md-3">
                        <a href="ksef_fetch_form.php?entity_id=<?= $entity->getId() ?>" class="btn btn-outline-success w-100 p-3">
                            <i class="fas fa-cloud-download-alt fa-2x mb-2"></i><br>Pobierz z KSeF
                        </a>
                    </div>
                    <div class="col-md-3">
                        <a href="invoice_export.php?entity_id=<?= $entity->getId() ?>" class="btn btn-outline-info w-100 p-3">
                            <i class="fas fa-file-export fa-2x mb-2"></i><br>Eksport do Symfonia FK
                        </a>
                    </div>
                    <div class="col-md-3">
                        <a href="entity_form.php?id=<?= $entity->getId() ?>" class="btn btn-outline-secondary w-100 p-3">
                            <i class="fas fa-cog fa-2x mb-2"></i><br>Ustawienia podmiotu
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
