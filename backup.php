<?php

declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/backup.php';

// Cron / command line: php backup.php  -> saves a backup into backup_dir and exits.
if (PHP_SAPI === 'cli') {
    try {
        echo backup_save() . "\n";
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}

require_admin();

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $do = (string)($_POST['do'] ?? '');
    try {
        if ($do === 'download') {
            log_action('backup_download', '');
            while (ob_get_level()) {
                ob_end_clean();
            }
            header('Content-Type: application/sql; charset=utf-8');
            header('Content-Disposition: attachment; filename="eap_tracker_' . date('Ymd_His') . '.sql"');
            header('Cache-Control: no-store');
            $out = fopen('php://output', 'wb');
            backup_dump($out);
            fclose($out);
            exit;
        }
        if ($do === 'save') {
            $file = backup_save();
            log_action('backup_saved', basename($file));
            $_SESSION['flash'] = 'Backup saved: ' . basename($file);
            redirect('backup.php');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);
$files = backup_files();

page_header('Backup', 'backup');
?>
<main class="page">
    <h1>Backup</h1>
    <p class="muted">A backup holds every table, including user accounts and password hashes. Keep the file private.</p>
    <?php if ($flash): ?><p class="ok-msg"><?= h($flash) ?></p><?php endif; ?>
    <?php if ($error): ?><p class="err" role="alert"><?= h($error) ?></p><?php endif; ?>

    <form method="post" class="formrow">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <button class="primary" name="do" value="download">Download backup (.sql)</button>
        <?php if (cfg('backup_dir')): ?>
            <button name="do" value="save">Save a copy on the server</button>
        <?php endif; ?>
    </form>

    <?php if (cfg('backup_dir')): ?>
        <h2>Saved on the server</h2>
        <?php if (!$files): ?>
            <p class="muted">None yet.</p>
        <?php else: ?>
            <table class="list">
                <tr>
                    <th>File</th>
                    <th>When</th>
                    <th>Size</th>
                </tr>
                <?php foreach ($files as $f): ?>
                    <tr>
                        <td><?= h($f['name']) ?></td>
                        <td><?= h(date('M j, Y g:i a', $f['time'])) ?></td>
                        <td><?= h(number_format($f['size'] / 1024, 1)) ?> KB</td>
                    </tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    <?php endif; ?>
</main>
<?php page_footer();
