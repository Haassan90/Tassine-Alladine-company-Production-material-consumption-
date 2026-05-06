<?php
/**
 * CRON JOB for Production Auto-Update
 * Run every minute: * * * * * php /path/to/cron_update.php
 * 
 * FINAL VERSION 4.0
 * - Uses last_cron_updated (separate from last_updated)
 * - Operator qty changes do NOT affect CRON timing
 * - All speeds work correctly (fast/slow machines)
 * - 65s elapsed cap prevents over-counting on delays
 */

date_default_timezone_set('Asia/Riyadh');

require_once 'config.php';

set_time_limit(300);

// ============================================================
// ✅ DATABASE LOCK — Hostinger par file lock reliable nahi
// MySQL GET_LOCK: sirf ek process chal sakti hai ek waqt mein
// ============================================================
$lockAcquired = false;
try {
    $lockResult = $pdo->query("SELECT GET_LOCK('cron_prod_lock', 0) AS locked")->fetch();
    if (!$lockResult || !$lockResult['locked']) {
        error_log("⏰ CRON: Already running (DB lock held), skipping.");
        exit;
    }
    $lockAcquired = true;
} catch (Exception $e) {
    // Fallback: file lock
    $lockFile = __DIR__ . '/cron_running.lock';
    if (file_exists($lockFile)) {
        $lockTime = file_get_contents($lockFile);
        if (time() - (int)$lockTime < 50) {
            error_log("⏰ CRON: Already running (file lock), skipping.");
            exit;
        }
        unlink($lockFile);
    }
    file_put_contents($lockFile, time());
}

$startTime = microtime(true);
error_log("🧠 CRON: Starting at " . date('Y-m-d H:i:s'));

try {
    // ✅ Ensure columns exist (MySQL 5.7+ safe)
    try {
        // FIX: produced_qty must be DECIMAL to store 0.44, 0.73 etc for slow machines
        // Only run MODIFY if column type is not already DECIMAL (check once, not every minute)
        $colType = $pdo->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='machines' AND COLUMN_NAME='produced_qty'")->fetchColumn();
        if ($colType && strtolower($colType) !== 'decimal') {
            $pdo->exec("ALTER TABLE machines MODIFY COLUMN produced_qty DECIMAL(10,3) DEFAULT 0");
        }

        // last_cron_updated: separate from last_updated (browser/operator changes)
        // CRON uses THIS for its skip logic - operator adjustments don't interfere
        if (!$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='machines' AND COLUMN_NAME='last_cron_updated'")->fetchColumn())
            $pdo->exec("ALTER TABLE machines ADD COLUMN last_cron_updated DATETIME DEFAULT NULL");

        if (!$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='machines' AND COLUMN_NAME='last_updated_by'")->fetchColumn())
            $pdo->exec("ALTER TABLE machines ADD COLUMN last_updated_by VARCHAR(20) DEFAULT 'browser'");

        if (!$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='machines' AND COLUMN_NAME='current_customer'")->fetchColumn())
            $pdo->exec("ALTER TABLE machines ADD COLUMN current_customer VARCHAR(200) NULL");

        if (!$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='machines' AND COLUMN_NAME='version'")->fetchColumn())
            $pdo->exec("ALTER TABLE machines ADD COLUMN version INT DEFAULT 1");

    } catch (Exception $e) { /* ignore */ }

    // Fetch all running machines
    $stmt = $pdo->query("
        SELECT m.*, l.name as location_name
        FROM machines m
        LEFT JOIN locations l ON m.location_id = l.id
        WHERE m.status = 'running'
    ");
    $machines = $stmt->fetchAll();

    $runningCount = count($machines);
    if ($runningCount === 0) {
        error_log("🧠 CRON: No running machines.");
        if ($lockAcquired) {
            try { $pdo->query("SELECT RELEASE_LOCK('cron_prod_lock')"); } catch(Exception $e) {}
        } elseif (isset($lockFile) && file_exists($lockFile)) { unlink($lockFile); }
        exit;
    }
    error_log("🧠 CRON: Found $runningCount running machines.");

    $updatedCount = 0; $completedCount = 0;
    $skippedCount = 0; $versionMismatches = 0; $errorCount = 0;

    foreach ($machines as $machine) {
        $machineId = $machine['machine_id'];

        try {
            $now = time();

            // ✅ KEY FIX: Use last_cron_updated for CRON skip logic
            // This is ONLY updated by CRON itself — operator/browser changes don't affect it
            // If never set, use machine start time (last_updated) as fallback
            $lastCronTime = $machine['last_cron_updated']
                ? strtotime($machine['last_cron_updated'])
                : strtotime($machine['last_updated'] ?? $machine['created_at']);

            $elapsedSinceCron = $now - $lastCronTime;

            // Skip if CRON updated this machine less than 55s ago
            if ($elapsedSinceCron < 55) {
                error_log("⏭️ CRON: $machineId cron-updated {$elapsedSinceCron}s ago, skipping");
                $skippedCount++;
                continue;
            }

            // ✅ ANTI-DOUBLE FIX: elapsed HAMESHA exactly 60s
            // Chahe last_cron_updated NULL ho, chahe cron late ho
            // Kabhi bhi 60s se zyada increment nahi hoga
            // Yeh double quantity ka root cause fix karta hai
            $elapsedSeconds = 60;

            $currentQty     = floatval($machine['produced_qty']  ?? 0);
            $targetQty      = floatval($machine['target_qty']     ?? 0);
            $speed          = floatval($machine['current_speed']  ?? 2.5);
            $currentVersion = intval($machine['version']          ?? 1);

            if ($speed <= 0) $speed = 2.5;

            // Already at target
            if ($targetQty > 0 && $currentQty >= $targetQty) {
                $skippedCount++;
                continue;
            }
            $increment = $speed * ($elapsedSeconds / 60.0);
            $newQty         = $currentQty + $increment;

            if ($targetQty > 0 && $newQty > $targetQty) $newQty = $targetQty;
            if ($newQty < 0) $newQty = 0;

            if (abs($newQty - $currentQty) < 0.001) {
                $skippedCount++;
                continue;
            }

            // Transaction with version check
            $pdo->beginTransaction();

            $updateStmt = $pdo->prepare("
                UPDATE machines SET
                    produced_qty      = ?,
                    last_updated      = NOW(),
                    last_cron_updated = NOW(),
                    last_updated_by   = 'cron',
                    version           = version + 1
                WHERE machine_id = ?
                AND   status     = 'running'
                AND   version    = ?
            ");
            $updateStmt->execute([$newQty, $machineId, $currentVersion]);

            if ($updateStmt->rowCount() === 0) {
                $pdo->rollBack();
                error_log("⏭️ CRON: Version mismatch for $machineId (v$currentVersion)");
                $versionMismatches++;
                $skippedCount++;
                continue;
            }

            // Check completion
            $completed = false;
            if ($targetQty > 0 && $newQty >= $targetQty) {

                // ✅ DOUBLE COMPLETION GUARD
                // Agar operator ne pehle hi complete_machine click kar diya ho
                // to completed_orders mein duplicate entry nahi banegi
                $alreadyCompleted = $pdo->prepare(
                    "SELECT COUNT(*) FROM completed_orders WHERE machine_id = ? AND work_order = ? ORDER BY id DESC LIMIT 1"
                );
                $alreadyCompleted->execute([$machineId, $machine['work_order'] ?? '']);
                $isDuplicate = (int)$alreadyCompleted->fetchColumn() > 0;

                $pdo->prepare("UPDATE machines SET status='completed', completed_at=NOW() WHERE machine_id=?")
                    ->execute([$machineId]);

                if ($isDuplicate) {
                    error_log("⏭️ CRON: $machineId already in completed_orders — skipping duplicate insert");
                    $pdo->commit();
                    $updatedCount++;
                    $completedCount++;
                    continue;
                }

                // Ensure completed_orders columns exist
                try {
                    if (!$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='completed_orders' AND COLUMN_NAME='brand'")->fetchColumn())
                        $pdo->exec("ALTER TABLE completed_orders ADD COLUMN brand VARCHAR(100)");
                    if (!$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='completed_orders' AND COLUMN_NAME='customer_name'")->fetchColumn())
                        $pdo->exec("ALTER TABLE completed_orders ADD COLUMN customer_name VARCHAR(200)");
                    if (!$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='completed_orders' AND COLUMN_NAME='description'")->fetchColumn())
                        $pdo->exec("ALTER TABLE completed_orders ADD COLUMN description TEXT");
                } catch (Exception $e) {}

                $pdo->prepare("
                    INSERT INTO completed_orders
                    (location_name, machine_name, machine_id, work_order, product, brand, customer_name, description, color, size, target_qty, produced_qty, completed_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())
                ")->execute([
                    $machine['location_name']    ?? '',
                    $machine['name']             ?? '',
                    $machine['machine_id'],
                    $machine['work_order']       ?? '',
                    $machine['current_product']  ?? '',
                    $machine['current_brand']    ?? '',
                    $machine['current_customer'] ?? '',
                    $machine['current_description'] ?? '',
                    $machine['current_color']    ?? '',
                    $machine['current_size']     ?? '',
                    $targetQty,
                    $newQty
                ]);

                $completed = true;
                $completedCount++;
            }

            $pdo->commit();
            $updatedCount++;

            if ($completed) {
                error_log("✅ CRON: $machineId COMPLETED $newQty/$targetQty [v{$currentVersion}+1]");
            } else {
                error_log("🔄 CRON: $machineId {$currentQty}→" . round($newQty,2) . "m [+".round($increment,3)."m / {$elapsedSeconds}s / speed={$speed}] [v{$currentVersion}+1]");
            }

        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errorCount++;
            error_log("❌ CRON: Error $machineId: " . $e->getMessage());
        }
    }

    $t = round(microtime(true) - $startTime, 2);
    error_log("📊 CRON: Updated=$updatedCount Completed=$completedCount Skipped=$skippedCount VersionMismatch=$versionMismatches Errors=$errorCount Time={$t}s");

} catch (Exception $e) {
    error_log("💥 CRON FATAL: " . $e->getMessage());
}

// ✅ Lock release — ZAROOR karo
if ($lockAcquired) {
    try { $pdo->query("SELECT RELEASE_LOCK('cron_prod_lock')"); } catch(Exception $e) {}
} elseif (isset($lockFile) && file_exists($lockFile)) {
    unlink($lockFile);
}