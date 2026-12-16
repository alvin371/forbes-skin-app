<?php
/**
 * Migration: close the Instagram provider circuit that a missing/dead key left open forever.
 *
 * Before this change an Instagram config/401/403 error opened `instagram_rapidapi` with
 * open_until = NULL, which never expires and blocked every Instagram refresh. New opens are
 * bounded (5 min); this releases rows already stuck the old way.
 *
 * Variables injected by run.php: $pdo (PDO), $direction (string 'up'|'down')
 *
 * Run:  php migrations/run.php 20261203100000_reopen_stuck_instagram_provider_circuit.php
 */

if ($direction === 'down') {
    echo "Nothing to undo: re-opening a circuit is not restorable.\n";
    return;
}

$table = $pdo->query("SHOW TABLES LIKE 'endorse_refresh_provider_health'")->fetchAll();
if (empty($table)) {
    echo "Table endorse_refresh_provider_health does not exist, skipping.\n";
    return;
}

$closed = $pdo->exec("
    UPDATE `endorse_refresh_provider_health`
    SET `state` = 'closed', `reason_code` = '', `open_until` = NULL, `updated_at` = UTC_TIMESTAMP(6)
    WHERE `provider_key` = 'instagram_rapidapi' AND `state` <> 'closed' AND `open_until` IS NULL
");
echo "Closed $closed stuck instagram_rapidapi circuit row(s).\n";
