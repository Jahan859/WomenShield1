
-- =====================================================
-- WOMEN SHIELD
-- COMPLETE DATABASE SCHEMA
-- Database: women_shield
-- =====================================================

CREATE DATABASE IF NOT EXISTS women_shield
CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

USE women_shield;


-- =====================================================
-- 1. USERS
-- =====================================================

CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100),
    email VARCHAR(190) UNIQUE,
    password VARCHAR(255),
    role VARCHAR(20) DEFAULT 'user',
    active BOOLEAN DEFAULT TRUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =====================================================
-- 2. TRUSTED CONTACTS
-- =====================================================

CREATE TABLE IF NOT EXISTS contacts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    name VARCHAR(100),
    email VARCHAR(190),
    INDEX idx_contacts_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =====================================================
-- 3. INCIDENT REPORTS
-- =====================================================

CREATE TABLE IF NOT EXISTS incidents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    description TEXT,
    category VARCHAR(50),
    severity INT,
    occurred DATETIME,
    area VARCHAR(150),
    lat DOUBLE,
    lng DOUBLE,
    score INT,
    reason TEXT,
    status VARCHAR(20) DEFAULT 'pending',
    image MEDIUMBLOB,
    mime VARCHAR(50),

    INDEX idx_incidents_user (user_id),
    INDEX idx_incidents_status (status),
    INDEX idx_incidents_location (lat, lng)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =====================================================
-- 4. INCIDENT EDIT HISTORY
-- =====================================================

CREATE TABLE IF NOT EXISTS incident_edit_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    incident_id INT NOT NULL,
    user_id INT NOT NULL,

    old_description TEXT,
    old_category VARCHAR(50),
    old_severity INT,
    old_occurred DATETIME,
    old_area VARCHAR(150),

    edited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_edit_incident (incident_id),
    INDEX idx_edit_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =====================================================
-- 5. TRUSTED JOURNEYS
-- =====================================================

CREATE TABLE IF NOT EXISTS journeys (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    destination VARCHAR(200),
    deadline DATETIME,
    token VARCHAR(64),
    lat DOUBLE,
    lng DOUBLE,
    status VARCHAR(20) DEFAULT 'active',

    INDEX idx_journeys_user (user_id),
    INDEX idx_journeys_status (status),
    INDEX idx_journeys_token (token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =====================================================
-- 6. SOS TRACKING SESSIONS
-- =====================================================

CREATE TABLE IF NOT EXISTS sos_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    token VARCHAR(64) NOT NULL UNIQUE,
    status VARCHAR(20) DEFAULT 'active',
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen DATETIME DEFAULT NULL,

    INDEX idx_sos_user (user_id),
    INDEX idx_sos_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =====================================================
-- 7. SOS LIVE LOCATION HISTORY
-- =====================================================

CREATE TABLE IF NOT EXISTS sos_locations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_id INT NOT NULL,
    lat DOUBLE NOT NULL,
    lng DOUBLE NOT NULL,
    accuracy DOUBLE DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_sos_locations_session (session_id),
    INDEX idx_sos_locations_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =====================================================
-- 8. AUDIT LOGS
-- =====================================================

CREATE TABLE IF NOT EXISTS logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    event VARCHAR(200),
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_logs_user (user_id),
    INDEX idx_logs_created (created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =====================================================
-- 9. SYSTEM SETTINGS
-- =====================================================

CREATE TABLE IF NOT EXISTS settings (
    name VARCHAR(50) PRIMARY KEY,
    value VARCHAR(255)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


INSERT IGNORE INTO settings (name, value)
VALUES
('retention_days', '365');


-- =====================================================
-- 10. DEFAULT ADMIN ACCOUNT
-- =====================================================

INSERT INTO users (name, email, password, role, active)

VALUES (
    'Administrator',
    'admin@womenshield.com',
    '$2y$10$DasopWBv7KOIY5TX1i/74.AzjPyexYD9BW1w6DL49x15SziuWfuaq',
    'admin',
    1
)

ON DUPLICATE KEY UPDATE
    password = VALUES(password),
    role = 'admin',
    active = 1;


-- =====================================================
-- DATABASE SETUP COMPLETED
-- =====================================================
