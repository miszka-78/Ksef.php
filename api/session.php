<?php
/**
 * KSeF 2.0 Session Management API
 * Handles session init, status, and termination
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/User.php';
require_once __DIR__ . '/../classes/Entity.php';
require_once __DIR__ . '/../classes/KsefApi.php';
require_once __DIR__ . '/../includes/auth.php';

requireAuth();
header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? $_POST['action'] ?? '';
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

switch ($action) {
    case 'challenge':
        $result = $ksefApi->requestAuthChallenge();
        echo json_encode($result);
        break;

    case 'init_signed':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'error' => 'Wymagana metoda POST']);
            exit;
        }

        $challenge = $_POST['challenge'] ?? '';
        $timestamp = $_POST['timestamp'] ?? '';
        $certPassword = $_POST['cert_password'] ?? '';

        if (!$challenge || !$timestamp) {
            echo json_encode(['success' => false, 'error' => 'Brak challenge lub timestamp']);
            exit;
        }

        $certPath = $entity->getCertPath();
        if (!$certPath || !file_exists($certPath)) {
            echo json_encode(['success' => false, 'error' => 'Certyfikat nie jest skonfigurowany dla tego podmiotu']);
            exit;
        }

        $result = $ksefApi->initSessionSigned($challenge, $timestamp, $certPath, $certPassword);

        if ($result['success']) {
            // Log session
            $db = Database::getInstance();
            $db->insert('ksef_sessions', [
                'entity_id' => $entityId,
                'user_id' => $_SESSION['user_id'],
                'session_reference' => $result['referenceNumber'],
                'session_token' => $result['sessionToken'],
                'auth_method' => 'certificate',
                'status' => 'active'
            ]);
            logUserActivity('ksef_session_init', $entityId, 'Zainicjowano sesje KSeF (certyfikat)');
        }

        echo json_encode($result);
        break;

    case 'init_token':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'error' => 'Wymagana metoda POST']);
            exit;
        }

        $authToken = $_POST['auth_token'] ?? '';
        $challenge = $_POST['challenge'] ?? '';
        $timestamp = $_POST['timestamp'] ?? '';

        if (!$authToken || !$challenge || !$timestamp) {
            echo json_encode(['success' => false, 'error' => 'Brak wymaganych parametrow']);
            exit;
        }

        $result = $ksefApi->initSessionToken($authToken, $challenge, $timestamp);

        if ($result['success']) {
            $db = Database::getInstance();
            $db->insert('ksef_sessions', [
                'entity_id' => $entityId,
                'user_id' => $_SESSION['user_id'],
                'session_reference' => $result['referenceNumber'],
                'session_token' => $result['sessionToken'],
                'auth_method' => 'token',
                'status' => 'active'
            ]);
            logUserActivity('ksef_session_init', $entityId, 'Zainicjowano sesje KSeF (token)');
        }

        echo json_encode($result);
        break;

    case 'status':
        $result = $ksefApi->getSessionStatus();
        echo json_encode($result);
        break;

    case 'terminate':
        $result = $ksefApi->terminateSession();

        if ($result['success']) {
            // Update session log
            $db = Database::getInstance();
            $ref = $entity->getKsefSessionReference();
            if ($ref) {
                $db->update('ksef_sessions', [
                    'terminated_at' => date('Y-m-d H:i:s'),
                    'status' => 'terminated'
                ], 'session_reference = ? AND entity_id = ?', [$ref, $entityId]);
            }
            logUserActivity('ksef_session_terminate', $entityId, 'Zakonczono sesje KSeF');
        }

        echo json_encode($result);
        break;

    case 'upo':
        $refNumber = $_GET['reference'] ?? null;
        $result = $ksefApi->getUpo($refNumber);
        echo json_encode($result);
        break;

    default:
        echo json_encode(['success' => false, 'error' => 'Nieznana akcja: ' . $action]);
}
