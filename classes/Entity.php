<?php
/**
 * Entity class - KSeF 2.0
 * Manages companies/organizations with KSeF credentials and certificates
 */
class Entity {
    private $db;
    private $id;
    private $name;
    private $taxId;
    private $ksefIdentifier;
    private $ksefToken;
    private $ksefTokenExpiry;
    private $ksefSessionReference;
    private $ksefEnvironment;
    private $certPath;
    private $certFingerprint;
    private $authMethod;
    private $isActive;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    /**
     * Load entity by ID
     */
    public function loadById($id) {
        $query = "SELECT * FROM entities WHERE id = ?";
        $entity = $this->db->fetchRow($query, [$id]);

        if ($entity) {
            $this->setProperties($entity);
            return true;
        }
        return false;
    }

    /**
     * Load entity by tax ID
     */
    public function loadByTaxId($taxId, $environment = 'prod') {
        $query = "SELECT * FROM entities WHERE tax_id = ? AND ksef_environment = ?";
        $entity = $this->db->fetchRow($query, [$taxId, $environment]);

        if ($entity) {
            $this->setProperties($entity);
            return true;
        }
        return false;
    }

    /**
     * Set entity properties from database row
     */
    private function setProperties($entity) {
        $this->id = $entity['id'];
        $this->name = $entity['name'];
        $this->taxId = $entity['tax_id'];
        $this->ksefIdentifier = $entity['ksef_identifier'];
        $this->ksefToken = $entity['ksef_token'];
        $this->ksefTokenExpiry = $entity['ksef_token_expiry'];
        $this->ksefSessionReference = $entity['ksef_session_reference'] ?? null;
        $this->ksefEnvironment = $entity['ksef_environment'];
        $this->certPath = $entity['cert_path'] ?? null;
        $this->certFingerprint = $entity['cert_fingerprint'] ?? null;
        $this->authMethod = $entity['auth_method'] ?? 'certificate';
        $this->isActive = $entity['is_active'];
    }

    /**
     * Create a new entity
     */
    public function create($entityData) {
        $entityData = $this->normalizeKeys($entityData);

        $id = $this->db->insert('entities', $entityData);

        if ($id) {
            $this->loadById($id);
            return $id;
        }

        return false;
    }

    /**
     * Update entity
     */
    public function update($entityData) {
        if (!$this->id) {
            return false;
        }

        $entityData = $this->normalizeKeys($entityData);
        $entityData['updated_at'] = date('Y-m-d H:i:s');

        $success = $this->db->update('entities', $entityData, 'id = ?', [$this->id]);

        if ($success) {
            $this->loadById($this->id);
        }

        return $success;
    }

    /**
     * Delete entity
     */
    public function delete() {
        if (!$this->id) {
            return false;
        }

        // Also remove certificate file if exists
        if ($this->certPath && file_exists($this->certPath)) {
            unlink($this->certPath);
        }

        return $this->db->delete('entities', 'id = ?', [$this->id]);
    }

    /**
     * Update KSeF 2.0 session data (token + reference number)
     */
    public function updateKsefSession($token, $sessionReference, $expiry) {
        if (!$this->id) {
            return false;
        }

        $data = [
            'ksef_token' => $token,
            'ksef_session_reference' => $sessionReference,
            'ksef_token_expiry' => $expiry,
            'updated_at' => date('Y-m-d H:i:s')
        ];

        $success = $this->db->update('entities', $data, 'id = ?', [$this->id]);

        if ($success) {
            $this->ksefToken = $token;
            $this->ksefSessionReference = $sessionReference;
            $this->ksefTokenExpiry = $expiry;
        }

        return $success;
    }

    /**
     * Legacy compatibility: Update KSeF token
     */
    public function updateKsefToken($token, $expiry) {
        return $this->updateKsefSession($token, $this->ksefSessionReference, $expiry);
    }

    /**
     * Clear KSeF session data (after session termination)
     */
    public function clearKsefSession() {
        if (!$this->id) {
            return false;
        }

        $data = [
            'ksef_token' => null,
            'ksef_session_reference' => null,
            'ksef_token_expiry' => null,
            'updated_at' => date('Y-m-d H:i:s')
        ];

        $success = $this->db->update('entities', $data, 'id = ?', [$this->id]);

        if ($success) {
            $this->ksefToken = null;
            $this->ksefSessionReference = null;
            $this->ksefTokenExpiry = null;
        }

        return $success;
    }

    /**
     * Update certificate path and fingerprint
     */
    public function updateCertificate($certPath, $fingerprint = null) {
        if (!$this->id) {
            return false;
        }

        $data = [
            'cert_path' => $certPath,
            'cert_fingerprint' => $fingerprint,
            'updated_at' => date('Y-m-d H:i:s')
        ];

        $success = $this->db->update('entities', $data, 'id = ?', [$this->id]);

        if ($success) {
            $this->certPath = $certPath;
            $this->certFingerprint = $fingerprint;
        }

        return $success;
    }

    /**
     * Check if KSeF session is valid and not expired
     */
    public function hasValidKsefToken() {
        if (!$this->ksefToken || !$this->ksefTokenExpiry) {
            return false;
        }

        $now = new DateTime();
        $expiry = new DateTime($this->ksefTokenExpiry);

        return $now < $expiry;
    }

    /**
     * Check if entity has a certificate configured
     */
    public function hasCertificate() {
        return !empty($this->certPath) && file_exists($this->certPath);
    }

    /**
     * Get all entities
     */
    public function getAllEntities($page = 1, $perPage = 20) {
        $offset = ($page - 1) * $perPage;

        $query = "SELECT id, name, tax_id, ksef_identifier, ksef_environment,
                 auth_method, cert_fingerprint, is_active, created_at
                 FROM entities
                 ORDER BY name ASC
                 LIMIT ? OFFSET ?";

        return $this->db->fetchAll($query, [$perPage, $offset]);
    }

    /**
     * Count total entities
     */
    public function countEntities() {
        $query = "SELECT COUNT(*) as count FROM entities";
        $result = $this->db->fetchRow($query);
        return $result ? $result['count'] : 0;
    }

    /**
     * Get entity users with access rights
     */
    public function getEntityUsers() {
        if (!$this->id) {
            return [];
        }

        $query = "SELECT u.id, u.username, u.full_name, u.email, u.role,
                 a.can_view, a.can_download, a.can_export
                 FROM users u
                 JOIN user_entity_access a ON u.id = a.user_id
                 WHERE a.entity_id = ?
                 ORDER BY u.full_name";

        return $this->db->fetchAll($query, [$this->id]);
    }

    /**
     * Normalize array keys from camelCase to snake_case
     */
    private function normalizeKeys($data) {
        $keyMap = [
            'taxId' => 'tax_id',
            'ksefIdentifier' => 'ksef_identifier',
            'ksefToken' => 'ksef_token',
            'ksefTokenExpiry' => 'ksef_token_expiry',
            'ksefSessionReference' => 'ksef_session_reference',
            'ksefEnvironment' => 'ksef_environment',
            'certPath' => 'cert_path',
            'certFingerprint' => 'cert_fingerprint',
            'authMethod' => 'auth_method',
            'isActive' => 'is_active',
        ];

        $result = [];
        foreach ($data as $key => $value) {
            $newKey = $keyMap[$key] ?? $key;
            $result[$newKey] = $value;
        }

        return $result;
    }

    // Getters
    public function getId() { return $this->id; }
    public function getName() { return $this->name; }
    public function getTaxId() { return $this->taxId; }
    public function getKsefIdentifier() { return $this->ksefIdentifier; }
    public function getKsefToken() { return $this->ksefToken; }
    public function getKsefTokenExpiry() { return $this->ksefTokenExpiry; }
    public function getKsefSessionReference() { return $this->ksefSessionReference; }
    public function getKsefEnvironment() { return $this->ksefEnvironment; }
    public function getCertPath() { return $this->certPath; }
    public function getCertFingerprint() { return $this->certFingerprint; }
    public function getAuthMethod() { return $this->authMethod; }
    public function isActive() { return $this->isActive; }

    /**
     * Get KSeF 2.0 API URL based on environment
     */
    public function getKsefApiUrl() {
        switch ($this->ksefEnvironment) {
            case 'prod':
                return KSEF_API_PROD_URL;
            case 'demo':
                return KSEF_API_DEMO_URL;
            case 'test':
                return KSEF_API_TEST_URL;
            default:
                return KSEF_API_PROD_URL;
        }
    }
}
