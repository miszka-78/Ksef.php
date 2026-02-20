<?php
/**
 * Invoice class - KSeF 2.0
 * Manages invoices with sending/receiving status tracking
 */
class Invoice {
    private $db;
    private $id;
    private $ksefReferenceNumber;
    private $entityId;
    private $invoiceNumber;
    private $issueDate;
    private $sellerName;
    private $sellerTaxId;
    private $buyerName;
    private $buyerTaxId;
    private $totalNet;
    private $totalGross;
    private $currency;
    private $invoiceType;
    private $xmlContent;
    private $sendStatus;
    private $elementReferenceNumber;
    private $acquisitionTimestamp;
    private $isArchived;
    private $isExported;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    public function loadById($id) {
        $query = "SELECT * FROM invoices WHERE id = ?";
        $invoice = $this->db->fetchRow($query, [$id]);

        if ($invoice) {
            $this->setProperties($invoice);
            return true;
        }
        return false;
    }

    public function loadByKsefReference($referenceNumber) {
        $query = "SELECT * FROM invoices WHERE ksef_reference_number = ?";
        $invoice = $this->db->fetchRow($query, [$referenceNumber]);

        if ($invoice) {
            $this->setProperties($invoice);
            return true;
        }
        return false;
    }

    private function setProperties($invoice) {
        $this->id = $invoice['id'];
        $this->ksefReferenceNumber = $invoice['ksef_reference_number'];
        $this->entityId = $invoice['entity_id'];
        $this->invoiceNumber = $invoice['invoice_number'];
        $this->issueDate = $invoice['issue_date'];
        $this->sellerName = $invoice['seller_name'];
        $this->sellerTaxId = $invoice['seller_tax_id'];
        $this->buyerName = $invoice['buyer_name'];
        $this->buyerTaxId = $invoice['buyer_tax_id'];
        $this->totalNet = $invoice['total_net'];
        $this->totalGross = $invoice['total_gross'];
        $this->currency = $invoice['currency'];
        $this->invoiceType = $invoice['invoice_type'];
        $this->xmlContent = $invoice['xml_content'];
        $this->sendStatus = $invoice['send_status'] ?? 'not_sent';
        $this->elementReferenceNumber = $invoice['element_reference_number'] ?? null;
        $this->acquisitionTimestamp = $invoice['acquisition_timestamp'] ?? null;
        $this->isArchived = $invoice['is_archived'];
        $this->isExported = $invoice['is_exported'];
    }

    public function createFromKsef($invoiceData) {
        if (isset($invoiceData['ksefReferenceNumber'])) {
            $existing = $this->db->fetchRow(
                "SELECT id FROM invoices WHERE ksef_reference_number = ?",
                [$invoiceData['ksefReferenceNumber']]
            );
            if ($existing) {
                return $existing['id'];
            }
        }

        $data = [
            'ksef_reference_number' => $invoiceData['ksefReferenceNumber'],
            'entity_id' => $invoiceData['entityId'],
            'invoice_number' => $invoiceData['invoiceNumber'],
            'issue_date' => $invoiceData['issueDate'],
            'seller_name' => $invoiceData['sellerName'],
            'seller_tax_id' => $invoiceData['sellerTaxId'],
            'buyer_name' => $invoiceData['buyerName'],
            'buyer_tax_id' => $invoiceData['buyerTaxId'],
            'total_net' => $invoiceData['totalNet'],
            'total_gross' => $invoiceData['totalGross'],
            'currency' => $invoiceData['currency'] ?? 'PLN',
            'invoice_type' => $invoiceData['invoiceType'] ?? 'VAT',
            'xml_content' => $invoiceData['xmlContent'] ?? '',
            'send_status' => 'received',
        ];

        $invoiceId = $this->db->insert('invoices', $data);

        if ($invoiceId && isset($invoiceData['items']) && is_array($invoiceData['items'])) {
            foreach ($invoiceData['items'] as $item) {
                $itemData = [
                    'invoice_id' => $invoiceId,
                    'name' => $item['name'] ?? '',
                    'quantity' => $item['quantity'] ?? 0,
                    'unit' => $item['unit'] ?? '',
                    'unit_price_net' => $item['unitPriceNet'] ?? $item['unit_price_net'] ?? 0,
                    'net_value' => $item['netValue'] ?? $item['net_value'] ?? 0,
                    'vat_rate' => $item['vatRate'] ?? $item['vat_rate'] ?? '23',
                    'vat_value' => $item['vatValue'] ?? $item['vat_value'] ?? 0,
                    'gross_value' => $item['grossValue'] ?? $item['gross_value'] ?? 0,
                ];
                $this->db->insert('invoice_items', $itemData);
            }
        }

        return $invoiceId;
    }

    public function createForSending($invoiceData) {
        $data = [
            'ksef_reference_number' => 'PENDING_' . uniqid(),
            'entity_id' => $invoiceData['entityId'],
            'invoice_number' => $invoiceData['invoiceNumber'],
            'issue_date' => $invoiceData['issueDate'],
            'seller_name' => $invoiceData['sellerName'],
            'seller_tax_id' => $invoiceData['sellerTaxId'],
            'buyer_name' => $invoiceData['buyerName'],
            'buyer_tax_id' => $invoiceData['buyerTaxId'],
            'total_net' => $invoiceData['totalNet'],
            'total_gross' => $invoiceData['totalGross'],
            'currency' => $invoiceData['currency'] ?? 'PLN',
            'invoice_type' => $invoiceData['invoiceType'] ?? 'VAT',
            'xml_content' => $invoiceData['xmlContent'] ?? '',
            'send_status' => 'pending',
        ];

        return $this->db->insert('invoices', $data);
    }

    public function updateSendStatus($status, $elementRefNumber = null, $ksefRefNumber = null, $acquisitionTimestamp = null) {
        if (!$this->id) return false;

        $data = [
            'send_status' => $status,
            'updated_at' => date('Y-m-d H:i:s')
        ];

        if ($elementRefNumber) {
            $data['element_reference_number'] = $elementRefNumber;
        }
        if ($ksefRefNumber) {
            $data['ksef_reference_number'] = $ksefRefNumber;
        }
        if ($acquisitionTimestamp) {
            $data['acquisition_timestamp'] = $acquisitionTimestamp;
        }

        return $this->db->update('invoices', $data, 'id = ?', [$this->id]);
    }

    public function getInvoicesByEntity($entityId, $filters = [], $page = 1, $perPage = 20) {
        $offset = ($page - 1) * $perPage;
        $params = [$entityId];
        $where = "WHERE entity_id = ?";

        if (isset($filters['exported']) && $filters['exported'] !== '') {
            $where .= " AND is_exported = ?";
            $params[] = $filters['exported'] ? true : false;
        }
        if (isset($filters['archived']) && $filters['archived'] !== '') {
            $where .= " AND is_archived = ?";
            $params[] = $filters['archived'] ? true : false;
        }
        if (isset($filters['send_status']) && $filters['send_status']) {
            $where .= " AND send_status = ?";
            $params[] = $filters['send_status'];
        }
        if (isset($filters['date_from']) && $filters['date_from']) {
            $where .= " AND issue_date >= ?";
            $params[] = $filters['date_from'];
        }
        if (isset($filters['date_to']) && $filters['date_to']) {
            $where .= " AND issue_date <= ?";
            $params[] = $filters['date_to'];
        }
        if (isset($filters['search']) && $filters['search']) {
            $where .= " AND (invoice_number ILIKE ? OR seller_name ILIKE ? OR buyer_name ILIKE ?)";
            $search = '%' . $filters['search'] . '%';
            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
        }

        $params[] = $perPage;
        $params[] = $offset;

        $query = "SELECT * FROM invoices $where ORDER BY issue_date DESC, id DESC LIMIT ? OFFSET ?";
        return $this->db->fetchAll($query, $params);
    }

    public function countInvoicesByEntity($entityId, $filters = []) {
        $params = [$entityId];
        $where = "WHERE entity_id = ?";

        if (isset($filters['exported'])) {
            $where .= " AND is_exported = ?";
            $params[] = $filters['exported'] ? true : false;
        }
        if (isset($filters['archived'])) {
            $where .= " AND is_archived = ?";
            $params[] = $filters['archived'] ? true : false;
        }
        if (isset($filters['send_status'])) {
            $where .= " AND send_status = ?";
            $params[] = $filters['send_status'];
        }

        $query = "SELECT COUNT(*) as count FROM invoices $where";
        $result = $this->db->fetchRow($query, $params);
        return $result ? $result['count'] : 0;
    }

    public function markAsExported() {
        if (!$this->id) return false;
        return $this->db->update('invoices', [
            'is_exported' => true,
            'export_date' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s')
        ], 'id = ?', [$this->id]);
    }

    public function markAsArchived() {
        if (!$this->id) return false;
        return $this->db->update('invoices', [
            'is_archived' => true,
            'archived_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s')
        ], 'id = ?', [$this->id]);
    }

    public function getItems() {
        if (!$this->id) return [];
        return $this->db->fetchAll("SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id", [$this->id]);
    }

    public function getPendingSendInvoices($entityId) {
        return $this->db->fetchAll(
            "SELECT * FROM invoices WHERE entity_id = ? AND send_status IN ('sent', 'pending') ORDER BY created_at DESC",
            [$entityId]
        );
    }

    // Getters
    public function getId() { return $this->id; }
    public function getKsefReferenceNumber() { return $this->ksefReferenceNumber; }
    public function getEntityId() { return $this->entityId; }
    public function getInvoiceNumber() { return $this->invoiceNumber; }
    public function getIssueDate() { return $this->issueDate; }
    public function getSellerName() { return $this->sellerName; }
    public function getSellerTaxId() { return $this->sellerTaxId; }
    public function getBuyerName() { return $this->buyerName; }
    public function getBuyerTaxId() { return $this->buyerTaxId; }
    public function getTotalNet() { return $this->totalNet; }
    public function getTotalGross() { return $this->totalGross; }
    public function getCurrency() { return $this->currency; }
    public function getInvoiceType() { return $this->invoiceType; }
    public function getXmlContent() { return $this->xmlContent; }
    public function getSendStatus() { return $this->sendStatus; }
    public function getElementReferenceNumber() { return $this->elementReferenceNumber; }
    public function getAcquisitionTimestamp() { return $this->acquisitionTimestamp; }
    public function isArchived() { return $this->isArchived; }
    public function isExported() { return $this->isExported; }
}
