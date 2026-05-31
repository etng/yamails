<?php
declare(strict_types=1);

function mailwebhook_inbound_sort(array $query): array
{
    $allowed = [
        'id' => 'id',
        'received_at' => 'received_at',
        'raw_size' => 'raw_size',
        'attachments_count' => 'attachments_count',
    ];
    $field = (string) ($query['sort'] ?? 'id');
    if (!isset($allowed[$field])) {
        $field = 'id';
    }

    $dir = strtolower((string) ($query['dir'] ?? 'desc'));
    if ($dir !== 'asc' && $dir !== 'desc') {
        $dir = 'desc';
    }

    $sql = $allowed[$field] . ' ' . strtoupper($dir);
    if ($field !== 'id') {
        $sql .= ', id DESC';
    }

    return ['field' => $field, 'dir' => $dir, 'order_sql' => $sql];
}

function mailwebhook_mail_status_label(string $status): string
{
    return match ($status) {
        'draft' => '草稿',
        'sent' => '已发送',
        'send_failed' => '发送失败',
        default => '已接收',
    };
}

function mailwebhook_sortable_header(string $path, array $query, array $sort, string $field, string $label, string $class = ''): string
{
    $active = $sort['field'] === $field;
    $nextDir = $active && $sort['dir'] === 'desc' ? 'asc' : 'desc';
    $href = mailwebhook_path_with_query($path, $query, [
        'sort' => $field,
        'dir' => $nextDir,
        'page' => 1,
    ]);
    $indicator = $active ? '<span class="sort-indicator">' . ($sort['dir'] === 'asc' ? '↑' : '↓') . '</span>' : '';
    $classAttr = $class !== '' ? ' class="' . mailwebhook_html_escape($class) . '"' : '';
    return '<th' . $classAttr . '><a class="sort-link" href="' . mailwebhook_html_escape($href) . '">' . mailwebhook_html_escape($label) . $indicator . '</a></th>';
}

function mailwebhook_fetch_inbounds(array $query): array
{
    $pdo = mailwebhook_pdo();
    $pagination = mailwebhook_normalize_pagination($query);
    [$where, $params] = mailwebhook_build_inbound_filter($query);
    $sort = mailwebhook_inbound_sort($query);
    $total = mailwebhook_query_count($pdo, 'inbounds', $where, $params);

    $stmt = $pdo->prepare(
        "SELECT id, mail_direction, mail_box, mail_status, received_at, sent_at, envelope_from, envelope_to, subject, raw_size, has_attachments, attachments_count, created_at, updated_at
           FROM inbounds
          {$where}
          ORDER BY {$sort['order_sql']}
          LIMIT :limit OFFSET :offset"
    );
    mailwebhook_bind_params($stmt, $params);
    $stmt->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    return ['rows' => $stmt->fetchAll(), 'total' => $total, 'pagination' => $pagination];
}

function mailwebhook_inbound_filter_has_conditions(array $query): bool
{
    foreach (['q', 'from', 'to', 'received_from', 'received_to', 'has_attachment'] as $key) {
        if (trim((string) ($query[$key] ?? '')) !== '') {
            return true;
        }
    }
    return false;
}

function mailwebhook_render_inbound_filter_form(array $query): string
{
    $hasAttachment = (string) ($query['has_attachment'] ?? '');
    $expanded = mailwebhook_inbound_filter_has_conditions($query);
    $collapseClass = $expanded ? 'collapse show' : 'collapse';
    $toggleClass = $expanded ? 'btn btn-outline-primary btn-sm' : 'btn btn-outline-primary btn-sm collapsed';
    $ariaExpanded = $expanded ? 'true' : 'false';
    $box = mailwebhook_mail_box_from_query($query);
    $resetHref = mailwebhook_path_with_query('/inbounds', [], ['box' => $box]);
    ob_start();
    ?>
    <div class="mb-3">
      <button class="<?= $toggleClass ?>" type="button" data-bs-toggle="collapse" data-bs-target="#inbound-filter-panel" aria-expanded="<?= $ariaExpanded ?>" aria-controls="inbound-filter-panel">筛选条件</button>
    </div>
    <div id="inbound-filter-panel" class="<?= $collapseClass ?>">
      <form class="toolbar p-3 mb-3" method="get" action="/inbounds">
        <?= mailwebhook_hidden_query_inputs($query, ['page', 'q', 'from', 'to', 'received_from', 'received_to', 'has_attachment']) ?>
        <div class="filter-row">
          <label class="form-label small text-secondary" for="q">标题</label>
          <input class="form-control" id="q" name="q" value="<?= mailwebhook_html_escape($query['q'] ?? '') ?>" placeholder="按 subject 搜索">
        </div>
        <div class="filter-row">
          <label class="form-label small text-secondary" for="from">发件人</label>
          <input class="form-control" id="from" name="from" value="<?= mailwebhook_html_escape($query['from'] ?? '') ?>" placeholder="sender@example.com">
        </div>
        <div class="filter-row">
          <label class="form-label small text-secondary" for="to">收件人</label>
          <input class="form-control" id="to" name="to" value="<?= mailwebhook_html_escape($query['to'] ?? '') ?>" placeholder="support@example.com">
        </div>
        <div class="filter-row">
          <label class="form-label small text-secondary" for="received_from">接收时间</label>
          <div class="time-range-inputs d-flex align-items-center gap-2">
            <input class="form-control" id="received_from" name="received_from" type="datetime-local" value="<?= mailwebhook_html_escape($query['received_from'] ?? '') ?>" aria-label="接收时间开始">
            <span class="text-secondary small">至</span>
            <input class="form-control" id="received_to" name="received_to" type="datetime-local" value="<?= mailwebhook_html_escape($query['received_to'] ?? '') ?>" aria-label="接收时间结束">
          </div>
        </div>
        <div class="filter-row">
          <label class="form-label small text-secondary" for="has_attachment">附件</label>
          <select class="form-select" id="has_attachment" name="has_attachment">
            <option value="" <?= $hasAttachment === '' ? 'selected' : '' ?>>全部</option>
            <option value="1" <?= $hasAttachment === '1' ? 'selected' : '' ?>>有附件</option>
            <option value="0" <?= $hasAttachment === '0' ? 'selected' : '' ?>>无附件</option>
          </select>
        </div>
        <div class="filter-row filter-actions d-flex align-items-center gap-2">
          <button class="btn btn-primary" type="submit">筛选</button>
          <a class="btn btn-outline-secondary" href="<?= mailwebhook_html_escape($resetHref) ?>">重置</a>
        </div>
      </form>
    </div>
    <?php
    return ob_get_clean();
}

function mailwebhook_handle_inbounds_index(): never
{
    $query = $_GET;
    $box = mailwebhook_mail_box_from_query($query);
    $query['box'] = $box;
    $data = mailwebhook_fetch_inbounds($query);
    $rows = $data['rows'];
    $pagination = $data['pagination'];
    $sort = mailwebhook_inbound_sort($query);
    $pager = mailwebhook_render_pagination('/inbounds', $query, $pagination['page'], $pagination['per_page'], $data['total']);
    $title = mailwebhook_mail_box_label($box);
    $timeLabel = $box === 'sent' ? '发送时间' : ($box === 'drafts' ? '保存时间' : '接收时间');
    $description = match ($box) {
        'drafts' => '查看已保存但尚未发送的邮件草稿。',
        'sent' => '查看已经通过后台发送的邮件。',
        default => '查看收到的邮件，支持搜索、排序和查看详情。',
    };

    ob_start();
    ?>
    <div class="d-flex align-items-end justify-content-between gap-3 mb-3">
      <div>
        <h1 class="h4 mb-1"><?= mailwebhook_html_escape($title) ?></h1>
        <div class="text-secondary"><?= mailwebhook_html_escape($description) ?></div>
      </div>
    </div>

    <?= mailwebhook_render_inbound_filter_form($query) ?>
    <div class="table-wrap">
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead>
            <tr>
              <?= mailwebhook_sortable_header('/inbounds', $query, $sort, 'id', 'ID') ?>
              <?= mailwebhook_sortable_header('/inbounds', $query, $sort, 'received_at', $timeLabel) ?>
              <th>状态</th>
              <th>发件人</th>
              <th>收件人</th>
              <th>标题</th>
              <?= mailwebhook_sortable_header('/inbounds', $query, $sort, 'raw_size', '大小', 'text-end') ?>
              <?= mailwebhook_sortable_header('/inbounds', $query, $sort, 'attachments_count', '附件', 'text-end') ?>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $row): ?>
              <?php $detailHref = mailwebhook_html_escape(mailwebhook_inbound_detail_href((int) $row['id'], $query)); ?>
              <tr>
                <td class="mono"><a href="<?= $detailHref ?>"><?= (int) $row['id'] ?></a></td>
                <td class="text-nowrap"><?= mailwebhook_html_escape(mailwebhook_format_display_datetime($row['received_at'])) ?></td>
                <td><?= mailwebhook_html_escape(mailwebhook_mail_status_label((string) $row['mail_status'])) ?></td>
                <td class="text-break"><?= mailwebhook_html_escape($row['envelope_from']) ?></td>
                <td class="text-break"><?= mailwebhook_html_escape($row['envelope_to']) ?></td>
                <td class="subject-cell text-break"><a href="<?= $detailHref ?>"><?= mailwebhook_html_escape($row['subject'] ?: '(无标题)') ?></a></td>
                <td class="text-end mono"><?= mailwebhook_html_escape(mailwebhook_format_bytes($row['raw_size'])) ?></td>
                <td class="text-end"><?= (int) $row['attachments_count'] ?></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?>
              <tr><td colspan="8" class="text-center text-secondary py-5">没有匹配记录</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="mt-2"><?= $pager ?></div>
    <?php
    mailwebhook_render_layout($title, mailwebhook_active_key_for_box($box), ob_get_clean());
}

function mailwebhook_fetch_inbound(int $id): ?array
{
    $stmt = mailwebhook_pdo()->prepare('SELECT * FROM inbounds WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function mailwebhook_fetch_inbound_attachments(int $inboundId): array
{
    $stmt = mailwebhook_pdo()->prepare(
        'SELECT id, filename, content_type, content_id, disposition, size_bytes, sha256, storage_path, created_at
           FROM inbound_attachments
          WHERE inbound_id = :inbound_id
          ORDER BY id'
    );
    $stmt->execute(['inbound_id' => $inboundId]);
    return $stmt->fetchAll();
}

function mailwebhook_pretty_json(?string $json): string
{
    $decoded = json_decode((string) $json, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return trim((string) $json);
    }

    $encoded = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $encoded === false ? trim((string) $json) : $encoded;
}

function mailwebhook_json_value_for_display(mixed $value): string
{
    if (is_array($value) || is_object($value)) {
        $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded === false ? '' : $encoded;
    }

    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }

    if ($value === null) {
        return 'null';
    }

    return (string) $value;
}

function mailwebhook_headers_for_display(?string $headersJson): array
{
    $decoded = json_decode((string) $headersJson, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return [];
    }

    $rows = [];
    foreach ($decoded as $name => $value) {
        $rows[] = [
            'name' => (string) $name,
            'value' => mailwebhook_json_value_for_display($value),
        ];
    }
    return $rows;
}

function mailwebhook_sanitize_email_html(?string $html): string
{
    $html = trim((string) $html);
    if ($html === '') {
        return '';
    }

    if (class_exists('HTMLPurifier') && class_exists('HTMLPurifier_Config')) {
        static $purifier = null;
        if (!$purifier instanceof HTMLPurifier) {
            $config = HTMLPurifier_Config::createDefault();
            $config->set('Cache.SerializerPath', sys_get_temp_dir());
            $config->set('Attr.AllowedFrameTargets', ['_blank']);
            $purifier = new HTMLPurifier($config);
        }
        return $purifier->purify($html);
    }

    $clean = preg_replace('#<(script|object|embed|iframe)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
    $clean = preg_replace('/\s+on[a-z0-9_-]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean) ?? $clean;
    $clean = preg_replace('/\s+(href|src)\s*=\s*("|\')\s*javascript:.*?\2/is', '', $clean) ?? $clean;
    $clean = preg_replace('/\s+(href|src)\s*=\s*[^\s>]*javascript:[^\s>]*/i', '', $clean) ?? $clean;
    return $clean;
}

function mailwebhook_cid_map_from_attachments(array $attachments): array
{
    $map = [];
    foreach ($attachments as $attachment) {
        $contentId = mailwebhook_normalize_content_id($attachment['content_id'] ?? null);
        if ($contentId !== '' && isset($attachment['id'])) {
            $map[strtolower($contentId)] = '/attachments/' . (int) $attachment['id'] . '/download';
        }
    }
    return $map;
}

function mailwebhook_resolve_cid_images(string $html, array $attachments): string
{
    $map = mailwebhook_cid_map_from_attachments($attachments);
    if (!$map) {
        return $html;
    }
    return preg_replace_callback(
        '/\bsrc\s*=\s*(["\'])cid:([^"\']+)\1/i',
        static function (array $matches) use ($map): string {
            $cid = strtolower(mailwebhook_normalize_content_id($matches[2]));
            if (!isset($map[$cid])) {
                return $matches[0];
            }
            return 'src=' . $matches[1] . $map[$cid] . $matches[1];
        },
        $html
    ) ?? $html;
}

function mailwebhook_email_html_document(?string $html, array $attachments = []): string
{
    $body = mailwebhook_sanitize_email_html(mailwebhook_resolve_cid_images((string) $html, $attachments));
    return '<!doctype html>'
        . '<html><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<base target="_blank">'
        . '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src \'self\' http: https: data: cid:; style-src \'unsafe-inline\'; font-src https: data:; base-uri \'none\'; form-action \'none\'">'
        . '<style>body{margin:16px;color:#1f2933;font:14px/1.55 system-ui,-apple-system,BlinkMacSystemFont,Segoe UI,sans-serif;}img{max-width:100%;height:auto;}table{max-width:100%;}pre{white-space:pre-wrap;word-break:break-word;}</style>'
        . '</head><body>' . $body . '</body></html>';
}

function mailwebhook_code_language_for_highlight(string $kind): string
{
    return match ($kind) {
        'html' => 'language-html',
        'json' => 'language-json',
        default => 'language-plaintext',
    };
}

function mailwebhook_mail_body_view_modes(array $mail, array $attachments = []): array
{
    $htmlBody = trim((string) ($mail['html_body'] ?? ''));
    $textBody = trim((string) ($mail['text_body'] ?? ''));
    $modes = [];

    if ($htmlBody !== '') {
        $modes[] = [
            'id' => 'html-preview',
            'label' => 'HTML 预览',
            'type' => 'iframe',
            'language' => '',
            'content' => mailwebhook_email_html_document($htmlBody, $attachments),
        ];
    }
    if ($textBody !== '') {
        $modes[] = [
            'id' => 'text-preview',
            'label' => 'Text 预览',
            'type' => 'text',
            'language' => '',
            'content' => $textBody,
        ];
    }
    if ($htmlBody !== '') {
        $modes[] = [
            'id' => 'html-source',
            'label' => 'HTML 源码',
            'type' => 'code',
            'language' => mailwebhook_code_language_for_highlight('html'),
            'content' => $htmlBody,
        ];
    }
    if ($textBody !== '') {
        $modes[] = [
            'id' => 'text-source',
            'label' => 'Text 源码',
            'type' => 'code',
            'language' => mailwebhook_code_language_for_highlight('text'),
            'content' => $textBody,
        ];
    }

    foreach ($modes as $index => $mode) {
        $modes[$index]['active'] = $index === 0;
    }
    return $modes;
}

function mailwebhook_render_mail_body_view(array $modes): string
{
    if (!$modes) {
        return '<div class="content-box text-secondary">无正文内容</div>';
    }

    ob_start();
    ?>
    <ul class="nav nav-tabs mail-view-tabs mb-3" role="tablist">
      <?php foreach ($modes as $mode): ?>
        <?php $paneId = 'mail-view-' . $mode['id']; ?>
        <li class="nav-item" role="presentation">
          <button class="nav-link <?= $mode['active'] ? 'active' : '' ?>" id="<?= mailwebhook_html_escape($paneId) ?>-tab" data-bs-toggle="tab" data-bs-target="#<?= mailwebhook_html_escape($paneId) ?>" type="button" role="tab" aria-controls="<?= mailwebhook_html_escape($paneId) ?>" aria-selected="<?= $mode['active'] ? 'true' : 'false' ?>"><?= mailwebhook_html_escape($mode['label']) ?></button>
        </li>
      <?php endforeach; ?>
    </ul>
    <div class="tab-content mb-4">
      <?php foreach ($modes as $mode): ?>
        <?php $paneId = 'mail-view-' . $mode['id']; ?>
        <div class="tab-pane fade <?= $mode['active'] ? 'show active' : '' ?>" id="<?= mailwebhook_html_escape($paneId) ?>" role="tabpanel" aria-labelledby="<?= mailwebhook_html_escape($paneId) ?>-tab" tabindex="0">
          <?php if ($mode['type'] === 'iframe'): ?>
            <iframe class="mail-frame" sandbox="allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" srcdoc="<?= mailwebhook_html_escape($mode['content']) ?>"></iframe>
          <?php elseif ($mode['type'] === 'code'): ?>
            <pre class="content-box code-box"><code class="<?= mailwebhook_html_escape($mode['language']) ?>"><?= mailwebhook_html_escape($mode['content']) ?></code></pre>
          <?php else: ?>
            <div class="content-box mail-readable"><?= mailwebhook_html_escape($mode['content']) ?></div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <?php
    return ob_get_clean();
}

function mailwebhook_handle_inbound_detail(int $id): never
{
    $mail = mailwebhook_fetch_inbound($id);
    if (!$mail) {
        mailwebhook_reject(404, 'inbound not found');
    }
    $box = (string) ($mail['mail_box'] ?? 'inbox');
    if (!isset($_GET['box'])) {
        $_GET['box'] = $box;
    }
    $attachments = mailwebhook_fetch_inbound_attachments($id);
    $headerRows = mailwebhook_headers_for_display($mail['headers_json'] ?? '');
    $prettyHeadersJson = mailwebhook_pretty_json($mail['headers_json'] ?? '');
    $bodyModes = mailwebhook_mail_body_view_modes($mail, $attachments);
    $returnHref = mailwebhook_inbounds_return_href($_GET);
    $active = mailwebhook_active_key_for_box($box);
    $timeLabel = $box === 'sent' ? '发送时间' : ($box === 'drafts' ? '保存时间' : '接收时间');

    ob_start();
    ?>
    <div class="d-flex align-items-center justify-content-between gap-3 mb-3">
      <div>
        <a class="small text-decoration-none" href="<?= mailwebhook_html_escape($returnHref) ?>">&larr; 返回列表</a>
        <h1 class="h4 mt-2 mb-1"><?= mailwebhook_html_escape($mail['subject'] ?: '(无标题)') ?></h1>
        <div class="text-secondary">#<?= (int) $mail['id'] ?> · <?= mailwebhook_html_escape(mailwebhook_mail_status_label((string) ($mail['mail_status'] ?? 'received'))) ?> · <?= mailwebhook_html_escape(mailwebhook_format_display_datetime($mail['received_at'])) ?></div>
      </div>
      <div class="d-flex align-items-center gap-2">
        <?php if ($box === 'drafts'): ?>
          <a class="btn btn-primary btn-sm" href="/compose?draft_id=<?= (int) $mail['id'] ?>">编辑草稿</a>
        <?php else: ?>
          <a class="btn btn-outline-primary btn-sm" href="/compose?reply_to=<?= (int) $mail['id'] ?>">回复</a>
        <?php endif; ?>
      </div>
    </div>

    <div class="row g-3 mb-3">
      <div class="col-12 col-xl-6">
        <div class="toolbar p-3 h-100">
          <dl class="row mb-0">
            <dt class="col-sm-3">发件人</dt><dd class="col-sm-9 text-break"><?= mailwebhook_html_escape($mail['envelope_from']) ?></dd>
            <dt class="col-sm-3">收件人</dt><dd class="col-sm-9 text-break"><?= mailwebhook_html_escape($mail['envelope_to']) ?></dd>
            <dt class="col-sm-3"><?= mailwebhook_html_escape($timeLabel) ?></dt><dd class="col-sm-9 text-break"><?= mailwebhook_html_escape(mailwebhook_format_display_datetime($mail['received_at'])) ?></dd>
            <dt class="col-sm-3">Message-ID</dt><dd class="col-sm-9 text-break mono"><?= mailwebhook_html_escape($mail['message_id']) ?></dd>
          </dl>
        </div>
      </div>
      <div class="col-12 col-xl-6">
        <div class="toolbar p-3 h-100">
          <h2 class="h6 mb-3">附件</h2>
          <?php if ($attachments): ?>
            <div class="list-group list-group-flush">
              <?php foreach ($attachments as $attachment): ?>
                <a class="list-group-item list-group-item-action d-flex justify-content-between gap-3 px-0" href="/attachments/<?= (int) $attachment['id'] ?>/download">
                  <span class="text-break"><?= mailwebhook_html_escape($attachment['filename'] ?: 'attachment') ?></span>
                  <span class="text-nowrap text-secondary mono"><?= mailwebhook_html_escape(mailwebhook_format_bytes($attachment['size_bytes'])) ?></span>
                </a>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <div class="text-secondary">无附件</div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <h2 class="h6">邮件正文</h2>
    <?= mailwebhook_render_mail_body_view($bodyModes) ?>
    <h2 class="h6">Headers</h2>
    <div class="table-wrap mb-3">
      <table class="table table-sm headers-table">
        <thead>
          <tr>
            <th style="width: 240px;">Name</th>
            <th>Value</th>
          </tr>
        </thead>
        <tbody>
          <?php if ($headerRows): ?>
            <?php foreach ($headerRows as $row): ?>
              <tr>
                <td class="mono text-break"><?= mailwebhook_html_escape($row['name']) ?></td>
                <td><pre class="header-value mono"><?= mailwebhook_html_escape($row['value']) ?></pre></td>
              </tr>
            <?php endforeach; ?>
          <?php else: ?>
            <tr><td colspan="2" class="text-secondary">无 headers</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
    <details class="mb-3">
      <summary class="small text-secondary">查看 pretty JSON</summary>
      <pre class="content-box code-box mt-2"><code class="<?= mailwebhook_code_language_for_highlight('json') ?>"><?= mailwebhook_html_escape($prettyHeadersJson) ?></code></pre>
    </details>
    <?php
    mailwebhook_render_layout('邮件详情', $active, ob_get_clean());
}
