<?php
/**
 * Database Migration Runner
 * Tracks and executes sequential migrations in database/migrations/.
 * Can be run via CLI (`php database/migrate.php`) or called via run_pending_migrations($conn).
 */

function run_pending_migrations($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS `migrations` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `migration` VARCHAR(255) NOT NULL UNIQUE,
        `batch` INT NOT NULL DEFAULT 1,
        `applied_at` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");

    $applied = [];
    $res = $conn->query("SELECT migration FROM migrations");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $applied[$row['migration']] = true;
        }
    }

    $batch_res = $conn->query("SELECT IFNULL(MAX(batch), 0) as max_batch FROM migrations");
    $next_batch = (int)($batch_res ? $batch_res->fetch_assoc()['max_batch'] : 0) + 1;

    $dir = __DIR__ . '/migrations';
    if (!is_dir($dir)) {
        return ['applied' => [], 'errors' => []];
    }

    $files = glob($dir . '/*.php');
    sort($files);

    $newly_applied = [];
    $errors = [];

    foreach ($files as $file) {
        $name = basename($file, '.php');
        if (isset($applied[$name])) {
            continue;
        }

        try {
            $migration_fn = require $file;
            if (is_callable($migration_fn)) {
                $migration_fn($conn);
            }
            $stmt = $conn->prepare("INSERT INTO migrations (migration, batch) VALUES (?, ?)");
            $stmt->bind_param("si", $name, $next_batch);
            $stmt->execute();
            $newly_applied[] = $name;
        } catch (Throwable $e) {
            $errors[] = $name . ': ' . $e->getMessage();
            break;
        }
    }

    return ['applied' => $newly_applied, 'errors' => $errors];
}

// Helper for safe column addition in migrations
function migration_column_exists($conn, $table, $column) {
    $table_safe = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $col_safe = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `$table_safe` LIKE '$col_safe'");
    return $res && $res->num_rows > 0;
}

if (php_sapi_name() === 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    require_once __DIR__ . '/../config/database.php';
    $result = run_pending_migrations($conn);
    if (!empty($result['errors'])) {
        fwrite(STDERR, "Migration errors:\n" . implode("\n", $result['errors']) . "\n");
        exit(1);
    }
    if (empty($result['applied'])) {
        echo "No pending migrations. Database is up to date.\n";
    } else {
        echo "Applied migrations:\n- " . implode("\n- ", $result['applied']) . "\n";
    }
}
