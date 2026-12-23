<?php
require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'Use POST.'], 405);
}

$admin = require_user('admin');
verify_csrf_token();
$pdo = db();

$isMultipart = !empty($_FILES['video']) || (isset($_POST['action']) && $_POST['action'] === 'upload');
$action = $isMultipart ? trim((string) ($_POST['action'] ?? 'upload')) : '';
$body = [];
if (!$isMultipart) {
    $body = request_body();
    $action = trim((string) ($body['action'] ?? ''));
}

if (!in_array($action, ['upload', 'set_url', 'reset'], true)) {
    json_out(['ok' => false, 'error' => 'Invalid hero video action.'], 422);
}

$before = hero_video_config();
$maxBytes = (int) setting('hero_video_max_bytes', (string) (50 * 1024 * 1024));
if ($maxBytes < 1024 * 1024) {
    $maxBytes = 50 * 1024 * 1024;
}

$upsertSetting = $pdo->prepare(
    'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
);

$cleanupOldUpload = static function (array $prevConfig, ?string $keepPath = null): void {
    if (($prevConfig['mode'] ?? '') !== 'upload') {
        return;
    }
    $prevUrl = ltrim(str_replace('\\', '/', (string) ($prevConfig['url'] ?? '')), '/');
    if ($prevUrl === '' || $prevUrl === $keepPath) {
        return;
    }
    if (!str_starts_with($prevUrl, 'assets/uploads/hero/') || str_contains($prevUrl, '..')) {
        return;
    }
    $abs = BASE_PATH . '/public/' . $prevUrl;
    if (is_file($abs)) {
        @unlink($abs);
    }
};

try {
    if ($action === 'upload') {
        if (empty($_FILES['video']) || !is_array($_FILES['video'])) {
            json_out(['ok' => false, 'error' => 'Select an MP4 video file to upload.'], 422);
        }
        $relPath = store_hero_video_upload($_FILES['video'], $maxBytes);
        $pdo->beginTransaction();
        try {
            $upsertSetting->execute(['hero_video_mode', 'upload']);
            $upsertSetting->execute(['hero_video_url', $relPath]);
            $after = ['mode' => 'upload', 'url' => $relPath];
            record_admin_audit(
                $pdo,
                (int) $admin['id'],
                'hero_video.upload',
                null,
                'settings',
                'hero_video',
                'hero_video',
                $before,
                $after,
                'Uploaded new homepage hero background video'
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $absNew = BASE_PATH . '/public/' . $relPath;
            if (is_file($absNew)) {
                @unlink($absNew);
            }
            throw $e;
        }
        $cleanupOldUpload($before, $relPath);
        json_out(['ok' => true, 'heroVideo' => hero_video_config()]);
    }

    if ($action === 'set_url') {
        $url = trim((string) ($body['url'] ?? ''));
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
            json_out(['ok' => false, 'error' => 'Enter a valid http:// or https:// video URL.'], 422);
        }
        if (strlen($url) > 500) {
            json_out(['ok' => false, 'error' => 'Video URL is too long.'], 422);
        }
        $pdo->beginTransaction();
        try {
            $upsertSetting->execute(['hero_video_mode', 'url']);
            $upsertSetting->execute(['hero_video_url', $url]);
            record_admin_audit(
                $pdo,
                (int) $admin['id'],
                'hero_video.set_url',
                null,
                'settings',
                'hero_video',
                'hero_video',
                $before,
                ['mode' => 'url', 'url' => $url],
                'Configured external homepage hero background video URL'
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $cleanupOldUpload($before);
        json_out(['ok' => true, 'heroVideo' => hero_video_config()]);
    }

    // reset
    $pdo->beginTransaction();
    try {
        $upsertSetting->execute(['hero_video_mode', 'default']);
        $upsertSetting->execute(['hero_video_url', '']);
        record_admin_audit(
            $pdo,
            (int) $admin['id'],
            'hero_video.reset',
            null,
            'settings',
            'hero_video',
            'hero_video',
            $before,
            ['mode' => 'default', 'url' => ''],
            'Restored default homepage hero background video'
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $cleanupOldUpload($before);
    json_out(['ok' => true, 'heroVideo' => hero_video_config()]);
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => 'Could not update hero video settings.'], 500);
}
