<?php
declare(strict_types=1);

function mailwebhook_build_attachment_filter(array $query): array
{
    $where = [];
    $params = [];
    $filename = trim((string) ($query['filename'] ?? ''));
    if ($filename !== '') {
        $where[] = 'a.filename LIKE :filename';
        $params['filename'] = '%' . $filename . '%';
    }
    return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
}

function mailwebhook_handle_attachments_index(): never
{
    $query = $_GET;
    $pagination = mailwebhook_normalize_pagination($query);
    [$where, $params] = mailwebhook_build_attachment_filter($query);
    $pdo = mailwebhook_pdo();
    $total = mailwebhook_query_count($pdo, 'inbound_attachments a', $where, $params);
    $stmt = $pdo->prepare(
        "SELECT a.id, a.inbound_id, a.filename, a.content_type, a.size_bytes, a.sha256, a.created_at,
                i.envelope_to, i.subject
           FROM inbound_attachments a
           JOIN inbounds i ON i.id = a.inbound_id
          {$where}
          ORDER BY a.id DESC
          LIMIT :limit OFFSET :offset"
    );
    mailwebhook_bind_params($stmt, $params);
    $stmt->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();
    $pager = mailwebhook_render_pagination('/attachments', $query, $pagination['page'], $pagination['per_page'], $total);

    ob_start();
    ?>
    <div class="d-flex align-items-end justify-content-between gap-3 mb-3">
      <div>
        <h1 class="h4 mb-1">附件</h1>
        <div class="text-secondary">查看邮件中的附件，支持按文件名搜索和下载。</div>
      </div>
    </div>
    <form class="toolbar p-3 mb-3" method="get" action="/attachments">
      <?= mailwebhook_hidden_query_inputs($query, ['page', 'filename']) ?>
      <div class="row g-2 align-items-end">
        <div class="col-12 col-lg-6">
          <label class="form-label small text-secondary" for="filename">文件名</label>
          <input class="form-control" id="filename" name="filename" value="<?= mailwebhook_html_escape($query['filename'] ?? '') ?>" placeholder="按附件文件名搜索">
        </div>
        <div class="col-6 col-lg-2 d-grid">
          <button class="btn btn-primary" type="submit">筛选</button>
        </div>
      </div>
    </form>
    <div class="table-wrap">
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead><tr><th>ID</th><th>邮件</th><th>文件名</th><th>收件人</th><th>类型</th><th class="text-end">大小</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td class="mono"><?= (int) $row['id'] ?></td>
              <td><a href="/inbounds/<?= (int) $row['inbound_id'] ?>">#<?= (int) $row['inbound_id'] ?></a> <span class="text-secondary"><?= mailwebhook_html_escape($row['subject']) ?></span></td>
              <td class="text-break"><?= mailwebhook_html_escape($row['filename']) ?></td>
              <td class="text-break"><?= mailwebhook_html_escape($row['envelope_to']) ?></td>
              <td class="mono"><?= mailwebhook_html_escape($row['content_type']) ?></td>
              <td class="text-end mono"><?= mailwebhook_html_escape(mailwebhook_format_bytes($row['size_bytes'])) ?></td>
              <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="/attachments/<?= (int) $row['id'] ?>/download">下载</a></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$rows): ?>
            <tr><td colspan="7" class="text-center text-secondary py-5">没有附件记录</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="mt-2"><?= $pager ?></div>
    <?php
    mailwebhook_render_layout('附件', 'attachments', ob_get_clean());
}

function mailwebhook_handle_mailboxes_index(): never
{
    $query = $_GET;
    $pagination = mailwebhook_normalize_pagination($query);
    $pdo = mailwebhook_pdo();
    $total = mailwebhook_query_count($pdo, 'mailboxes', '', []);
    $stmt = $pdo->prepare(
        "SELECT m.id, m.address, m.display_name, m.staff_name, m.department, m.enabled, m.cf_rule_id, m.updated_at,
                COUNT(i.id) AS inbound_count
           FROM mailboxes m
      LEFT JOIN inbounds i ON i.envelope_to = m.address AND i.mail_box = 'inbox'
       GROUP BY m.id, m.address, m.display_name, m.staff_name, m.department, m.enabled, m.cf_rule_id, m.updated_at
          ORDER BY m.address
          LIMIT :limit OFFSET :offset"
    );
    $stmt->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();
    $pager = mailwebhook_render_pagination('/mailboxes', $query, $pagination['page'], $pagination['per_page'], $total);

    ob_start();
    ?>
    <div class="d-flex align-items-end justify-content-between gap-3 mb-3">
      <div>
        <h1 class="h4 mb-1">邮箱名单</h1>
        <div class="text-secondary">查看可以接收邮件的工作邮箱。</div>
      </div>
    </div>
    <div class="table-wrap">
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead><tr><th>ID</th><th>地址</th><th class="text-end">邮件</th><th>名称</th><th>负责人</th><th>部门</th><th>状态</th><th>转发规则</th><th>更新</th></tr></thead>
          <tbody>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td class="mono"><?= (int) $row['id'] ?></td>
              <td class="text-break"><?= mailwebhook_html_escape($row['address']) ?></td>
              <td class="text-end mono"><?= mailwebhook_mailbox_count_link((string) $row['address'], (int) $row['inbound_count']) ?></td>
              <td><?= mailwebhook_html_escape($row['display_name']) ?></td>
              <td><?= mailwebhook_html_escape($row['staff_name']) ?></td>
              <td><?= mailwebhook_html_escape($row['department']) ?></td>
              <td><?= (int) $row['enabled'] ? '<span class="badge text-bg-success">启用</span>' : '<span class="badge text-bg-secondary">禁用</span>' ?></td>
              <td><?= trim((string) $row['cf_rule_id']) !== '' ? '<span class="badge text-bg-success">已配置</span>' : '<span class="badge text-bg-secondary">未配置</span>' ?></td>
              <td class="text-nowrap"><?= mailwebhook_html_escape(mailwebhook_format_display_datetime($row['updated_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="mt-2"><?= $pager ?></div>
    <?php
    mailwebhook_render_layout('邮箱名单', 'mailboxes', ob_get_clean());
}

function mailwebhook_attachment_accel_uri(string $attachmentRoot, string $storagePath): string
{
    $root = mailwebhook_normalize_absolute_path($attachmentRoot);
    $path = mailwebhook_normalize_absolute_path($storagePath);
    if ($path !== $root && !str_starts_with($path, $root . '/')) {
        throw new RuntimeException('attachment path is outside attachment root');
    }
    $relative = ltrim(substr($path, strlen($root)), '/');
    $encoded = implode('/', array_map('rawurlencode', explode('/', $relative)));
    return '/_protected_attachments/' . $encoded;
}

function mailwebhook_normalize_absolute_path(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }
    return '/' . implode('/', $parts);
}

function mailwebhook_handle_attachment_download(int $id): never
{
    $stmt = mailwebhook_pdo()->prepare(
        'SELECT id, filename, content_type, size_bytes, storage_path
           FROM inbound_attachments
          WHERE id = :id
          LIMIT 1'
    );
    $stmt->execute(['id' => $id]);
    $attachment = $stmt->fetch();
    if (!$attachment) {
        mailwebhook_reject(404, 'attachment not found');
    }
    if (!is_file((string) $attachment['storage_path'])) {
        mailwebhook_reject(404, 'attachment file not found');
    }

    $root = mailwebhook_db_config()['EMAIL_ATTACHMENT_DIR'];
    $accelUri = mailwebhook_attachment_accel_uri($root, (string) $attachment['storage_path']);
    $filename = mailwebhook_sanitize_attachment_filename((string) ($attachment['filename'] ?: 'attachment'));
    $fallbackFilename = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?: 'attachment';

    header('content-type: ' . ($attachment['content_type'] ?: 'application/octet-stream'));
    header('content-length: ' . (int) $attachment['size_bytes']);
    header('content-disposition: attachment; filename="' . addcslashes($fallbackFilename, '\\"') . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('x-accel-redirect: ' . $accelUri);
    exit;
}
