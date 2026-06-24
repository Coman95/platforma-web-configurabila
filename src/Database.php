<?php

/**
 * Database.php
 * Conexiune SQLite (PDO) implementata ca singleton.
 *
 * Folosire:
 *   $pdo = Database::getConnection();
 *   Database::initSchema();   // creeaza tabelele daca nu exista
 *
 * Motiv singleton: o singura conexiune per request, reutilizata
 * de toate componentele (Router, module booking etc.).
 */
class Database
{
    /** @var PDO|null */
    private static $instance = null;

    /** @var string Calea catre fisierul SQLite */
    private static $dbPath = __DIR__ . '/../database/database.sqlite';

    // Clasa nu se instantiaza din afara.
    private function __construct() {}
    private function __clone() {}

    /**
     * Returneaza conexiunea PDO unica.
     */
    public static function getConnection(): PDO
    {
        if (self::$instance === null) {
            $dir = dirname(self::$dbPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }

            try {
                $pdo = new PDO('sqlite:' . self::$dbPath);
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
                // Activeaza constrangerile de chei externe (implicit OFF in SQLite).
                $pdo->exec('PRAGMA foreign_keys = ON');
                self::$instance = $pdo;
            } catch (PDOException $e) {
                http_response_code(500);
                throw new RuntimeException('Conexiune DB esuata: ' . $e->getMessage());
            }
        }

        return self::$instance;
    }

    /**
     * Creeaza toate tabelele daca nu exista.
     * Idempotent: poate fi apelat la fiecare bootstrap fara efecte secundare.
     */
    public static function initSchema(): void
    {
        $pdo = self::getConnection();

        $pdo->exec('PRAGMA foreign_keys = ON');

        // --- Tabele core ---

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS tenants (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                name       TEXT NOT NULL,
                slug       TEXT NOT NULL UNIQUE,
                email      TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS templates (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                name              TEXT NOT NULL,
                slug              TEXT NOT NULL UNIQUE,
                preview_image_url TEXT,
                demo_url          TEXT,
                fields_schema     TEXT
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS configs (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id   INTEGER NOT NULL,
                template_id INTEGER NOT NULL,
                config_json TEXT NOT NULL,
                created_at  TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at  TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (tenant_id)   REFERENCES tenants(id)   ON DELETE CASCADE,
                FOREIGN KEY (template_id) REFERENCES templates(id)
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS modules (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                name        TEXT NOT NULL,
                slug        TEXT NOT NULL UNIQUE,
                description TEXT,
                price       REAL NOT NULL DEFAULT 0,
                is_active   INTEGER NOT NULL DEFAULT 1
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS tenant_modules (
                tenant_id     INTEGER NOT NULL,
                module_id     INTEGER NOT NULL,
                settings_json TEXT,
                enabled_at    TEXT NOT NULL DEFAULT (datetime('now')),
                PRIMARY KEY (tenant_id, module_id),
                FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
                FOREIGN KEY (module_id) REFERENCES modules(id)
            )
        ");

        // --- Modul booking ---

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS booking_slots (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id    INTEGER NOT NULL,
                date         TEXT NOT NULL,
                start_time   TEXT NOT NULL,
                end_time     TEXT NOT NULL,
                is_available INTEGER NOT NULL DEFAULT 1,
                FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
            )
        ");

        // slot_id UNIQUE -> previne double-booking la nivel DB.
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS bookings (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id    INTEGER NOT NULL,
                slot_id      INTEGER NOT NULL UNIQUE,
                client_name  TEXT NOT NULL,
                client_email TEXT NOT NULL,
                client_phone TEXT,
                status       TEXT NOT NULL DEFAULT 'confirmed',
                created_at   TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
                FOREIGN KEY (slot_id)   REFERENCES booking_slots(id) ON DELETE CASCADE
            )
        ");

        // --- Modul e-commerce ---

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS orders (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id      INTEGER NOT NULL,
                client_name    TEXT NOT NULL,
                client_email   TEXT NOT NULL,
                client_phone   TEXT,
                subtotal       REAL NOT NULL DEFAULT 0,
                discount       REAL NOT NULL DEFAULT 0,
                total          REAL NOT NULL DEFAULT 0,
                discount_label TEXT,
                status         TEXT NOT NULL DEFAULT 'noua',
                created_at     TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS order_items (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                order_id     INTEGER NOT NULL,
                product_name TEXT NOT NULL,
                unit_price   REAL NOT NULL,
                qty          INTEGER NOT NULL,
                line_total   REAL NOT NULL,
                FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
            )
        ");

        // --- Indecsi pentru filtrarea pe tenant (multi-tenant shared-schema) ---
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_configs_tenant     ON configs(tenant_id)');
        $pdo->exec('CREATE INDEX        IF NOT EXISTS idx_slots_tenant_date  ON booking_slots(tenant_id, date)');
        $pdo->exec('CREATE INDEX        IF NOT EXISTS idx_bookings_tenant    ON bookings(tenant_id)');
        $pdo->exec('CREATE INDEX        IF NOT EXISTS idx_tmodules_tenant    ON tenant_modules(tenant_id)');
        $pdo->exec('CREATE INDEX        IF NOT EXISTS idx_orders_tenant_mail ON orders(tenant_id, client_email)');
        $pdo->exec('CREATE INDEX        IF NOT EXISTS idx_oitems_order       ON order_items(order_id)');
    }

    /**
     * Populeaza datele de baza (template-uri + module) o singura data.
     * Util pentru demo: ruleaza la bootstrap, ignora daca exista deja.
     */
    public static function seed(): void
    {
        $pdo = self::getConnection();

        $count = (int) $pdo->query('SELECT COUNT(*) FROM templates')->fetchColumn();
        if ($count === 0) {
            $stmt = $pdo->prepare("
                INSERT INTO templates (name, slug, preview_image_url, demo_url, fields_schema)
                VALUES (:name, :slug, :preview, :demo, :schema)
            ");
            $templates = [
                ['Dimension',  'dimension',  'https://html5up.net/dimension'],
                ['Ethereal',   'ethereal',   'https://html5up.net/ethereal'],
                ['Hyperspace', 'hyperspace', 'https://html5up.net/hyperspace'],
                ['Stellar',    'stellar',    'https://html5up.net/stellar'],
            ];
            foreach ($templates as [$name, $slug, $demo]) {
                $stmt->execute([
                    ':name'    => $name,
                    ':slug'    => $slug,
                    ':preview' => 'https://html5up.net/uploads/images/' . $slug . '.jpg',
                    ':demo'    => $demo,
                    ':schema'  => null,
                ]);
            }
        }

        $count = (int) $pdo->query('SELECT COUNT(*) FROM modules')->fetchColumn();
        if ($count === 0) {
            $stmt = $pdo->prepare("
                INSERT INTO modules (name, slug, description, price, is_active)
                VALUES (:name, :slug, :desc, :price, :active)
            ");
            $stmt->execute([
                ':name'   => 'Programari (booking)',
                ':slug'   => 'booking',
                ':desc'   => 'Sistem de rezervari online cu prevenire double-booking.',
                ':price'  => 100,
                ':active' => 1,
            ]);
            $stmt->execute([
                ':name'   => 'Magazin online (e-commerce)',
                ':slug'   => 'ecommerce',
                ':desc'   => 'Catalog de produse, cos de cumparaturi, comanda pe email si reguli de discount configurabile.',
                ':price'  => 150,
                ':active' => 1,
            ]);
        }
    }
}
