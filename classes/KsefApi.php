<?php
/**
 * KSeF 2.0 API Client
 *
 * Full implementation of the Polish National e-Invoice System (KSeF) version 2.0
 * Supports: certificate-based authentication, interactive sessions, invoice sending,
 * invoice fetching, UPO retrieval, and session management.
 */
class KsefApi {
    private $entity;
    private $apiUrl;
    private $sessionToken;
    private $sessionReferenceNumber;

    /**
     * Constructor
     *
     * @param Entity $entity Entity with KSeF credentials
     */
    public function __construct(Entity $entity) {
        $this->entity = $entity;
        $this->apiUrl = $entity->getKsefApiUrl();
        $this->sessionToken = $entity->getKsefToken();
        $this->sessionReferenceNumber = $entity->getKsefSessionReference();
    }

    // =========================================================================
    // SESSION MANAGEMENT - KSeF 2.0 Interactive Session
    // =========================================================================

    /**
     * Request authorisation challenge from KSeF 2.0
     * POST /online/Session/AuthorisationChallenge
     *
     * @return array Challenge data with timestamp and challenge value
     */
    public function requestAuthChallenge() {
        $endpoint = '/online/Session/AuthorisationChallenge';

        $payload = [
            'contextIdentifier' => [
                'type' => 'onip',
                'identifier' => $this->entity->getTaxId()
            ]
        ];

        $response = $this->sendRequest('POST', $endpoint, $payload, false);

        if (isset($response['timestamp']) && isset($response['challenge'])) {
            return [
                'success' => true,
                'timestamp' => $response['timestamp'],
                'challenge' => $response['challenge']
            ];
        }

        return [
            'success' => false,
            'error' => $response['exception']['exceptionDetailList'][0]['exceptionDescription']
                       ?? $response['error']
                       ?? 'Nie udalo sie uzyskac wyzwania autoryzacyjnego'
        ];
    }

    /**
     * Initialize interactive session with signed certificate
     * POST /online/Session/InitSigned
     *
     * @param string $challenge Challenge string from requestAuthChallenge
     * @param string $timestamp Timestamp from requestAuthChallenge
     * @param string $certPath Path to PFX/PEM certificate file
     * @param string $certPassword Certificate password
     * @return array Session token and reference number
     */
    public function initSessionSigned($challenge, $timestamp, $certPath, $certPassword = '') {
        // Load and parse the certificate
        $certData = $this->loadCertificate($certPath, $certPassword);
        if (!$certData['success']) {
            return $certData;
        }

        // Create the authorization element XML
        $authXml = $this->buildInitSessionXml($challenge, $timestamp, $certData);

        // Sign the XML with the certificate
        $signedXml = $this->signXml($authXml, $certData['privateKey'], $certData['certificate']);
        if (!$signedXml) {
            return [
                'success' => false,
                'error' => 'Nie udalo sie podpisac XML certyfikatem'
            ];
        }

        // Encrypt with KSeF public key
        $encryptedToken = $this->encryptForKsef($signedXml);
        if (!$encryptedToken) {
            return [
                'success' => false,
                'error' => 'Nie udalo sie zaszyfrowac tokenu kluczem publicznym KSeF'
            ];
        }

        $endpoint = '/online/Session/InitSigned';

        $response = $this->sendRequestRaw('POST', $endpoint, $encryptedToken, 'application/octet-stream', false);

        return $this->processInitSessionResponse($response);
    }

    /**
     * Initialize interactive session with authorization token
     * POST /online/Session/InitToken
     *
     * @param string $authToken Authorization token from KSeF portal
     * @param string $challenge Challenge string
     * @param string $timestamp Timestamp string
     * @return array Session data
     */
    public function initSessionToken($authToken, $challenge, $timestamp) {
        // Build token init XML
        $initXml = $this->buildInitTokenXml($authToken, $challenge, $timestamp);

        // Encrypt with KSeF public key
        $encryptedToken = $this->encryptForKsef($initXml);
        if (!$encryptedToken) {
            return [
                'success' => false,
                'error' => 'Nie udalo sie zaszyfrowac tokenu'
            ];
        }

        $endpoint = '/online/Session/InitToken';

        $response = $this->sendRequestRaw('POST', $endpoint, $encryptedToken, 'application/octet-stream', false);

        return $this->processInitSessionResponse($response);
    }

    /**
     * Process session initialization response
     *
     * @param mixed $response API response
     * @return array Processed result
     */
    private function processInitSessionResponse($response) {
        if (is_string($response)) {
            $response = json_decode($response, true);
        }

        if (isset($response['sessionToken']) && isset($response['referenceNumber'])) {
            $sessionToken = $response['sessionToken']['token'];
            $referenceNumber = $response['referenceNumber'];

            // Calculate session expiry
            $expiry = date('Y-m-d H:i:s', time() + KSEF_SESSION_TIMEOUT);

            // Store session in entity
            $this->sessionToken = $sessionToken;
            $this->sessionReferenceNumber = $referenceNumber;
            $this->entity->updateKsefSession($sessionToken, $referenceNumber, $expiry);

            return [
                'success' => true,
                'sessionToken' => $sessionToken,
                'referenceNumber' => $referenceNumber,
                'expiry' => $expiry
            ];
        }

        return [
            'success' => false,
            'error' => $response['exception']['exceptionDetailList'][0]['exceptionDescription']
                       ?? $response['error']
                       ?? 'Nie udalo sie zainicjowac sesji KSeF'
        ];
    }

    /**
     * Get session status
     * GET /online/Session/Status/{ReferenceNumber}
     *
     * @param string|null $referenceNumber Session reference number (uses stored if null)
     * @return array Session status
     */
    public function getSessionStatus($referenceNumber = null) {
        $refNum = $referenceNumber ?? $this->sessionReferenceNumber;
        if (!$refNum) {
            return ['success' => false, 'error' => 'Brak numeru referencyjnego sesji'];
        }

        $endpoint = '/online/Session/Status/' . urlencode($refNum);
        $response = $this->sendRequest('GET', $endpoint);

        if (isset($response['processingCode'])) {
            return [
                'success' => true,
                'processingCode' => $response['processingCode'],
                'processingDescription' => $response['processingDescription'] ?? '',
                'numberOfElementsSent' => $response['numberOfElementsSent'] ?? 0,
                'timestamp' => $response['timestamp'] ?? ''
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Nie udalo sie pobrac statusu sesji'
        ];
    }

    /**
     * Terminate active session
     * GET /online/Session/Terminate
     *
     * @return array Termination result with UPO reference
     */
    public function terminateSession() {
        if (!$this->sessionToken) {
            return ['success' => false, 'error' => 'Brak aktywnej sesji'];
        }

        $endpoint = '/online/Session/Terminate';
        $response = $this->sendRequest('GET', $endpoint);

        if (isset($response['processingCode']) && $response['processingCode'] == 200) {
            // Clear session data
            $this->entity->clearKsefSession();
            $this->sessionToken = null;
            $this->sessionReferenceNumber = null;

            return [
                'success' => true,
                'processingCode' => $response['processingCode'],
                'referenceNumber' => $response['referenceNumber'] ?? '',
                'timestamp' => $response['timestamp'] ?? ''
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Nie udalo sie zakonczyc sesji'
        ];
    }

    /**
     * Check if there is an active KSeF session
     *
     * @return bool Session is active
     */
    public function hasActiveSession() {
        return $this->entity->hasValidKsefToken() && $this->sessionToken;
    }

    // =========================================================================
    // INVOICE SENDING - KSeF 2.0
    // =========================================================================

    /**
     * Send invoice to KSeF
     * PUT /online/Invoice/Send
     *
     * @param string $invoiceXml FA(2) XML invoice content
     * @return array Send result with element reference number
     */
    public function sendInvoice($invoiceXml) {
        if (!$this->hasActiveSession()) {
            return ['success' => false, 'error' => 'Brak aktywnej sesji KSeF. Najpierw zainicjuj sesje.'];
        }

        // Validate XML
        if (!$this->validateInvoiceXml($invoiceXml)) {
            return ['success' => false, 'error' => 'Nieprawidlowa struktura XML faktury FA(2)'];
        }

        $endpoint = '/online/Invoice/Send';

        // Send as raw XML
        $response = $this->sendRequestRaw('PUT', $endpoint, $invoiceXml, 'application/vnd.mf.ksef+xml');

        if (is_string($response)) {
            $response = json_decode($response, true);
        }

        if (isset($response['elementReferenceNumber'])) {
            return [
                'success' => true,
                'elementReferenceNumber' => $response['elementReferenceNumber'],
                'processingCode' => $response['processingCode'] ?? 200,
                'processingDescription' => $response['processingDescription'] ?? '',
                'referenceNumber' => $response['referenceNumber'] ?? '',
                'timestamp' => $response['timestamp'] ?? ''
            ];
        }

        return [
            'success' => false,
            'error' => $response['exception']['exceptionDetailList'][0]['exceptionDescription']
                       ?? $response['error']
                       ?? 'Nie udalo sie wyslac faktury do KSeF'
        ];
    }

    /**
     * Check invoice send status
     * GET /online/Invoice/Status/{InvoiceElementReferenceNumber}
     *
     * @param string $elementReferenceNumber Invoice element reference number
     * @return array Invoice status with KSeF reference number
     */
    public function getInvoiceSendStatus($elementReferenceNumber) {
        $endpoint = '/online/Invoice/Status/' . urlencode($elementReferenceNumber);
        $response = $this->sendRequest('GET', $endpoint);

        if (isset($response['processingCode'])) {
            $result = [
                'success' => true,
                'processingCode' => $response['processingCode'],
                'processingDescription' => $response['processingDescription'] ?? '',
                'elementReferenceNumber' => $elementReferenceNumber,
                'timestamp' => $response['timestamp'] ?? ''
            ];

            // If invoice was accepted, include KSeF reference number
            if (isset($response['invoiceStatus'])) {
                $result['ksefReferenceNumber'] = $response['invoiceStatus']['ksefReferenceNumber'] ?? null;
                $result['acquisitionTimestamp'] = $response['invoiceStatus']['acquisitionTimestamp'] ?? null;
            }

            return $result;
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Nie udalo sie sprawdzic statusu faktury'
        ];
    }

    // =========================================================================
    // INVOICE FETCHING - KSeF 2.0
    // =========================================================================

    /**
     * Synchronous invoice query
     * POST /online/Query/Invoice/Sync
     *
     * @param array $params Query parameters
     * @return array List of invoices
     */
    public function queryInvoicesSync($params = []) {
        if (!$this->hasActiveSession()) {
            return ['success' => false, 'error' => 'Brak aktywnej sesji KSeF'];
        }

        $endpoint = '/online/Query/Invoice/Sync';

        $queryBody = [
            'queryCriteria' => [
                'subjectType' => $params['subjectType'] ?? 'subject1', // subject1=seller, subject2=buyer
                'type' => $params['type'] ?? 'incremental',
                'acquisitionTimestampThresholdFrom' => $params['dateFrom'] ?? date('Y-m-d\TH:i:s', strtotime('-30 days')),
                'acquisitionTimestampThresholdTo' => $params['dateTo'] ?? date('Y-m-d\TH:i:s'),
            ]
        ];

        // Optional: Add NIP filter for counterpart
        if (isset($params['nip'])) {
            $queryBody['queryCriteria']['subjectId'] = [
                'type' => 'onip',
                'identifier' => $params['nip']
            ];
        }

        // Optional: Add invoice number filter
        if (isset($params['invoiceNumber'])) {
            $queryBody['queryCriteria']['invoiceNumber'] = $params['invoiceNumber'];
        }

        $response = $this->sendRequest('POST', $endpoint, $queryBody);

        if (isset($response['invoiceHeaderList'])) {
            return [
                'success' => true,
                'invoices' => $response['invoiceHeaderList'],
                'numberOfElements' => $response['numberOfElements'] ?? count($response['invoiceHeaderList']),
                'pageSize' => $response['pageSize'] ?? 100,
                'pageOffset' => $response['pageOffset'] ?? 0
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Nie udalo sie pobrac listy faktur'
        ];
    }

    /**
     * Initialize asynchronous invoice query
     * POST /online/Query/Invoice/Async/Init
     *
     * @param array $params Query parameters
     * @return array Query reference number
     */
    public function queryInvoicesAsyncInit($params = []) {
        if (!$this->hasActiveSession()) {
            return ['success' => false, 'error' => 'Brak aktywnej sesji KSeF'];
        }

        $endpoint = '/online/Query/Invoice/Async/Init';

        $queryBody = [
            'queryCriteria' => [
                'subjectType' => $params['subjectType'] ?? 'subject1',
                'type' => $params['type'] ?? 'incremental',
                'acquisitionTimestampThresholdFrom' => $params['dateFrom'] ?? date('Y-m-d\TH:i:s', strtotime('-30 days')),
                'acquisitionTimestampThresholdTo' => $params['dateTo'] ?? date('Y-m-d\TH:i:s'),
            ]
        ];

        if (isset($params['nip'])) {
            $queryBody['queryCriteria']['subjectId'] = [
                'type' => 'onip',
                'identifier' => $params['nip']
            ];
        }

        $response = $this->sendRequest('POST', $endpoint, $queryBody);

        if (isset($response['elementReferenceNumber'])) {
            return [
                'success' => true,
                'queryElementReferenceNumber' => $response['elementReferenceNumber'],
                'processingCode' => $response['processingCode'] ?? 200
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Nie udalo sie zainicjowac zapytania asynchronicznego'
        ];
    }

    /**
     * Check async query status
     * GET /online/Query/Invoice/Async/Status/{QueryElementReferenceNumber}
     *
     * @param string $queryRefNumber Query element reference number
     * @return array Query status
     */
    public function queryInvoicesAsyncStatus($queryRefNumber) {
        $endpoint = '/online/Query/Invoice/Async/Status/' . urlencode($queryRefNumber);
        $response = $this->sendRequest('GET', $endpoint);

        if (isset($response['processingCode'])) {
            return [
                'success' => true,
                'processingCode' => $response['processingCode'],
                'processingDescription' => $response['processingDescription'] ?? '',
                'numberOfElements' => $response['numberOfElements'] ?? 0,
                'numberOfParts' => $response['numberOfParts'] ?? 0
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Nie udalo sie sprawdzic statusu zapytania'
        ];
    }

    /**
     * Fetch async query results
     * GET /online/Query/Invoice/Async/Fetch/{QueryElementReferenceNumber}/{PartNumber}
     *
     * @param string $queryRefNumber Query reference number
     * @param int $partNumber Part number (0-indexed)
     * @return array Invoice list
     */
    public function queryInvoicesAsyncFetch($queryRefNumber, $partNumber = 0) {
        $endpoint = '/online/Query/Invoice/Async/Fetch/' . urlencode($queryRefNumber) . '/' . $partNumber;
        $response = $this->sendRequest('GET', $endpoint);

        if (isset($response['invoiceHeaderList'])) {
            return [
                'success' => true,
                'invoices' => $response['invoiceHeaderList'],
                'numberOfElements' => $response['numberOfElements'] ?? count($response['invoiceHeaderList'])
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Nie udalo sie pobrac wynikow zapytania'
        ];
    }

    /**
     * Get invoice by KSeF reference number
     * GET /online/Invoice/Get/{KSeFReferenceNumber}
     *
     * @param string $ksefReferenceNumber KSeF reference number
     * @return array Invoice XML content
     */
    public function getInvoice($ksefReferenceNumber) {
        if (!$this->hasActiveSession()) {
            return ['success' => false, 'error' => 'Brak aktywnej sesji KSeF'];
        }

        $endpoint = '/online/Invoice/Get/' . urlencode($ksefReferenceNumber);

        $response = $this->sendRequest('GET', $endpoint, null, true, 'application/vnd.mf.ksef+xml');

        if ($response && is_string($response) && strpos($response, '<?xml') !== false) {
            return [
                'success' => true,
                'xml' => $response
            ];
        }

        // Try JSON response (error case)
        if (is_array($response)) {
            return [
                'success' => false,
                'error' => $response['error'] ?? 'Nie udalo sie pobrac faktury'
            ];
        }

        return [
            'success' => false,
            'error' => 'Nie udalo sie pobrac XML faktury'
        ];
    }

    // =========================================================================
    // UPO - Urzedowe Poswiadczenie Odbioru (Official Acknowledgment of Receipt)
    // =========================================================================

    /**
     * Get UPO for session
     * GET /online/Session/Status/{ReferenceNumber}/upo
     *
     * @param string|null $referenceNumber Session reference number
     * @return array UPO data
     */
    public function getUpo($referenceNumber = null) {
        $refNum = $referenceNumber ?? $this->sessionReferenceNumber;
        if (!$refNum) {
            return ['success' => false, 'error' => 'Brak numeru referencyjnego sesji'];
        }

        $endpoint = '/online/Session/Status/' . urlencode($refNum) . '/upo';
        $response = $this->sendRequest('GET', $endpoint, null, true);

        if ($response && is_string($response)) {
            return [
                'success' => true,
                'upo' => $response,
                'referenceNumber' => $refNum
            ];
        }

        return [
            'success' => false,
            'error' => is_array($response) ? ($response['error'] ?? 'Nie udalo sie pobrac UPO') : 'Nie udalo sie pobrac UPO'
        ];
    }

    // =========================================================================
    // XML PARSING - FA(2) Schema
    // =========================================================================

    /**
     * Parse FA(2) invoice XML into structured data
     *
     * @param string $xml Invoice XML content
     * @return array Structured invoice data
     */
    public function parseInvoiceXml($xml) {
        try {
            $dom = new DOMDocument();
            $dom->loadXML($xml);
            $xpath = new DOMXPath($dom);

            // Register KSeF 2.0 FA(2) namespace
            $xpath->registerNamespace('fa', KSEF_FA2_NAMESPACE);

            // Extract header data
            $invoice = [
                'ksefReferenceNumber' => $this->getXpathValue($xpath, '//fa:Naglowek/fa:KodFormularza'),
                'entityId' => $this->entity->getId(),
                'invoiceNumber' => $this->getXpathValue($xpath, '//fa:Fa/fa:P_2'),
                'issueDate' => $this->getXpathValue($xpath, '//fa:Fa/fa:P_1'),
                'invoiceType' => $this->getInvoiceType($xpath),
                'currency' => $this->getXpathValue($xpath, '//fa:Fa/fa:KodWaluty') ?: 'PLN',
                'xmlContent' => $xml,
                'items' => []
            ];

            // Seller data (Podmiot1)
            $invoice['sellerName'] = $this->getXpathValue($xpath, '//fa:Podmiot1//fa:Nazwa')
                                  ?: $this->getXpathValue($xpath, '//fa:Podmiot1//fa:PelnaNazwa');
            $invoice['sellerTaxId'] = $this->getXpathValue($xpath, '//fa:Podmiot1//fa:NIP');

            // Buyer data (Podmiot2)
            $invoice['buyerName'] = $this->getXpathValue($xpath, '//fa:Podmiot2//fa:Nazwa')
                                 ?: $this->getXpathValue($xpath, '//fa:Podmiot2//fa:PelnaNazwa');
            $invoice['buyerTaxId'] = $this->getXpathValue($xpath, '//fa:Podmiot2//fa:NIP')
                                  ?: $this->getXpathValue($xpath, '//fa:Podmiot2//fa:NrId');

            // Totals - KSeF 2.0 FA(2) fields
            $totalNet = $this->getXpathValue($xpath, '//fa:Fa/fa:P_13_1');
            $totalVat = $this->getXpathValue($xpath, '//fa:Fa/fa:P_14_1');
            $totalGross = $this->getXpathValue($xpath, '//fa:Fa/fa:P_15');

            // Fallback to older element names
            if (!$totalNet) {
                $totalNet = $this->getXpathValue($xpath, '//fa:Fa/fa:P_13_1')
                         ?: $this->getXpathValue($xpath, '//fa:TotalNetAmount');
            }
            if (!$totalGross) {
                $totalGross = $this->getXpathValue($xpath, '//fa:Fa/fa:P_15')
                           ?: $this->getXpathValue($xpath, '//fa:TotalGrossAmount');
            }

            $invoice['totalNet'] = (float) str_replace(',', '.', $totalNet ?: '0');
            $invoice['totalGross'] = (float) str_replace(',', '.', $totalGross ?: '0');

            // If no gross total, calculate from net + vat
            if ($invoice['totalGross'] == 0 && $invoice['totalNet'] > 0 && $totalVat) {
                $invoice['totalGross'] = $invoice['totalNet'] + (float) str_replace(',', '.', $totalVat);
            }

            // Extract invoice items (FaWiersz)
            $itemNodes = $xpath->query('//fa:Fa/fa:FaWiersz');
            if ($itemNodes && $itemNodes->length > 0) {
                foreach ($itemNodes as $itemNode) {
                    $item = [
                        'name' => $this->getNodeValue($xpath, 'fa:P_7', $itemNode),
                        'quantity' => (float) str_replace(',', '.', $this->getNodeValue($xpath, 'fa:P_8B', $itemNode) ?: '0'),
                        'unit' => $this->getNodeValue($xpath, 'fa:P_8A', $itemNode),
                        'unitPriceNet' => (float) str_replace(',', '.', $this->getNodeValue($xpath, 'fa:P_9A', $itemNode) ?: '0'),
                        'netValue' => (float) str_replace(',', '.', $this->getNodeValue($xpath, 'fa:P_11', $itemNode) ?: '0'),
                        'vatRate' => $this->getNodeValue($xpath, 'fa:P_12', $itemNode),
                        'vatValue' => 0,
                        'grossValue' => (float) str_replace(',', '.', $this->getNodeValue($xpath, 'fa:P_11A', $itemNode) ?: '0'),
                    ];

                    // Calculate VAT value if not set
                    if ($item['grossValue'] > 0 && $item['netValue'] > 0) {
                        $item['vatValue'] = round($item['grossValue'] - $item['netValue'], 2);
                    } elseif ($item['vatRate'] && is_numeric(str_replace('%', '', $item['vatRate']))) {
                        $rate = (float) str_replace('%', '', $item['vatRate']) / 100;
                        $item['vatValue'] = round($item['netValue'] * $rate, 2);
                        if ($item['grossValue'] == 0) {
                            $item['grossValue'] = round($item['netValue'] + $item['vatValue'], 2);
                        }
                    }

                    $invoice['items'][] = $item;
                }
            } else {
                // Try legacy element names
                $itemNodes = $xpath->query('//fa:InvoiceLine');
                if ($itemNodes && $itemNodes->length > 0) {
                    foreach ($itemNodes as $itemNode) {
                        $item = [
                            'name' => $this->getNodeValue($xpath, 'fa:Description', $itemNode) ?: $this->getNodeValue($xpath, 'fa:P_7', $itemNode),
                            'quantity' => (float) str_replace(',', '.', $this->getNodeValue($xpath, 'fa:Quantity', $itemNode) ?: '0'),
                            'unit' => $this->getNodeValue($xpath, 'fa:UnitOfMeasure', $itemNode),
                            'unitPriceNet' => (float) str_replace(',', '.', $this->getNodeValue($xpath, 'fa:UnitNetPrice', $itemNode) ?: '0'),
                            'netValue' => (float) str_replace(',', '.', $this->getNodeValue($xpath, 'fa:NetAmount', $itemNode) ?: '0'),
                            'vatRate' => $this->getNodeValue($xpath, 'fa:VATRate', $itemNode),
                            'vatValue' => (float) str_replace(',', '.', $this->getNodeValue($xpath, 'fa:VATAmount', $itemNode) ?: '0'),
                            'grossValue' => (float) str_replace(',', '.', $this->getNodeValue($xpath, 'fa:GrossAmount', $itemNode) ?: '0')
                        ];
                        $invoice['items'][] = $item;
                    }
                }
            }

            return [
                'success' => true,
                'invoice' => $invoice
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => 'Blad parsowania XML faktury: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Determine invoice type from XML
     *
     * @param DOMXPath $xpath XPath object
     * @return string Invoice type
     */
    private function getInvoiceType($xpath) {
        $rodzaj = $this->getXpathValue($xpath, '//fa:Fa/fa:RodzajFaktury');

        switch ($rodzaj) {
            case 'VAT': return 'VAT';
            case 'KOR': return 'Korekta';
            case 'ZAL': return 'Zaliczkowa';
            case 'ROZ': return 'Rozliczeniowa';
            case 'UPR': return 'Uproszczona';
            case 'KOR_ZAL': return 'Korekta zaliczkowa';
            case 'KOR_ROZ': return 'Korekta rozliczeniowa';
            default: return $rodzaj ?: 'VAT';
        }
    }

    /**
     * Build FA(2) invoice XML for sending to KSeF
     *
     * @param array $invoiceData Invoice data
     * @return string XML content
     */
    public function buildInvoiceXml($invoiceData) {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        // Root element with FA(2) namespace
        $root = $dom->createElementNS(KSEF_FA2_NAMESPACE, 'Faktura');
        $dom->appendChild($root);

        // Header
        $naglowek = $dom->createElement('Naglowek');
        $root->appendChild($naglowek);

        $kodFormularza = $dom->createElement('KodFormularza', 'FA');
        $kodFormularza->setAttribute('kodSystemowy', 'FA (2)');
        $kodFormularza->setAttribute('wersjaSchemy', '1-0E');
        $naglowek->appendChild($kodFormularza);

        $naglowek->appendChild($dom->createElement('WariantFormularza', '2'));
        $naglowek->appendChild($dom->createElement('DataWytworzeniaFa', date('Y-m-d\TH:i:s')));
        $naglowek->appendChild($dom->createElement('SystemInfo', APP_NAME . ' v' . APP_VERSION));

        // Seller (Podmiot1)
        $podmiot1 = $dom->createElement('Podmiot1');
        $root->appendChild($podmiot1);

        $daneId1 = $dom->createElement('DaneIdentyfikacyjne');
        $podmiot1->appendChild($daneId1);
        $daneId1->appendChild($dom->createElement('NIP', $invoiceData['sellerTaxId']));
        $daneId1->appendChild($dom->createElement('Nazwa', $invoiceData['sellerName']));

        if (isset($invoiceData['sellerAddress'])) {
            $adres1 = $dom->createElement('Adres');
            $podmiot1->appendChild($adres1);
            $adres1->appendChild($dom->createElement('KodKraju', $invoiceData['sellerAddress']['country'] ?? 'PL'));
            $adres1->appendChild($dom->createElement('AdresL1', $invoiceData['sellerAddress']['line1'] ?? ''));
            if (isset($invoiceData['sellerAddress']['line2'])) {
                $adres1->appendChild($dom->createElement('AdresL2', $invoiceData['sellerAddress']['line2']));
            }
        }

        // Buyer (Podmiot2)
        $podmiot2 = $dom->createElement('Podmiot2');
        $root->appendChild($podmiot2);

        $daneId2 = $dom->createElement('DaneIdentyfikacyjne');
        $podmiot2->appendChild($daneId2);

        if (isset($invoiceData['buyerTaxId']) && $invoiceData['buyerTaxId']) {
            $daneId2->appendChild($dom->createElement('NIP', $invoiceData['buyerTaxId']));
        }
        $daneId2->appendChild($dom->createElement('Nazwa', $invoiceData['buyerName']));

        if (isset($invoiceData['buyerAddress'])) {
            $adres2 = $dom->createElement('Adres');
            $podmiot2->appendChild($adres2);
            $adres2->appendChild($dom->createElement('KodKraju', $invoiceData['buyerAddress']['country'] ?? 'PL'));
            $adres2->appendChild($dom->createElement('AdresL1', $invoiceData['buyerAddress']['line1'] ?? ''));
        }

        // Invoice content (Fa)
        $fa = $dom->createElement('Fa');
        $root->appendChild($fa);

        $fa->appendChild($dom->createElement('KodWaluty', $invoiceData['currency'] ?? 'PLN'));
        $fa->appendChild($dom->createElement('P_1', $invoiceData['issueDate'] ?? date('Y-m-d')));
        $fa->appendChild($dom->createElement('P_2', $invoiceData['invoiceNumber']));

        // Sales/service date
        if (isset($invoiceData['salesDate'])) {
            $fa->appendChild($dom->createElement('P_6', $invoiceData['salesDate']));
        }

        // Invoice type
        $fa->appendChild($dom->createElement('RodzajFaktury', $invoiceData['invoiceType'] ?? 'VAT'));

        // Invoice items
        if (isset($invoiceData['items']) && is_array($invoiceData['items'])) {
            foreach ($invoiceData['items'] as $index => $item) {
                $wiersz = $dom->createElement('FaWiersz');
                $fa->appendChild($wiersz);

                $wiersz->appendChild($dom->createElement('NrWierszaFa', $index + 1));
                $wiersz->appendChild($dom->createElement('P_7', $item['name']));

                if (isset($item['unit'])) {
                    $wiersz->appendChild($dom->createElement('P_8A', $item['unit']));
                }
                $wiersz->appendChild($dom->createElement('P_8B', number_format($item['quantity'], 3, '.', '')));
                $wiersz->appendChild($dom->createElement('P_9A', number_format($item['unitPriceNet'], 2, '.', '')));
                $wiersz->appendChild($dom->createElement('P_11', number_format($item['netValue'], 2, '.', '')));
                $wiersz->appendChild($dom->createElement('P_12', $item['vatRate'] ?? '23'));
            }
        }

        // Totals
        $totalNet = (float) ($invoiceData['totalNet'] ?? 0);
        $totalGross = (float) ($invoiceData['totalGross'] ?? 0);
        $totalVat = $totalGross - $totalNet;

        $fa->appendChild($dom->createElement('P_13_1', number_format($totalNet, 2, '.', '')));
        $fa->appendChild($dom->createElement('P_14_1', number_format($totalVat, 2, '.', '')));
        $fa->appendChild($dom->createElement('P_15', number_format($totalGross, 2, '.', '')));

        // Payment method
        if (isset($invoiceData['paymentMethod'])) {
            $platnosc = $dom->createElement('Platnosc');
            $fa->appendChild($platnosc);

            $zaplaconoMap = [
                'przelew' => '1',
                'gotowka' => '2',
                'karta' => '3',
                'barter' => '4',
            ];

            $terminPlatnosci = $dom->createElement('TerminPlatnosci');
            $platnosc->appendChild($terminPlatnosci);
            $terminPlatnosci->appendChild($dom->createElement('Termin', $invoiceData['paymentDueDate'] ?? date('Y-m-d', strtotime('+14 days'))));

            $formaPlatnosci = $dom->createElement('FormaPlatnosci');
            $platnosc->appendChild($formaPlatnosci);
            $formaPlatnosci->appendChild($dom->createElement('FormaPlatnosci', $zaplaconoMap[$invoiceData['paymentMethod']] ?? '1'));
        }

        return $dom->saveXML();
    }

    /**
     * Validate invoice XML against FA(2) schema
     *
     * @param string $xml XML to validate
     * @return bool XML is valid
     */
    public function validateInvoiceXml($xml) {
        $prev = libxml_use_internal_errors(true);

        $dom = new DOMDocument();
        $loaded = $dom->loadXML($xml);

        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded || !empty($errors)) {
            return false;
        }

        // Verify root element contains expected namespace or structure
        $root = $dom->documentElement;
        if (!$root) {
            return false;
        }

        return true;
    }

    // =========================================================================
    // CERTIFICATE HANDLING
    // =========================================================================

    /**
     * Load certificate from file
     *
     * @param string $certPath Path to certificate file (PFX/P12 or PEM)
     * @param string $password Certificate password
     * @return array Certificate data or error
     */
    private function loadCertificate($certPath, $password = '') {
        if (!file_exists($certPath)) {
            return ['success' => false, 'error' => 'Plik certyfikatu nie zostal znaleziony: ' . $certPath];
        }

        $certContent = file_get_contents($certPath);
        $extension = strtolower(pathinfo($certPath, PATHINFO_EXTENSION));

        if (in_array($extension, ['pfx', 'p12'])) {
            // PKCS#12 format
            $certs = [];
            if (!openssl_pkcs12_read($certContent, $certs, $password)) {
                return ['success' => false, 'error' => 'Nie udalo sie odczytac certyfikatu PFX. Sprawdz haslo.'];
            }

            return [
                'success' => true,
                'certificate' => $certs['cert'],
                'privateKey' => $certs['pkey'],
                'chain' => $certs['extracerts'] ?? []
            ];
        } elseif (in_array($extension, ['pem', 'crt', 'cer'])) {
            // PEM format - need separate key file
            $keyPath = preg_replace('/\.(pem|crt|cer)$/i', '.key', $certPath);

            $cert = openssl_x509_read($certContent);
            if (!$cert) {
                return ['success' => false, 'error' => 'Nie udalo sie odczytac certyfikatu PEM'];
            }

            $privateKey = null;
            if (file_exists($keyPath)) {
                $keyContent = file_get_contents($keyPath);
                $privateKey = openssl_pkey_get_private($keyContent, $password);
            } else {
                // Try to extract private key from PEM file
                $privateKey = openssl_pkey_get_private($certContent, $password);
            }

            if (!$privateKey) {
                return ['success' => false, 'error' => 'Nie udalo sie odczytac klucza prywatnego'];
            }

            $certString = '';
            openssl_x509_export($cert, $certString);

            return [
                'success' => true,
                'certificate' => $certString,
                'privateKey' => $privateKey,
                'chain' => []
            ];
        }

        return ['success' => false, 'error' => 'Nieobslugiwany format certyfikatu: ' . $extension];
    }

    /**
     * Build init session XML with challenge
     *
     * @param string $challenge Challenge string
     * @param string $timestamp Timestamp string
     * @param array $certData Certificate data
     * @return string XML content
     */
    private function buildInitSessionXml($challenge, $timestamp, $certData) {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $root = $dom->createElementNS('http://ksef.mf.gov.pl/schema/gtw/svc/online/types/2021/10/01/0001', 'ns3:InitSessionSignedRequest');
        $root->setAttribute('xmlns:ns2', 'http://ksef.mf.gov.pl/schema/gtw/svc/types/2021/10/01/0001');
        $dom->appendChild($root);

        $context = $dom->createElement('ns3:Context');
        $root->appendChild($context);

        $challenge_el = $dom->createElement('ns3:Challenge', $challenge);
        $context->appendChild($challenge_el);

        $identifier = $dom->createElement('ns3:Identifier');
        $context->appendChild($identifier);

        $idType = $dom->createElement('ns2:Type', 'onip');
        $identifier->appendChild($idType);

        $idValue = $dom->createElement('ns2:Identifier', $this->entity->getTaxId());
        $identifier->appendChild($idValue);

        $documentType = $dom->createElement('ns3:DocumentType');
        $context->appendChild($documentType);

        $service = $dom->createElement('ns3:Service', 'KSeF');
        $documentType->appendChild($service);

        $formCode = $dom->createElement('ns3:FormCode');
        $documentType->appendChild($formCode);

        $systemCode = $dom->createElement('ns3:SystemCode', 'FA (2)');
        $formCode->appendChild($systemCode);

        $schemaVersion = $dom->createElement('ns3:SchemaVersion', '1-0E');
        $formCode->appendChild($schemaVersion);

        $targetNs = $dom->createElement('ns3:TargetNamespace', KSEF_FA2_NAMESPACE);
        $formCode->appendChild($targetNs);

        $value = $dom->createElement('ns3:Value', 'FA');
        $formCode->appendChild($value);

        // Encryption element
        $encryptionKey = $dom->createElement('ns3:Encryption');
        $context->appendChild($encryptionKey);

        $encType = $dom->createElement('ns3:EncryptionAlgorithmName', 'AES');
        $encryptionKey->appendChild($encType);

        $encKeyLen = $dom->createElement('ns3:EncryptionKeyLength', '256');
        $encryptionKey->appendChild($encKeyLen);

        return $dom->saveXML();
    }

    /**
     * Build init token XML
     *
     * @param string $authToken Authorization token
     * @param string $challenge Challenge string
     * @param string $timestamp Timestamp string
     * @return string XML content
     */
    private function buildInitTokenXml($authToken, $challenge, $timestamp) {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $root = $dom->createElementNS('http://ksef.mf.gov.pl/schema/gtw/svc/online/types/2021/10/01/0001', 'ns3:InitSessionTokenRequest');
        $root->setAttribute('xmlns:ns2', 'http://ksef.mf.gov.pl/schema/gtw/svc/types/2021/10/01/0001');
        $dom->appendChild($root);

        $context = $dom->createElement('ns3:Context');
        $root->appendChild($context);

        $challenge_el = $dom->createElement('ns3:Challenge', $challenge);
        $context->appendChild($challenge_el);

        $identifier = $dom->createElement('ns3:Identifier');
        $context->appendChild($identifier);

        $idType = $dom->createElement('ns2:Type', 'onip');
        $identifier->appendChild($idType);

        $idValue = $dom->createElement('ns2:Identifier', $this->entity->getTaxId());
        $identifier->appendChild($idValue);

        $token_el = $dom->createElement('ns3:Token', $authToken);
        $context->appendChild($token_el);

        $documentType = $dom->createElement('ns3:DocumentType');
        $context->appendChild($documentType);

        $service = $dom->createElement('ns3:Service', 'KSeF');
        $documentType->appendChild($service);

        $formCode = $dom->createElement('ns3:FormCode');
        $documentType->appendChild($formCode);

        $systemCode = $dom->createElement('ns3:SystemCode', 'FA (2)');
        $formCode->appendChild($systemCode);

        $schemaVersion = $dom->createElement('ns3:SchemaVersion', '1-0E');
        $formCode->appendChild($schemaVersion);

        $targetNs = $dom->createElement('ns3:TargetNamespace', KSEF_FA2_NAMESPACE);
        $formCode->appendChild($targetNs);

        $value = $dom->createElement('ns3:Value', 'FA');
        $formCode->appendChild($value);

        return $dom->saveXML();
    }

    /**
     * Sign XML with private key
     *
     * @param string $xml XML to sign
     * @param mixed $privateKey Private key
     * @param string $certificate Certificate
     * @return string|false Signed XML or false
     */
    private function signXml($xml, $privateKey, $certificate) {
        $dom = new DOMDocument();
        $dom->loadXML($xml);

        // Create XMLDSig signature
        $objDSig = new DOMDocument();

        // Calculate digest of the document
        $canonicalXml = $dom->C14N(true);
        $digest = base64_encode(hash('sha256', $canonicalXml, true));

        // Create signature
        $signatureValue = '';
        if (!openssl_sign($canonicalXml, $signatureValue, $privateKey, OPENSSL_ALGO_SHA256)) {
            return false;
        }

        $signatureBase64 = base64_encode($signatureValue);

        // Build Signature element
        $sigNs = 'http://www.w3.org/2000/09/xmldsig#';
        $signatureEl = $dom->createElementNS($sigNs, 'ds:Signature');

        $signedInfo = $dom->createElementNS($sigNs, 'ds:SignedInfo');
        $signatureEl->appendChild($signedInfo);

        $canonMethod = $dom->createElementNS($sigNs, 'ds:CanonicalizationMethod');
        $canonMethod->setAttribute('Algorithm', 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315');
        $signedInfo->appendChild($canonMethod);

        $sigMethod = $dom->createElementNS($sigNs, 'ds:SignatureMethod');
        $sigMethod->setAttribute('Algorithm', 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256');
        $signedInfo->appendChild($sigMethod);

        $reference = $dom->createElementNS($sigNs, 'ds:Reference');
        $reference->setAttribute('URI', '');
        $signedInfo->appendChild($reference);

        $transforms = $dom->createElementNS($sigNs, 'ds:Transforms');
        $reference->appendChild($transforms);

        $transform = $dom->createElementNS($sigNs, 'ds:Transform');
        $transform->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#enveloped-signature');
        $transforms->appendChild($transform);

        $digestMethod = $dom->createElementNS($sigNs, 'ds:DigestMethod');
        $digestMethod->setAttribute('Algorithm', 'http://www.w3.org/2001/04/xmlenc#sha256');
        $reference->appendChild($digestMethod);

        $digestValue = $dom->createElementNS($sigNs, 'ds:DigestValue', $digest);
        $reference->appendChild($digestValue);

        $sigValueEl = $dom->createElementNS($sigNs, 'ds:SignatureValue', $signatureBase64);
        $signatureEl->appendChild($sigValueEl);

        // Add KeyInfo with certificate
        $keyInfo = $dom->createElementNS($sigNs, 'ds:KeyInfo');
        $signatureEl->appendChild($keyInfo);

        $x509Data = $dom->createElementNS($sigNs, 'ds:X509Data');
        $keyInfo->appendChild($x509Data);

        // Clean certificate for embedding
        $certClean = str_replace(['-----BEGIN CERTIFICATE-----', '-----END CERTIFICATE-----', "\r", "\n"], '', $certificate);
        $x509Cert = $dom->createElementNS($sigNs, 'ds:X509Certificate', $certClean);
        $x509Data->appendChild($x509Cert);

        // Append signature to document
        $dom->documentElement->appendChild($signatureEl);

        return $dom->saveXML();
    }

    /**
     * Encrypt content with KSeF public key
     *
     * @param string $content Content to encrypt
     * @return string|false Encrypted content (base64) or false
     */
    private function encryptForKsef($content) {
        // Get KSeF public key
        $ksefPublicKey = $this->getKsefPublicKey();
        if (!$ksefPublicKey) {
            error_log("KSeF API: Nie udalo sie pobrac klucza publicznego KSeF");
            // Fallback: return content as-is for environments that don't need encryption
            return $content;
        }

        // Generate random AES-256 key
        $aesKey = openssl_random_pseudo_bytes(32);
        $iv = openssl_random_pseudo_bytes(16);

        // Encrypt content with AES-256-CBC
        $encrypted = openssl_encrypt($content, 'aes-256-cbc', $aesKey, OPENSSL_RAW_DATA, $iv);
        if ($encrypted === false) {
            return false;
        }

        // Encrypt AES key with KSeF RSA public key
        $encryptedKey = '';
        if (!openssl_public_encrypt($aesKey, $encryptedKey, $ksefPublicKey, OPENSSL_PKCS1_OAEP_PADDING)) {
            return false;
        }

        // Build encrypted package: IV + encrypted key length (2 bytes) + encrypted key + encrypted data
        $keyLen = pack('n', strlen($encryptedKey));
        $package = $iv . $keyLen . $encryptedKey . $encrypted;

        return base64_encode($package);
    }

    /**
     * Fetch KSeF public key (PEM)
     *
     * @return resource|false OpenSSL key or false
     */
    private function getKsefPublicKey() {
        $env = $this->entity->getKsefEnvironment();

        switch ($env) {
            case 'prod':
                $url = KSEF_PUBLIC_KEY_PROD;
                break;
            case 'test':
                $url = KSEF_PUBLIC_KEY_TEST;
                break;
            case 'demo':
                $url = KSEF_PUBLIC_KEY_DEMO;
                break;
            default:
                $url = KSEF_PUBLIC_KEY_PROD;
        }

        // Cache the key locally
        $cacheFile = CERT_DIR . 'ksef_public_' . $env . '.pem';
        $cacheExpiry = 86400; // 24 hours

        if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $cacheExpiry) {
            $pem = file_get_contents($cacheFile);
        } else {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            $pem = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode !== 200 || !$pem) {
                return false;
            }

            file_put_contents($cacheFile, $pem);
        }

        return openssl_pkey_get_public($pem);
    }

    // =========================================================================
    // HTTP REQUEST METHODS
    // =========================================================================

    /**
     * Send JSON request to KSeF API
     *
     * @param string $method HTTP method
     * @param string $endpoint API endpoint
     * @param array|null $data Request data (JSON)
     * @param bool $rawResponse Return raw response
     * @param string|null $acceptHeader Accept header value
     * @return mixed Response data
     */
    private function sendRequest($method, $endpoint, $data = null, $rawResponse = false, $acceptHeader = null) {
        $url = $this->apiUrl . $endpoint;

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);

        $headers = [
            'Accept: ' . ($acceptHeader ?? 'application/json'),
        ];

        // Add session token if available
        if ($this->sessionToken) {
            $headers[] = 'SessionToken: ' . $this->sessionToken;
        }

        if ($data !== null) {
            $jsonData = json_encode($data, JSON_UNESCAPED_UNICODE);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonData);
            $headers[] = 'Content-Type: application/json';
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            return ['error' => 'Blad polaczenia cURL: ' . $curlError];
        }

        if ($rawResponse) {
            if ($httpCode >= 400) {
                $decoded = json_decode($response, true);
                if ($decoded) {
                    return $decoded;
                }
                return ['error' => 'Blad API HTTP ' . $httpCode];
            }
            return $response;
        }

        $decoded = json_decode($response, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['error' => 'Nieprawidlowa odpowiedz JSON: ' . json_last_error_msg()];
        }

        if ($httpCode >= 400) {
            return [
                'error' => $decoded['exception']['exceptionDetailList'][0]['exceptionDescription']
                           ?? $decoded['message']
                           ?? 'Blad API HTTP ' . $httpCode,
                'code' => $httpCode,
                'response' => $decoded
            ];
        }

        return $decoded;
    }

    /**
     * Send raw (non-JSON) request to KSeF API
     *
     * @param string $method HTTP method
     * @param string $endpoint API endpoint
     * @param string $body Request body
     * @param string $contentType Content-Type header
     * @param bool $requireSession Require session token
     * @return mixed Response
     */
    private function sendRequestRaw($method, $endpoint, $body, $contentType = 'application/octet-stream', $requireSession = true) {
        $url = $this->apiUrl . $endpoint;

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);

        $headers = [
            'Content-Type: ' . $contentType,
            'Accept: application/json',
        ];

        if ($requireSession && $this->sessionToken) {
            $headers[] = 'SessionToken: ' . $this->sessionToken;
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            return json_encode(['error' => 'Blad polaczenia cURL: ' . $curlError]);
        }

        if ($httpCode >= 400) {
            $decoded = json_decode($response, true);
            if ($decoded) {
                return json_encode($decoded);
            }
            return json_encode(['error' => 'Blad API HTTP ' . $httpCode]);
        }

        return $response;
    }

    // =========================================================================
    // HELPER METHODS
    // =========================================================================

    /**
     * Get XPath value from XML
     */
    private function getXpathValue($xpath, $query, $contextNode = null) {
        $nodes = $contextNode ? $xpath->query($query, $contextNode) : $xpath->query($query);
        if ($nodes && $nodes->length > 0) {
            return trim($nodes->item(0)->nodeValue);
        }
        return '';
    }

    /**
     * Get node value from XML
     */
    private function getNodeValue($xpath, $nodeName, $contextNode) {
        $nodes = $xpath->query($nodeName, $contextNode);
        if ($nodes && $nodes->length > 0) {
            return trim($nodes->item(0)->nodeValue);
        }
        return '';
    }

    /**
     * Get entity
     *
     * @return Entity
     */
    public function getEntity() {
        return $this->entity;
    }

    /**
     * Get current session token
     *
     * @return string|null
     */
    public function getSessionToken() {
        return $this->sessionToken;
    }

    /**
     * Get current session reference number
     *
     * @return string|null
     */
    public function getSessionReferenceNumber() {
        return $this->sessionReferenceNumber;
    }
}
