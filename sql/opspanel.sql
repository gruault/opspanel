CREATE DATABASE IF NOT EXISTS opspanel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE opspanel;
CREATE TABLE IF NOT EXISTS roles (id TINYINT UNSIGNED PRIMARY KEY, name VARCHAR(32) NOT NULL UNIQUE);
INSERT INTO roles(id,name) VALUES (1,'Administrateur'),(2,'Alternant'),(3,'Utilisateur') ON DUPLICATE KEY UPDATE name=VALUES(name);
CREATE TABLE IF NOT EXISTS users (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 login VARCHAR(64) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL,
 role_id TINYINT UNSIGNED NOT NULL,
 linux_login VARCHAR(32) DEFAULT NULL,
 active BOOLEAN NOT NULL DEFAULT TRUE,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(role_id) REFERENCES roles(id)
);
CREATE TABLE IF NOT EXISTS audit_log (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 actor_id BIGINT UNSIGNED NULL,
 actor_login VARCHAR(64) NOT NULL,
 action VARCHAR(80) NOT NULL,
 target VARCHAR(128) NULL,
 result VARCHAR(16) NOT NULL,
 ip_address VARCHAR(45) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_audit_date(created_at), INDEX idx_audit_actor(actor_login), INDEX idx_audit_action(action), INDEX idx_audit_result(result)
);
-- Créer le compte SQL et ses GRANT séparément avec un secret local, jamais dans ce fichier.
