<?php
/**
 * KSeF 2.0 - Send Invoice API
 * Sends invoice XML to KSeF and checks send status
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

$action = $_GET['action'] ?? $_POST['action'] ?? 'send';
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
    echo json_encode(['success' => false, 'error' => 'Brak aktywnej sesji KSeF. Najpierw zainicjuj sesje.']);
    exit;
}

switch ($action) {
    case 'send':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'error' => 'Wymagana metoda POST']);
            exit;
        }

        $invoiceXml = $_POST['invoice_xml'] ?? '';
        $invoiceId = (int) ($_POST['invoice_id'] ?? 0);

        if (empty($invoiceXml)) {
            echo json_encode(['success' => false, 'error' => 'Brak XML faktury']);
            exit;
        }

        // Send invoice
        $result = $ksefApi->sendInvoice($invoiceXml);

        if ($result['success'] && $invoiceId) {
            $invoice = new Invoice();
            if ($invoice->loadById($invoiceId)) {
                $invoice->updateSendStatus('sent', $result['elementReferenceNumber']);
            }
            logUserActivity('ksef_send_invoice', $entityId, 'Wyslano fakture do KSeF (ref: ' . $result['elementReferenceNumber'] . ')');
        }

        echo json_encode($result);
        break;

    case 'check_status':
        $elementRef = $_GET['element_reference'] ?? '';
        $invoiceId = (int) ($_GET['invoice_id'] ?? 0);

        if (empty($elementRef)) {
            echo json_encode(['success' => false, 'error' => 'Brak numeru referencyjnego elementu']);
            exit;
        }

        $result = $ksefApi->getInvoiceSendStatus($elementRef);

        // Update invoice if KSeF reference number received
        if ($result['success'] && $invoiceId && isset($result['ksefReferenceNumber'])) {
            $invoice = new Invoice();
            if ($invoice->loadById($invoiceId)) {
                $invoice->updateSendStatus(
                    'accepted',
                    $elementRef,
                    $result['ksefReferenceNumber'],
                    $result['acquisitionTimestamp'] ?? null
                );
            }
        }

        echo json_encode($result);
        break;

    case 'build_xml':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'error' => 'Wymagana metoda POST']);
            exit;
        }

        $invoiceData = json_decode($_POST['invoice_data'] ?? '{}', true);

        if (empty($invoiceData)) {
            echo json_encode(['success' => false, 'error' => 'Brak danych faktury']);
            exit;
        }

        $xml = $ksefApi->buildInvoiceXml($invoiceData);

        echo json_encode([
            'success' => true,
            'xml' => $xml
        ]);
        break;

    default:
        echo json_encode(['success' => false, 'error' => 'Nieznana akcja']);
}
