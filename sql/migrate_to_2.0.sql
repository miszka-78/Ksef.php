-- KSeF 2.0 Migration Script
-- Run this if upgrading from KSeF 1.x schema

-- Add KSeF 2.0 session reference to entities
ALTER TABLE entities ADD COLUMN IF NOT EXISTS ksef_session_reference VARCHAR(255);

-- Add certificate-based authentication columns
ALTER TABLE entities ADD COLUMN IF NOT EXISTS cert_path VARCHAR(500);
ALTER TABLE entities ADD COLUMN IF NOT EXISTS cert_fingerprint VARCHAR(100);
ALTER TABLE entities ADD COLUMN IF NOT EXISTS auth_method VARCHAR(20) NOT NULL DEFAULT 'certificate';

-- Change default environment to production
ALTER TABLE entities ALTER COLUMN ksef_environment SET DEFAULT 'prod';

-- Add unique constraint on tax_id + environment
ALTER TABLE entities ADD CONSTRAINT IF NOT EXISTS entities_tax_env_unique UNIQUE (tax_id, ksef_environment);

-- Add can_send permission to user_entity_access
ALTER TABLE user_entity_access ADD COLUMN IF NOT EXISTS can_send BOOLEAN NOT NULL DEFAULT false;

-- Add KSeF 2.0 sending columns to invoices
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS send_status VARCHAR(30) DEFAULT 'not_sent';
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS element_reference_number VARCHAR(255);
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS acquisition_timestamp TIMESTAMP WITH TIME ZONE;

-- Create KSeF session log table
CREATE TABLE IF NOT EXISTS ksef_sessions (
    id SERIAL PRIMARY KEY,
    entity_id INTEGER NOT NULL REFERENCES entities(id) ON DELETE CASCADE,
    user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
    session_reference VARCHAR(255) NOT NULL,
    session_token TEXT,
    auth_method VARCHAR(20) NOT NULL DEFAULT 'certificate',
    started_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    terminated_at TIMESTAMP WITH TIME ZONE,
    invoices_sent INTEGER DEFAULT 0,
    invoices_received INTEGER DEFAULT 0,
    upo_reference VARCHAR(255),
    status VARCHAR(20) NOT NULL DEFAULT 'active'
);

-- Create UPO storage table
CREATE TABLE IF NOT EXISTS ksef_upo (
    id SERIAL PRIMARY KEY,
    entity_id INTEGER NOT NULL REFERENCES entities(id) ON DELETE CASCADE,
    session_reference VARCHAR(255) NOT NULL,
    upo_content TEXT NOT NULL,
    upo_reference VARCHAR(255),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- New indexes
CREATE INDEX IF NOT EXISTS idx_invoices_send_status ON invoices(send_status);
CREATE INDEX IF NOT EXISTS idx_ksef_sessions_entity_id ON ksef_sessions(entity_id);
CREATE INDEX IF NOT EXISTS idx_ksef_sessions_status ON ksef_sessions(status);
CREATE INDEX IF NOT EXISTS idx_ksef_upo_entity_id ON ksef_upo(entity_id);

-- Update existing entities default environment to prod
-- UPDATE entities SET ksef_environment = 'prod' WHERE ksef_environment = 'test';

-- Mark existing invoices as received (they were fetched, not sent)
UPDATE invoices SET send_status = 'received' WHERE send_status IS NULL OR send_status = 'not_sent';
