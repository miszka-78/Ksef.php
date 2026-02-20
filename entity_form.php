<?php
/**
 * Entity creation and editing form - KSeF 2.0
 * Supports certificate-based and token-based authentication
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Entity.php';
require_once __DIR__ . '/classes/KsefApi.php';
require_once __DIR__ . '/includes/auth.php';

requireRole([ROLE_ADMIN, ROLE_MANAGER]);

$pageTitle = 'Formularz podmiotu';

$entity = new Entity();
$user = new User();
$user->loadById($_SESSION['user_id']);

$isEditing = false;
$entityId = null;

if (isset($_GET['id']) && !empty($_GET['id'])) {
    $entityId = (int)$_GET['id'];
    $isEditing = $entity->loadById($entityId);

    if ($isEditing && !$user->isAdmin() && !$user->hasEntityAccess($entityId, 'edit')) {
        setFlashMessage('error', 'Nie masz uprawnien do edycji tego podmiotu');
        redirect('entities.php');
    }

    $pageTitle = 'Edycja podmiotu';
} else {
    requireRole(ROLE_ADMIN);
    $pageTitle = 'Nowy podmiot';
}

$errors = [];
$successMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!checkCsrfToken($token)) {
        $errors[] = 'Nieprawidlowy token bezpieczenstwa. Sprobuj ponownie.';
    } else {
        $entityData = [
            'name' => $_POST['name'] ?? '',
            'tax_id' => $_POST['tax_id'] ?? '',
            'ksef_identifier' => $_POST['ksef_identifier'] ?? null,
            'ksef_environment' => $_POST['ksef_environment'] ?? 'prod',
            'auth_method' => $_POST['auth_method'] ?? 'certificate',
            'is_active' => isset($_POST['is_active']) ? true : false
        ];

        if (empty($entityData['name'])) {
            $errors[] = 'Nazwa podmiotu jest wymagana';
        }

        if (empty($entityData['tax_id'])) {
            $errors[] = 'NIP jest wymagany';
        } elseif (!preg_match('/^\d{10}$/', preg_replace('/[^0-9]/', '', $entityData['tax_id']))) {
            $errors[] = 'NIP musi byc prawidlowym 10-cyfrowym numerem';
        }

        // Handle certificate upload
        $certUploaded = false;
        if (isset($_FILES['certificate']) && $_FILES['certificate']['error'] === UPLOAD_ERR_OK) {
            $certFile = $_FILES['certificate'];
            $allowedExtensions = ['pfx', 'p12', 'pem', 'crt', 'cer'];
            $ext = strtolower(pathinfo($certFile['name'], PATHINFO_EXTENSION));

            if (!in_array($ext, $allowedExtensions)) {
                $errors[] = 'Nieobslugiwany format certyfikatu. Dozwolone: ' . implode(', ', $allowedExtensions);
            } else {
                $certUploaded = true;
            }
        }

        if (empty($errors)) {
            if ($isEditing) {
                if ($entity->update($entityData)) {
                    // Handle certificate upload for existing entity
                    if ($certUploaded) {
                        handleCertificateUpload($entity, $_FILES['certificate'], $_POST['cert_password'] ?? '');
                    }

                    setFlashMessage('success', 'Podmiot zaktualizowany pomyslnie');
                    logUserActivity('update_entity', $entity->getId(), 'Zaktualizowano podmiot: ' . $entity->getName());
                    redirect('entities.php');
                } else {
                    $errors[] = 'Nie udalo sie zaktualizowac podmiotu';
                }
            } else {
                $newEntityId = $entity->create($entityData);

                if ($newEntityId) {
                    $entity->loadById($newEntityId);

                    // Handle certificate upload for new entity
                    if ($certUploaded) {
                        handleCertificateUpload($entity, $_FILES['certificate'], $_POST['cert_password'] ?? '');
                    }

                    logUserActivity('create_entity', $newEntityId, 'Utworzono nowy podmiot: ' . $entity->getName());
                    setFlashMessage('success', 'Podmiot utworzony pomyslnie');
                    redirect('entities.php');
                } else {
                    $errors[] = 'Nie udalo sie utworzyc podmiotu';
                }
            }
        }
    }
}

/**
 * Handle certificate file upload
 */
function handleCertificateUpload($entity, $file, $password = '') {
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $certFilename = 'entity_' . $entity->getId() . '_' . time() . '.' . $ext;
    $certPath = CERT_DIR . $certFilename;

    if (move_uploaded_file($file['tmp_name'], $certPath)) {
        // Calculate fingerprint
        $fingerprint = null;
        $certContent = file_get_contents($certPath);

        if (in_array($ext, ['pfx', 'p12'])) {
            $certs = [];
            if (openssl_pkcs12_read($certContent, $certs, $password)) {
                $certInfo = openssl_x509_parse($certs['cert']);
                $fingerprint = openssl_x509_fingerprint($certs['cert'], 'sha256');
            }
        } else {
            $cert = openssl_x509_read($certContent);
            if ($cert) {
                $fingerprint = openssl_x509_fingerprint($cert, 'sha256');
            }
        }

        // Remove old certificate if exists
        $oldCertPath = $entity->getCertPath();
        if ($oldCertPath && file_exists($oldCertPath) && $oldCertPath !== $certPath) {
            unlink($oldCertPath);
        }

        $entity->updateCertificate($certPath, $fingerprint);
        return true;
    }

    return false;
}

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1><?= $isEditing ? 'Edycja podmiotu' : 'Nowy podmiot' ?></h1>

    <a href="entities.php" class="btn btn-outline-secondary">
        <i class="fas fa-arrow-left me-1"></i> Powrot do podmiotow
    </a>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger">
    <ul class="mb-0">
        <?php foreach ($errors as $error): ?>
        <li><?= sanitize($error) ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php if (!empty($successMessage)): ?>
<div class="alert alert-success"><?= sanitize($successMessage) ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-header">
        <h5 class="mb-0">Dane podmiotu</h5>
    </div>
    <div class="card-body">
        <form method="post" action="" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">

            <div class="row mb-3">
                <div class="col-md-6">
                    <label for="name" class="form-label">Nazwa podmiotu <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="name" name="name" value="<?= sanitize($isEditing ? $entity->getName() : ($_POST['name'] ?? '')) ?>" required>
                    <div class="form-text">Pelna nazwa firmy lub organizacji</div>
                </div>

                <div class="col-md-6">
                    <label for="tax_id" class="form-label">NIP <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="tax_id" name="tax_id" value="<?= sanitize($isEditing ? $entity->getTaxId() : ($_POST['tax_id'] ?? '')) ?>" required <?= $isEditing ? 'readonly' : '' ?>>
                    <div class="form-text">10-cyfrowy numer NIP bez kresek</div>
                </div>
            </div>

            <div class="row mb-3">
                <div class="col-md-6">
                    <label for="ksef_identifier" class="form-label">Identyfikator KSeF</label>
                    <input type="text" class="form-control" id="ksef_identifier" name="ksef_identifier" value="<?= sanitize($isEditing ? $entity->getKsefIdentifier() : ($_POST['ksef_identifier'] ?? '')) ?>">
                    <div class="form-text">Opcjonalny identyfikator do API KSeF</div>
                </div>

                <div class="col-md-6">
                    <label for="ksef_environment" class="form-label">Srodowisko KSeF <span class="text-danger">*</span></label>
                    <select class="form-select" id="ksef_environment" name="ksef_environment" required>
                        <option value="prod" <?= ($isEditing && $entity->getKsefEnvironment() === 'prod') || (!$isEditing && ($_POST['ksef_environment'] ?? 'prod') === 'prod') ? 'selected' : '' ?>>Produkcja</option>
                        <option value="test" <?= ($isEditing && $entity->getKsefEnvironment() === 'test') || (!$isEditing && ($_POST['ksef_environment'] ?? '') === 'test') ? 'selected' : '' ?>>Test</option>
                        <option value="demo" <?= ($isEditing && $entity->getKsefEnvironment() === 'demo') || (!$isEditing && ($_POST['ksef_environment'] ?? '') === 'demo') ? 'selected' : '' ?>>Demo</option>
                    </select>
                    <div class="form-text">Wybierz srodowisko KSeF 2.0</div>
                </div>
            </div>

            <hr>
            <h5 class="mb-3">Uwierzytelnianie KSeF 2.0</h5>

            <div class="row mb-3">
                <div class="col-md-6">
                    <label for="auth_method" class="form-label">Metoda uwierzytelniania <span class="text-danger">*</span></label>
                    <select class="form-select" id="auth_method" name="auth_method" required>
                        <option value="certificate" <?= ($isEditing && $entity->getAuthMethod() === 'certificate') || !$isEditing ? 'selected' : '' ?>>Certyfikat kwalifikowany (podpis elektroniczny)</option>
                        <option value="token" <?= ($isEditing && $entity->getAuthMethod() === 'token') ? 'selected' : '' ?>>Token autoryzacyjny</option>
                    </select>
                    <div class="form-text">W wersji produkcyjnej wymagany jest certyfikat kwalifikowany</div>
                </div>

                <div class="col-md-6">
                    <div class="form-check mt-4">
                        <input class="form-check-input" type="checkbox" id="is_active" name="is_active" <?= $isEditing ? ($entity->isActive() ? 'checked' : '') : 'checked' ?>>
                        <label class="form-check-label" for="is_active">Podmiot aktywny</label>
                    </div>
                </div>
            </div>

            <!-- Certificate upload section -->
            <div id="cert-section">
                <div class="row mb-3">
                    <div class="col-md-6">
                        <label for="certificate" class="form-label">Certyfikat (PFX/P12/PEM)</label>
                        <input type="file" class="form-control" id="certificate" name="certificate" accept=".pfx,.p12,.pem,.crt,.cer">
                        <div class="form-text">
                            <?php if ($isEditing && $entity->hasCertificate()): ?>
                            <span class="text-success"><i class="fas fa-check-circle"></i> Certyfikat zaladowany</span>
                            <?php if ($entity->getCertFingerprint()): ?>
                            <br><small>SHA256: <?= sanitize(substr($entity->getCertFingerprint(), 0, 32)) ?>...</small>
                            <?php endif; ?>
                            <br>Przeslij nowy certyfikat aby zastapic obecny.
                            <?php else: ?>
                            Przeslij certyfikat kwalifikowany do uwierzytelniania w KSeF 2.0
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <label for="cert_password" class="form-label">Haslo certyfikatu</label>
                        <input type="password" class="form-control" id="cert_password" name="cert_password">
                        <div class="form-text">Haslo do pliku certyfikatu PFX/P12</div>
                    </div>
                </div>
            </div>

            <?php if ($isEditing): ?>
            <div class="row mb-3">
                <div class="col-12">
                    <div class="alert alert-info mb-0">
                        <h6 class="mb-1"><i class="fas fa-info-circle me-1"></i> Status sesji KSeF</h6>
                        <?php if ($entity->hasValidKsefToken()): ?>
                        <span class="badge bg-success">Aktywna sesja</span>
                        <small class="ms-2">Wygasa: <?= formatDate($entity->getKsefTokenExpiry(), 'Y-m-d H:i') ?></small>
                        <?php if ($entity->getKsefSessionReference()): ?>
                        <br><small>Ref: <?= sanitize($entity->getKsefSessionReference()) ?></small>
                        <?php endif; ?>
                        <?php else: ?>
                        <span class="badge bg-secondary">Brak aktywnej sesji</span>
                        <a href="ksef_session.php?entity_id=<?= $entity->getId() ?>" class="btn btn-sm btn-primary ms-2">
                            <i class="fas fa-plug me-1"></i> Inicjuj sesje KSeF
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <hr>

            <div class="d-flex justify-content-between">
                <a href="entities.php" class="btn btn-outline-secondary">Anuluj</a>
                <button type="submit" class="btn btn-primary">
                    <?= $isEditing ? 'Zaktualizuj podmiot' : 'Utworz podmiot' ?>
                </button>
            </div>
        </form>
    </div>
</div>

<?php if ($isEditing): ?>
<div class="mt-4">
    <h4>Dostep uzytkownikow</h4>
    <div class="card">
        <div class="card-body">
            <h5>Uzytkownicy z dostepem do tego podmiotu</h5>

            <?php
            $entityUsers = $entity->getEntityUsers();
            if (empty($entityUsers)):
            ?>
            <p class="text-muted">Zaden uzytkownik nie ma jeszcze dostepu do tego podmiotu.</p>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-bordered table-hover">
                    <thead class="bg-light">
                        <tr>
                            <th>Login</th>
                            <th>Imie i nazwisko</th>
                            <th>Rola</th>
                            <th>Uprawnienia</th>
                            <?php if ($user->isAdmin()): ?>
                            <th>Akcje</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($entityUsers as $entityUser): ?>
                        <tr>
                            <td><?= sanitize($entityUser['username']) ?></td>
                            <td><?= sanitize($entityUser['full_name']) ?></td>
                            <td><?= sanitize(ucfirst($entityUser['role'])) ?></td>
                            <td>
                                <?php if ($entityUser['can_view']): ?>
                                <span class="badge bg-success me-1">Podglad</span>
                                <?php endif; ?>
                                <?php if ($entityUser['can_download']): ?>
                                <span class="badge bg-info me-1">Pobieranie</span>
                                <?php endif; ?>
                                <?php if ($entityUser['can_export']): ?>
                                <span class="badge bg-primary me-1">Eksport</span>
                                <?php endif; ?>
                            </td>
                            <?php if ($user->isAdmin()): ?>
                            <td>
                                <a href="user_form.php?id=<?= $entityUser['id'] ?>" class="btn btn-sm btn-outline-secondary">
                                    <i class="fas fa-edit"></i>
                                </a>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <?php if ($user->isAdmin()): ?>
            <div class="mt-3">
                <a href="user_form.php?entity_id=<?= $entity->getId() ?>" class="btn btn-outline-primary">
                    <i class="fas fa-user-plus me-1"></i> Dodaj dostep uzytkownika
                </a>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
