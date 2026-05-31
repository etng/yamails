<?php
declare(strict_types=1);

function mailwebhook_settings_path(): string
{
    return (string) (mailwebhook_db_config()['EMAIL_SETTINGS_FILE'] ?? '/var/lib/yamails/dashboard-settings.env');
}

function mailwebhook_dashboard_settings(): array
{
    $path = mailwebhook_settings_path();
    if ($path === '' || !is_readable($path)) {
        return [];
    }

    $parsed = parse_ini_file($path, false, INI_SCANNER_RAW);
    return is_array($parsed) ? $parsed : [];
}

function mailwebhook_is_valid_timezone(string $name): bool
{
    $name = trim($name);
    if ($name === '') {
        return false;
    }

    try {
        new DateTimeZone($name);
    } catch (Exception) {
        return false;
    }
    return true;
}

function mailwebhook_limit_text(string $value, int $length): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $length, 'UTF-8');
    }
    return substr($value, 0, $length);
}

function mailwebhook_display_timezone_name(): string
{
    return mailwebhook_effective_dashboard_settings()['EMAIL_DISPLAY_TIMEZONE'];
}

function mailwebhook_app_title(): string
{
    return mailwebhook_effective_dashboard_settings()['APP_TITLE'];
}

function mailwebhook_effective_dashboard_settings(): array
{
    $settings = mailwebhook_dashboard_settings();
    $timezone = trim((string) ($settings['EMAIL_DISPLAY_TIMEZONE'] ?? mailwebhook_db_config()['EMAIL_DISPLAY_TIMEZONE'] ?? 'Asia/Shanghai'));
    if (!mailwebhook_is_valid_timezone($timezone)) {
        $timezone = 'UTC';
    }

    $title = trim((string) ($settings['APP_TITLE'] ?? '邮件后台'));
    if ($title === '') {
        $title = '邮件后台';
    }

    return [
        'APP_TITLE' => mailwebhook_limit_text($title, 80),
        'EMAIL_DISPLAY_TIMEZONE' => $timezone,
    ];
}

function mailwebhook_save_dashboard_settings(array $settings): void
{
    $timezone = trim((string) ($settings['EMAIL_DISPLAY_TIMEZONE'] ?? ''));
    if (!mailwebhook_is_valid_timezone($timezone)) {
        throw new InvalidArgumentException('展示时区无效');
    }
    $title = trim((string) ($settings['APP_TITLE'] ?? '邮件后台'));
    if ($title === '') {
        throw new InvalidArgumentException('界面标题不能为空');
    }
    $title = mailwebhook_limit_text($title, 80);

    $path = mailwebhook_settings_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('设置暂时无法保存，请稍后再试');
    }

    $tmp = $path . '.tmp.' . getmypid();
    $content = 'EMAIL_DISPLAY_TIMEZONE=' . $timezone . "\n"
        . 'APP_TITLE=' . str_replace(["\r", "\n"], ' ', $title) . "\n";
    if (file_put_contents($tmp, $content, LOCK_EX) === false) {
        throw new RuntimeException('设置暂时无法保存，请稍后再试');
    }
    @chmod($tmp, 0640);
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('设置暂时无法保存，请稍后再试');
    }
}

function mailwebhook_display_timezone(): DateTimeZone
{
    return new DateTimeZone(mailwebhook_display_timezone_name());
}

function mailwebhook_format_display_datetime(mixed $value): string
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return '';
    }

    try {
        $date = new DateTimeImmutable($raw, new DateTimeZone('UTC'));
    } catch (Exception) {
        return $raw;
    }
    return $date->setTimezone(mailwebhook_display_timezone())->format('Y-m-d H:i:s');
}

function mailwebhook_format_bytes(mixed $bytes): string
{
    $size = max(0, (int) $bytes);
    if ($size < 1024) {
        return $size . ' B';
    }

    $value = (float) $size;
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $unitIndex = 0;
    while ($value >= 1024 && $unitIndex < count($units) - 1) {
        $value /= 1024;
        $unitIndex++;
    }

    $formatted = $value >= 10 ? number_format($value, 0) : number_format($value, 1);
    $formatted = rtrim(rtrim($formatted, '0'), '.');
    return $formatted . ' ' . $units[$unitIndex];
}

function mailwebhook_timezone_identifiers(string $selected = ''): array
{
    $identifiers = DateTimeZone::listIdentifiers();
    if ($selected !== '' && !in_array($selected, $identifiers, true) && mailwebhook_is_valid_timezone($selected)) {
        $identifiers[] = $selected;
        sort($identifiers);
    }
    return $identifiers;
}

function mailwebhook_render_settings_form(array $settings, string $error): string
{
    $title = trim((string) ($settings['APP_TITLE'] ?? '邮件后台'));
    $timezone = trim((string) ($settings['EMAIL_DISPLAY_TIMEZONE'] ?? 'Asia/Shanghai'));
    ob_start();
    ?>
    <?php if ($error !== ''): ?>
      <div class="alert alert-danger" role="alert"><?= mailwebhook_html_escape($error) ?></div>
    <?php endif; ?>
    <form class="toolbar p-3 mb-3" method="post" action="/settings">
      <div class="filter-row">
        <label class="form-label small text-secondary" for="app_title">界面标题</label>
        <input class="form-control" id="app_title" name="app_title" value="<?= mailwebhook_html_escape($title) ?>" maxlength="80">
        <div class="form-text">显示在页面左上角和浏览器标题中。</div>
      </div>
      <div class="filter-row">
        <label class="form-label small text-secondary" for="display_timezone">展示时区</label>
        <select class="form-select" id="display_timezone" name="display_timezone">
          <?php foreach (mailwebhook_timezone_identifiers($timezone) as $identifier): ?>
            <option value="<?= mailwebhook_html_escape($identifier) ?>" <?= $identifier === $timezone ? 'selected' : '' ?>><?= mailwebhook_html_escape($identifier) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="form-text">邮件时间会按这里选择的时区显示，保存后列表和详情页会立即更新。</div>
      </div>
      <div class="filter-row filter-actions d-flex align-items-center gap-2">
        <button class="btn btn-primary" type="submit">保存设置</button>
      </div>
    </form>
    <?php
    return ob_get_clean();
}

function mailwebhook_handle_settings(): never
{
    $error = '';
    $settings = mailwebhook_effective_dashboard_settings();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $settings = [
            'APP_TITLE' => trim((string) ($_POST['app_title'] ?? '')),
            'EMAIL_DISPLAY_TIMEZONE' => trim((string) ($_POST['display_timezone'] ?? '')),
        ];
        try {
            mailwebhook_save_dashboard_settings($settings);
            header('location: /settings?saved=1', true, 303);
            exit;
        } catch (InvalidArgumentException | RuntimeException $exc) {
            $error = $exc->getMessage();
        }
    } elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        mailwebhook_reject(405, 'method not allowed');
    }

    ob_start();
    ?>
    <div class="d-flex align-items-end justify-content-between gap-3 mb-3">
      <div>
        <h1 class="h4 mb-1">设置</h1>
        <div class="text-secondary">根据使用习惯调整页面显示方式。</div>
      </div>
    </div>
    <?php if ((string) ($_GET['saved'] ?? '') === '1'): ?>
      <div class="alert alert-success" role="alert">设置已保存</div>
    <?php endif; ?>
    <?= mailwebhook_render_settings_form($settings, $error) ?>
    <?php
    mailwebhook_render_layout('设置', 'settings', ob_get_clean());
}
