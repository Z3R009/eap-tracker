<?php

declare(strict_types=1);

/** Writes a full SQL dump (structure + data) to the stream $out. Pure PHP, so it needs no mysqldump. */
function backup_dump($out): void
{
    $pdo = db();
    $q = static fn(string $n): string => '`' . str_replace('`', '``', $n) . '`';

    fwrite($out, '-- EAP tracker backup, ' . date('Y-m-d H:i:s') . "\n");
    fwrite($out, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

    $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);

    // Parents first, so the dump restores even when the importer ignores FOREIGN_KEY_CHECKS=0.
    $deps = [];
    $fk = $pdo->query('SELECT TABLE_NAME AS t, REFERENCED_TABLE_NAME AS r FROM information_schema.KEY_COLUMN_USAGE
                       WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL');
    foreach ($fk as $d) {
        $deps[$d['t']][] = $d['r'];
    }
    $order = [];
    $seen = [];
    $visit = function (string $t) use (&$visit, &$order, &$seen, $deps): void {
        if (isset($seen[$t])) {
            return;
        }
        $seen[$t] = true;
        foreach ($deps[$t] ?? [] as $parent) {
            $visit($parent);
        }
        $order[] = $t;
    };
    foreach ($tables as $t) {
        $visit($t);
    }
    $tables = array_values(array_intersect($order, $tables));

    foreach ($tables as $t) {
        $create = $pdo->query('SHOW CREATE TABLE ' . $q($t))->fetch(PDO::FETCH_NUM)[1];
        // MySQL 8 collations (utf8mb4_0900_*) don't exist on MariaDB/XAMPP. general_ci works on both.
        $create = preg_replace('/utf8mb4_0900_\w+/', 'utf8mb4_general_ci', $create);
        fwrite($out, 'DROP TABLE IF EXISTS ' . $q($t) . ";\n" . $create . ";\n\n");

        $rows = $pdo->query('SELECT * FROM ' . $q($t));
        $batch = [];
        $flush = function () use (&$batch, $out, $q, $t): void {
            if ($batch) {
                fwrite($out, 'INSERT INTO ' . $q($t) . " VALUES\n" . implode(",\n", $batch) . ";\n");
                $batch = [];
            }
        };
        while ($r = $rows->fetch(PDO::FETCH_NUM)) {
            $vals = array_map(static fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $r);
            $batch[] = '(' . implode(',', $vals) . ')';
            if (count($batch) >= 200) {
                $flush();
            }
        }
        $flush();
        fwrite($out, "\n");
    }
    fwrite($out, "SET FOREIGN_KEY_CHECKS=1;\n");
}

/** Saves a dump into cfg('backup_dir') and keeps only the newest cfg('backup_keep') files. Returns the file path. */
function backup_save(): string
{
    $dir = rtrim((string)cfg('backup_dir'), '/\\');
    if ($dir === '') {
        throw new RuntimeException("Set 'backup_dir' in config.php first.");
    }
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
        throw new RuntimeException("Cannot create the backup folder: $dir");
    }
    $file = $dir . '/eap_tracker_' . date('Ymd_His') . '.sql';
    $fh = @fopen($file . '.tmp', 'wb');
    if (!$fh) {
        throw new RuntimeException("Cannot write to the backup folder: $dir");
    }
    backup_dump($fh);
    fclose($fh);
    rename($file . '.tmp', $file);

    $keep = max(1, (int)(cfg('backup_keep') ?: 14));
    foreach (array_slice(backup_files(), $keep) as $old) {
        @unlink($old['path']);
    }
    return $file;
}

/** Backups saved on the server, newest first. */
function backup_files(): array
{
    $dir = rtrim((string)cfg('backup_dir'), '/\\');
    $out = [];
    foreach ($dir !== '' ? (glob($dir . '/eap_tracker_*.sql') ?: []) : [] as $p) {
        $out[] = ['path' => $p, 'name' => basename($p), 'size' => filesize($p), 'time' => filemtime($p)];
    }
    usort($out, static fn($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}
