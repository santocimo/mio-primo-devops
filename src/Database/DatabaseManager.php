<?php
/**
 * Database Connection Manager
 * 
 * Singleton PDO connection with proper error handling
 * and configuration from environment variables.
 */

namespace App\Database;

use PDO;
use PDOException;
use App\Logger\Logger;

class DatabaseManager {
    private static $instance = null;
    private $pdo = null;

    private function __construct() {
        $this->connect();
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getConnection() {
        return $this->pdo;
    }

    public static function normalizeProviderType(?string $providerType): string {
        $normalized = strtolower(trim((string)($providerType ?? 'internal')));
        return in_array($normalized, ['internal', 'external'], true) ? $normalized : 'internal';
    }

    public static function canAccessGymResource(?int $userGymId, int $resourceGymId, bool $isAdmin = false): bool {
        if ($isAdmin) {
            return true;
        }
        return $userGymId !== null && $userGymId > 0 && (int)$resourceGymId === (int)$userGymId;
    }

    private function connect() {
        try {
            $host = getenv('DB_HOST') ?: 'localhost';
            $port = getenv('DB_PORT') ?: 3306;
            $database = getenv('DB_NAME');
            $username = getenv('DB_USER');
            $password = getenv('DB_PASSWORD');

            if (!$database || !$username) {
                throw new PDOException('Database credentials not configured');
            }

            $dsn = "mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4";

            $this->pdo = new PDO($dsn, $username, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $this->pdo->exec("SET time_zone = '+00:00'");

            // Initialize schema
            $this->initializeSchema();

        } catch (PDOException $e) {
            $logger = Logger::getInstance();
            $logger->error('Database connection failed', ['error' => $e->getMessage()]);
            throw $e;
        }
    }

    private function initializeSchema() {
        try {
            $this->ensureGymsSchema();
            $this->ensureGymCategory();
            $this->ensureVisitorSchema();
            $this->ensureUsersSchema();
            $this->ensureGymSubscriptionsSchema();
            $this->ensureServiceSchema();
            $this->ensureAppointmentSchema();
            $this->ensureSettingsSchema();
            $this->ensureSubscriptionPaymentsSchema();
            $this->ensureAdminAuditSchema();
            $this->ensureComuniSchema();
        } catch (Exception $e) {
            $logger = Logger::getInstance();
            $logger->warning('Schema initialization warning', ['error' => $e->getMessage()]);
        }
    }

    private function ensureVisitorSchema() {
        // visitatori table used by legacy web UI and API
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS visitatori (
              id INT AUTO_INCREMENT PRIMARY KEY,
              nome VARCHAR(150) NOT NULL,
              cognome VARCHAR(150) NOT NULL,
              codice_fiscale VARCHAR(16) DEFAULT NULL,
              data_nascita DATE DEFAULT NULL,
              luogo_nascita VARCHAR(150) DEFAULT NULL,
              indirizzo VARCHAR(255) DEFAULT NULL,
              recapito VARCHAR(100) DEFAULT NULL,
              sesso CHAR(1) DEFAULT NULL,
              gym_id INT NOT NULL DEFAULT 1,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY ux_visitatori_gym_cf (gym_id, codice_fiscale),
              INDEX idx_visitatori_gym (gym_id)
            ) ENGINE=InnoDB CHARSET=utf8mb4"
        );
    }

    private function ensureGymsSchema() {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS gyms (
              id INT AUTO_INCREMENT PRIMARY KEY,
              name VARCHAR(255) NOT NULL,
              slug VARCHAR(100) NOT NULL UNIQUE,
              category VARCHAR(50) NOT NULL DEFAULT 'gym',
              settings JSON DEFAULT NULL,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )"
        );

        // No longer auto-create Default Gym - all gyms must be created explicitly
        // $this->pdo->exec(
        //     "INSERT INTO gyms (name, slug, category)
        //      SELECT 'Default Gym', 'default', 'gym'
        //      WHERE NOT EXISTS (SELECT 1 FROM gyms WHERE slug = 'default')"
        // );
    }

    private function ensureGymSubscriptionsSchema() {
        $gymColumns = $this->pdo->query("SHOW COLUMNS FROM gyms")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('billing_owner_user_id', $gymColumns, true)) {
            $this->pdo->exec('ALTER TABLE gyms ADD COLUMN billing_owner_user_id INT NULL');
        }
        // I backfill girano a ogni richiesta: eseguirli solo se serve evita scansioni e blocchi inutili
        $needsOwnerBackfill = $this->pdo->query(
            "SELECT 1 FROM gyms g
             WHERE g.billing_owner_user_id IS NULL
               AND EXISTS (SELECT 1 FROM users u WHERE u.gym_id = g.id AND LOWER(u.role) IN ('operatore', 'operator'))
             LIMIT 1"
        )->fetchColumn() !== false;
        if ($needsOwnerBackfill) {
            $this->pdo->exec(
                "UPDATE gyms g
                 JOIN (
                   SELECT gym_id, MIN(id) AS owner_id
                   FROM users
                   WHERE gym_id IS NOT NULL AND LOWER(role) IN ('operatore', 'operator')
                   GROUP BY gym_id
                 ) owners ON owners.gym_id = g.id
                 SET g.billing_owner_user_id = owners.owner_id
                 WHERE g.billing_owner_user_id IS NULL"
            );
        }
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS gym_subscriptions (
              gym_id INT PRIMARY KEY,
              trial_start_date DATETIME NULL,
              status VARCHAR(20) NOT NULL DEFAULT 'trial',
              plan VARCHAR(20) NULL,
              provider VARCHAR(20) NULL,
              provider_subscription_id VARCHAR(255) NULL,
              provider_customer_id VARCHAR(255) NULL,
              current_period_end DATETIME NULL,
              cancel_at_period_end TINYINT(1) NOT NULL DEFAULT 0,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_gym_subscription_provider_id (provider, provider_subscription_id),
              CONSTRAINT fk_gym_subscription_gym FOREIGN KEY (gym_id) REFERENCES gyms(id) ON DELETE CASCADE
            ) ENGINE=InnoDB CHARSET=utf8mb4"
        );
        $needsSubscriptionBackfill = $this->pdo->query(
            "SELECT 1 FROM gyms g LEFT JOIN gym_subscriptions s ON s.gym_id = g.id WHERE s.gym_id IS NULL LIMIT 1"
        )->fetchColumn() !== false;
        if (!$needsSubscriptionBackfill) {
            return;
        }
        $this->pdo->exec(
            "INSERT INTO gym_subscriptions (gym_id, trial_start_date, status, plan, current_period_end)
             SELECT g.id,
                    COALESCE(MIN(u.trial_start_date), g.created_at),
                    CASE
                      WHEN MAX(CASE WHEN u.subscription_status = 'active'
                                     AND (u.subscription_expires_at IS NULL OR u.subscription_expires_at > NOW())
                                    THEN 1 ELSE 0 END) = 1 THEN 'active'
                      WHEN COALESCE(MIN(u.trial_start_date), g.created_at) > DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 'trial'
                      ELSE 'expired'
                    END,
                    MAX(CASE WHEN u.subscription_status = 'active' THEN u.subscription_plan ELSE NULL END),
                    MAX(CASE WHEN u.subscription_status = 'active' THEN u.subscription_expires_at ELSE NULL END)
             FROM gyms g
             LEFT JOIN users u ON u.gym_id = g.id
             GROUP BY g.id, g.created_at
             ON DUPLICATE KEY UPDATE gym_id = VALUES(gym_id)"
        );
    }

    private function ensureGymCategory() {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS 
             WHERE table_schema = DATABASE() 
             AND table_name = 'gyms' 
             AND column_name = 'category'"
        );
        $stmt->execute();
        if (!(bool)$stmt->fetchColumn()) {
            $this->pdo->exec("ALTER TABLE gyms ADD COLUMN category VARCHAR(50) NOT NULL DEFAULT 'gym'");
        }
    }

    private function ensureUsersSchema() {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS users (
              id INT AUTO_INCREMENT PRIMARY KEY,
              name VARCHAR(150) NOT NULL,
              email VARCHAR(150) NOT NULL UNIQUE,
              username VARCHAR(50) NOT NULL UNIQUE,
              password_hash VARCHAR(255) NOT NULL,
              role VARCHAR(50) NOT NULL DEFAULT 'ADMIN',
              gym_id INT NULL DEFAULT 1,
              tax_code VARCHAR(16) DEFAULT NULL,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )"
        );

        $userColumns = $this->pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
        // Senza indice su gym_id le query FOR UPDATE/DELETE bloccano tutta la tabella e causano deadlock
        if (!$this->pdo->query("SHOW INDEX FROM users WHERE Key_name = 'idx_users_gym'")->fetch()) {
            $this->pdo->exec('ALTER TABLE users ADD INDEX idx_users_gym (gym_id)');
        }
        $gymIdColumn = $this->pdo->query("SHOW COLUMNS FROM users LIKE 'gym_id'")->fetch(PDO::FETCH_ASSOC);
        if ($gymIdColumn && $gymIdColumn['Null'] === 'NO') {
            $this->pdo->exec('ALTER TABLE users MODIFY gym_id INT NULL DEFAULT 1');
        }
        if (!in_array('name', $userColumns, true)) {
            $this->pdo->exec("ALTER TABLE users ADD COLUMN name VARCHAR(150) NOT NULL DEFAULT ''");
        }
        if (!in_array('email', $userColumns, true)) {
            $this->pdo->exec("ALTER TABLE users ADD COLUMN email VARCHAR(150) NOT NULL DEFAULT ''");
        }

        $needsTrialBackfill = !in_array('trial_start_date', $userColumns, true);
        if ($needsTrialBackfill) {
            $this->pdo->exec("ALTER TABLE users ADD COLUMN trial_start_date DATETIME NULL");
        }
        if (!in_array('subscription_status', $userColumns, true)) {
            $this->pdo->exec("ALTER TABLE users ADD COLUMN subscription_status VARCHAR(20) NULL");
        }
        if (!in_array('subscription_plan', $userColumns, true)) {
            $this->pdo->exec("ALTER TABLE users ADD COLUMN subscription_plan VARCHAR(50) NULL");
        }
        if (!in_array('subscription_expires_at', $userColumns, true)) {
            $this->pdo->exec("ALTER TABLE users ADD COLUMN subscription_expires_at DATETIME NULL");
        }
        if ($needsTrialBackfill) {
            // Operatori già esistenti: la settimana di prova parte dal momento dell'aggiornamento
            $this->pdo->exec(
                "UPDATE users SET trial_start_date = NOW(), subscription_status = 'trial'
                 WHERE LOWER(role) = 'operatore'"
            );
        }

        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ? LIMIT 1");
        $stmt->execute(['admin']);
        if ((int)$stmt->fetchColumn() === 0) {
            $initialPassword = getenv('ADMIN_INITIAL_PASSWORD') ?: '';
            if (strlen($initialPassword) < 12) {
                Logger::getInstance()->warning('Administrator not provisioned: set ADMIN_INITIAL_PASSWORD to at least 12 characters');
            } else {
                $adminPasswordHash = password_hash($initialPassword, PASSWORD_DEFAULT);
                $insert = $this->pdo->prepare(
                    "INSERT INTO users (name, email, username, password_hash, role, gym_id)
                     VALUES (?, ?, ?, ?, ?, ?)"
                );
                $insert->execute([
                    'Administrator',
                    'admin@system.local',
                    'admin',
                    $adminPasswordHash,
                    'ADMIN',
                    null,
                ]);
            }
        } else {
            $this->pdo->prepare(
                "UPDATE users SET name = COALESCE(NULLIF(name, ''), ?), email = COALESCE(NULLIF(email, ''), ?) WHERE username = ?"
            )->execute(['Administrator', 'admin@system.local', 'admin']);
        }
    }

    private function ensureServiceSchema() {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS services (
              id INT AUTO_INCREMENT PRIMARY KEY,
              gym_id INT NOT NULL,
              name VARCHAR(150) NOT NULL,
              slug VARCHAR(100) NOT NULL,
              category VARCHAR(50) NOT NULL DEFAULT 'class',
              description TEXT DEFAULT NULL,
              provider_name VARCHAR(150) DEFAULT NULL,
              provider_type VARCHAR(30) NOT NULL DEFAULT 'internal',
              duration_minutes INT NOT NULL DEFAULT 60,
              capacity INT NOT NULL DEFAULT 10,
              price DECIMAL(10,2) DEFAULT NULL,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY (gym_id, slug),
              FOREIGN KEY (gym_id) REFERENCES gyms(id) ON DELETE CASCADE
            )"
        );

        $serviceColumns = $this->pdo->query("SHOW COLUMNS FROM services")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('provider_name', $serviceColumns, true)) {
            $this->pdo->exec("ALTER TABLE services ADD COLUMN provider_name VARCHAR(150) DEFAULT NULL");
        }
        if (!in_array('provider_type', $serviceColumns, true)) {
            $this->pdo->exec("ALTER TABLE services ADD COLUMN provider_type VARCHAR(30) NOT NULL DEFAULT 'internal'");
        }
    }

    private function ensureAppointmentSchema() {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS appointments (
              id INT AUTO_INCREMENT PRIMARY KEY,
              service_id INT NOT NULL,
              contact_id INT DEFAULT NULL,
              customer_name VARCHAR(150) NOT NULL,
              customer_email VARCHAR(150) DEFAULT NULL,
              scheduled_at DATETIME NOT NULL,
              scheduled_timezone VARCHAR(64) DEFAULT NULL,
              status VARCHAR(30) NOT NULL DEFAULT 'pending',
              notes TEXT DEFAULT NULL,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              INDEX idx_appointments_contact_id (contact_id),
              FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE
            )"
        );

        $columns = $this->pdo->query("SHOW COLUMNS FROM appointments")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('contact_id', $columns, true)) {
            $this->pdo->exec("ALTER TABLE appointments ADD COLUMN contact_id INT DEFAULT NULL, ADD INDEX idx_appointments_contact_id (contact_id)");
        }
        if (!in_array('scheduled_timezone', $columns, true)) {
            $this->pdo->exec("ALTER TABLE appointments ADD COLUMN scheduled_timezone VARCHAR(64) DEFAULT NULL AFTER scheduled_at");
        }
    }

    private function ensureSettingsSchema() {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS app_settings (
              id INT AUTO_INCREMENT PRIMARY KEY,
              setting_key VARCHAR(100) NOT NULL UNIQUE,
              setting_value TEXT NOT NULL,
              updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )"
        );
    }

    private function ensureSubscriptionPaymentsSchema() {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS subscription_payments (
              id INT AUTO_INCREMENT PRIMARY KEY,
              provider VARCHAR(20) NOT NULL,
              provider_payment_id VARCHAR(255) NOT NULL,
              user_id INT NULL,
              gym_id INT NULL,
              plan VARCHAR(20) NOT NULL,
              amount_minor INT UNSIGNED NOT NULL,
              currency CHAR(3) NOT NULL,
              paid_at DATETIME NOT NULL,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_subscription_payment_provider_id (provider, provider_payment_id),
              INDEX idx_subscription_payments_user (user_id)
            ) ENGINE=InnoDB CHARSET=utf8mb4"
        );

        $columns = $this->pdo->query("SHOW COLUMNS FROM subscription_payments")->fetchAll(PDO::FETCH_ASSOC);
        $hasGymId = false;
        foreach ($columns as $column) {
            if ($column['Field'] === 'gym_id') {
                $hasGymId = true;
            }
            if ($column['Field'] === 'user_id' && strtoupper((string)$column['Null']) !== 'YES') {
                $this->pdo->exec('ALTER TABLE subscription_payments MODIFY COLUMN user_id INT NULL');
            }
        }
        if (!$hasGymId) {
            $this->pdo->exec('ALTER TABLE subscription_payments ADD COLUMN gym_id INT NULL AFTER user_id');
            $this->pdo->exec(
                'UPDATE subscription_payments p JOIN users u ON u.id = p.user_id
                 SET p.gym_id = u.gym_id WHERE p.gym_id IS NULL'
            );
        }
    }

    private function ensureAdminAuditSchema() {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS admin_audit_log (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              actor_user_id INT NOT NULL,
              actor_role VARCHAR(32) NOT NULL,
              action VARCHAR(16) NOT NULL,
              resource_type VARCHAR(32) NOT NULL,
              resource_id BIGINT UNSIGNED NULL,
              gym_id INT UNSIGNED NULL,
              response_status SMALLINT UNSIGNED NULL,
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              completed_at DATETIME NULL,
              INDEX idx_admin_audit_created (created_at, id),
              INDEX idx_admin_audit_actor (actor_user_id, created_at),
              INDEX idx_admin_audit_resource (resource_type, resource_id, created_at),
              INDEX idx_admin_audit_gym (gym_id, created_at)
            ) ENGINE=InnoDB CHARSET=utf8mb4"
        );
    }

    private function ensureComuniSchema() {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS comuni (
              id INT AUTO_INCREMENT PRIMARY KEY,
              nome VARCHAR(100),
              provincia CHAR(2),
              codice_catastale CHAR(4),
              INDEX (nome)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        if ($this->pdo->query('SELECT 1 FROM comuni LIMIT 1')->fetchColumn() !== false) {
            return;
        }

        $source = dirname(__DIR__, 2) . '/comuni.json';
        if (!is_readable($source)) {
            Logger::getInstance()->warning('Comuni table is empty and comuni.json is not readable');
            return;
        }

        // Il lock evita doppi caricamenti se più richieste trovano la tabella vuota contemporaneamente
        $lock = $this->pdo->query("SELECT GET_LOCK('seed_comuni', 30)")->fetchColumn();
        if ((int)$lock !== 1) {
            return;
        }
        try {
            if ($this->pdo->query('SELECT 1 FROM comuni LIMIT 1')->fetchColumn() !== false) {
                return;
            }
            $comuni = json_decode((string)file_get_contents($source), true);
            if (!is_array($comuni)) {
                throw new \RuntimeException('comuni.json is not valid');
            }
            $insert = $this->pdo->prepare('INSERT INTO comuni (nome, provincia, codice_catastale) VALUES (?, ?, ?)');
            $this->pdo->beginTransaction();
            foreach ($comuni as $comune) {
                if (empty($comune['nome']) || empty($comune['sigla']) || empty($comune['codiceCatastale'])) {
                    continue;
                }
                $insert->execute([mb_strtoupper($comune['nome']), $comune['sigla'], $comune['codiceCatastale']]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            Logger::getInstance()->warning('Comuni seeding failed', ['error' => $e->getMessage()]);
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('seed_comuni')")->fetchColumn();
        }
    }
}
