<?php
/**
 * KSeF 2.0 - Fetch Invoices API
 * Synchronizes invoices from KSeF using Query/Invoice endpoints
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/User.php';
require_once __DIR__ . '/../classes/Entity.php';
require_once __DIR__ . '/../classes/Invoice.php';
require_once __DIR__ . '/../classes/KsefApi.php';
require_once __DIR__ . '/../includes/auth.php';

requireAuth();
header('Content-Type: application/json; charset=utf-8');

$entityId = (int) ($_GET['entity_id'] ?? $_POST['entity_id'] ?? 0);

if (!$entityId) {
    echo json_encode(['success' => false, 'error' => 'Brak ID podmiotu']);
    exit;
}

if (!userHasEntityAccess($entityId)) {
    echo json_encode(['success' => false, 'error' => 'Brak dostepu do podmiotu']);
    exit;
}

$entity = new Entity();
if (!$entity->loadById($entityId)) {
    echo json_encode(['success' => false, 'error' => 'Podmiot nie znaleziony']);
    exit;
}

$ksefApi = new KsefApi($entity);

if (!$ksefApi->hasActiveSession()) {
    echo json_encode(['success' => false, 'error' => 'Brak aktywnej sesji KSeF. Zainicjuj sesje w panelu sesji.']);
    exit;
}

$dateFrom = $_GET['date_from'] ?? $_POST['date_from'] ?? date('Y-m-d\TH:i:s', strtotime('-30 days'));
$dateTo = $_GET['date_to'] ?? $_POST['date_to'] ?? date('Y-m-d\TH:i:s');
$subjectType = $_GET['subject_type'] ?? $_POST['subject_type'] ?? 'subject2';

$params = [
    'dateFrom' => $dateFrom,
    'dateTo' => $dateTo,
    'subjectType' => $subjectType
];

if (isset($_GET['nip']) && !empty($_GET['nip'])) {
    $params['nip'] = $_GET['nip'];
}

$result = $ksefApi->queryInvoicesSync($params);

if (!$result['success']) {
    echo json_encode($result);
    exit;
}

$invoices = $result['invoices'] ?? [];
$imported = 0;
$skipped = 0;
$errors = [];

$invoiceModel = new Invoice();

foreach ($invoices as $invoiceHeader) {
    $ksefRef = $invoiceHeader['ksefReferenceNumber'] ?? null;

    if (!$ksefRef) {
        $skipped++;
        continue;
    }

    if ($invoiceModel->loadByKsefReference($ksefRef)) {
        $skipped++;
        continue;
    }

    $xmlResult = $ksefApi->getInvoice($ksefRef);
    if (!$xmlResult['success']) {
        $errors[] = 'Nie udalo sie pobrac faktury ' . $ksefRef . ': ' . ($xmlResult['error'] ?? '');
        continue;
    }

    $parseResult = $ksefApi->parseInvoiceXml($xmlResult['xml']);
    if (!$parseResult['success']) {
        $errors[] = 'Blad parsowania faktury ' . $ksefRef . ': ' . ($parseResult['error'] ?? '');
        continue;
    }

    $invoiceData = $parseResult['invoice'];
    $invoiceData['ksefReferenceNumber'] = $ksefRef;
    $invoiceData['entityId'] = $entityId;

    $newId = $invoiceModel->createFromKsef($invoiceData);
    if ($newId) {
        $imported++;
    } else {
        $errors[] = 'Nie udalo sie zapisac faktury ' . $ksefRef;
    }
}

logUserActivity('sync_invoices', $entityId, "Synchronizacja KSeF: $imported zaimportowanych, $skipped pominieto");

echo json_encode([
    'success' => true,
    'total' => count($invoices),
    'imported' => $imported,
    'skipped' => $skipped,
    'errors' => $errors,
    'message' => "Zaimportowano $imported faktur, $skipped pominieto (juz istnialy)"
]);
