<?php
declare(strict_types=1);

function mailwebhook_html_escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}


function mailwebhook_normalize_pagination(array $query): array
{
    $page = max(1, (int) ($query['page'] ?? 1));
    $perPage = (int) ($query['per_page'] ?? 20);
    if ($perPage <= 0) {
        $perPage = 20;
    }
    $perPage = min(100, max(10, $perPage));
    return [
        'page' => $page,
        'per_page' => $perPage,
        'offset' => ($page - 1) * $perPage,
    ];
}

function mailwebhook_build_inbound_filter(array $query): array
{
    $where = ['mail_box = :mail_box'];
    $params = ['mail_box' => mailwebhook_mail_box_from_query($query)];

    $subject = trim((string) ($query['q'] ?? ''));
    if ($subject !== '') {
        $where[] = 'subject LIKE :subject';
        $params['subject'] = '%' . $subject . '%';
    }

    $sender = trim((string) ($query['from'] ?? ''));
    if ($sender !== '') {
        $where[] = 'envelope_from LIKE :envelope_from';
        $params['envelope_from'] = '%' . $sender . '%';
    }

    $recipient = trim((string) ($query['to'] ?? ''));
    if ($recipient !== '') {
        $where[] = 'envelope_to LIKE :envelope_to';
        $params['envelope_to'] = '%' . $recipient . '%';
    }

    $receivedFrom = mailwebhook_datetime_filter_value($query['received_from'] ?? null, false);
    if ($receivedFrom !== null) {
        $where[] = 'received_at >= :received_from';
        $params['received_from'] = $receivedFrom;
    }

    $receivedTo = mailwebhook_datetime_filter_value($query['received_to'] ?? null, true);
    if ($receivedTo !== null) {
        $where[] = 'received_at <= :received_to';
        $params['received_to'] = $receivedTo;
    }

    $hasAttachment = (string) ($query['has_attachment'] ?? '');
    if ($hasAttachment === '1' || $hasAttachment === '0') {
        $where[] = 'has_attachments = :has_attachments';
        $params['has_attachments'] = (int) $hasAttachment;
    }

    return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
}

function mailwebhook_datetime_filter_value(mixed $value, bool $endOfMinuteOrDay): ?string
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return null;
    }

    $hasTime = str_contains($raw, 'T') || preg_match('/\d{1,2}:\d{2}/', $raw) === 1;
    try {
        $date = new DateTimeImmutable($raw, mailwebhook_display_timezone());
    } catch (Exception) {
        return null;
    }

    if ($endOfMinuteOrDay) {
        $date = $hasTime ? $date->setTime((int) $date->format('H'), (int) $date->format('i'), 59) : $date->setTime(23, 59, 59);
    } elseif (!$hasTime) {
        $date = $date->setTime(0, 0, 0);
    }

    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function mailwebhook_bind_params(PDOStatement $stmt, array $params): void
{
    foreach ($params as $name => $value) {
        $type = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
        $stmt->bindValue(':' . $name, $value, $type);
    }
}

function mailwebhook_query_count(PDO $pdo, string $tableSql, string $where, array $params): int
{
    $stmt = $pdo->prepare("SELECT COUNT(*) AS total FROM {$tableSql} {$where}");
    mailwebhook_bind_params($stmt, $params);
    $stmt->execute();
    $row = $stmt->fetch();
    return $row ? (int) $row['total'] : 0;
}

function mailwebhook_allowed_mail_boxes(): array
{
    return [
        'inbox' => '入站邮件',
        'drafts' => '草稿箱',
        'sent' => '已发送',
    ];
}

function mailwebhook_mail_box_from_query(array $query): string
{
    $box = (string) ($query['box'] ?? 'inbox');
    return array_key_exists($box, mailwebhook_allowed_mail_boxes()) ? $box : 'inbox';
}

function mailwebhook_mail_box_label(string $box): string
{
    return mailwebhook_allowed_mail_boxes()[$box] ?? mailwebhook_allowed_mail_boxes()['inbox'];
}

function mailwebhook_active_key_for_box(string $box): string
{
    return match ($box) {
        'drafts' => 'drafts',
        'sent' => 'sent',
        default => 'inbounds',
    };
}

function mailwebhook_total_pages(int $total, int $perPage): int
{
    return max(1, (int) ceil($total / max(1, $perPage)));
}

function mailwebhook_query_string(array $query, array $overrides = []): string
{
    $merged = array_merge($query, $overrides);
    foreach ($merged as $key => $value) {
        if ($value === null || $value === '') {
            unset($merged[$key]);
        }
    }
    return http_build_query($merged);
}

function mailwebhook_path_with_query(string $path, array $query, array $overrides = []): string
{
    $queryString = mailwebhook_query_string($query, $overrides);
    return $queryString === '' ? $path : $path . '?' . $queryString;
}

function mailwebhook_project_github_url(): string
{
    return YAMAILS_GITHUB_URL;
}

function mailwebhook_footer_html(): string
{
    $githubUrl = mailwebhook_html_escape(mailwebhook_project_github_url());

    return '<footer class="container-fluid app-shell app-footer pb-4"><div class="app-footer-inner">'
        . '<div class="app-footer-copy small">'
        . '<div class="app-footer-label">开源项目</div>'
        . '<div><span class="fw-semibold text-body">yamails</span> 托管在 GitHub。觉得这个邮件后台有用，欢迎给项目点 Star。</div>'
        . '</div>'
        . '<a class="btn btn-outline-dark btn-sm app-footer-star" href="' . $githubUrl . '" target="_blank" rel="noopener noreferrer" aria-label="在 GitHub 上查看 yamails 并点 Star">'
        . '<span class="fw-semibold">GitHub</span><span>Star yamails</span>'
        . '</a>'
        . '</div></footer>';
}

function mailwebhook_inbound_detail_href(int $id, array $query): string
{
    return mailwebhook_path_with_query('/inbounds/' . $id, $query);
}

function mailwebhook_inbounds_return_href(array $query): string
{
    return mailwebhook_path_with_query('/inbounds', $query);
}

function mailwebhook_mailbox_inbounds_href(string $address): string
{
    return mailwebhook_path_with_query('/inbounds', [], ['box' => 'inbox', 'to' => $address]);
}

function mailwebhook_mailbox_count_link(string $address, int $count): string
{
    $href = mailwebhook_mailbox_inbounds_href($address);
    return '<a href="' . mailwebhook_html_escape($href) . '">' . (int) $count . '</a>';
}

function mailwebhook_hidden_query_inputs(array $query, array $exclude = []): string
{
    $html = '';
    $excluded = array_fill_keys($exclude, true);
    foreach ($query as $key => $value) {
        if (isset($excluded[(string) $key]) || $value === null || $value === '') {
            continue;
        }
        if (is_array($value)) {
            continue;
        }
        $html .= '<input type="hidden" name="' . mailwebhook_html_escape($key) . '" value="' . mailwebhook_html_escape($value) . '">';
    }
    return $html;
}

function mailwebhook_render_layout(string $title, string $active, string $content): never
{
    $appTitle = mailwebhook_app_title();
    $items = [
        'compose' => ['/compose', '写信'],
        'inbounds' => ['/inbounds?box=inbox', '入站邮件'],
        'drafts' => ['/inbounds?box=drafts', '草稿箱'],
        'sent' => ['/inbounds?box=sent', '已发送'],
        'attachments' => ['/attachments', '附件'],
        'mailboxes' => ['/mailboxes', '邮箱名单'],
        'settings' => ['/settings', '设置'],
    ];

    ob_start();
    ?>
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= mailwebhook_html_escape($title) ?> - <?= mailwebhook_html_escape($appTitle) ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.11.1/styles/github.min.css" rel="stylesheet">
  <style>
    :root {
      --ec-ink: #1f2933;
      --ec-muted: #65758b;
      --ec-line: #d8e0ea;
      --ec-accent: #2b6cb0;
      --ec-wash: #f5f8fb;
    }
    body {
      color: var(--ec-ink);
      background: var(--ec-wash);
      font-size: 14px;
    }
    .navbar {
      border-bottom: 1px solid var(--ec-line);
      background: #fdfefe;
    }
    .app-shell {
      max-width: 1480px;
    }
    .toolbar {
      background: #fdfefe;
      border: 1px solid var(--ec-line);
      border-radius: 8px;
    }
    .filter-row + .filter-row {
      margin-top: 12px;
    }
    .filter-actions {
      padding-top: 4px;
    }
    .time-range-inputs {
      flex-wrap: wrap;
    }
    .time-range-inputs input {
      max-width: 260px;
    }
    .table-wrap {
      background: #fdfefe;
      border: 1px solid var(--ec-line);
      border-radius: 8px;
      overflow: hidden;
    }
    .table {
      margin-bottom: 0;
    }
    .table thead th {
      color: #465668;
      background: #edf3f8;
      border-bottom-color: var(--ec-line);
      font-size: 12px;
      font-weight: 700;
      white-space: nowrap;
    }
    .table td {
      vertical-align: middle;
    }
    .subject-cell {
      max-width: 520px;
    }
    .mono {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
    }
    .content-box {
      max-height: 520px;
      overflow: auto;
      white-space: pre-wrap;
      word-break: break-word;
      background: #fdfefe;
      border: 1px solid var(--ec-line);
      border-radius: 8px;
      padding: 16px;
    }
    .code-box {
      display: block;
      margin: 0;
    }
    .code-box code {
      background: transparent;
      padding: 0;
      white-space: pre-wrap;
      word-break: break-word;
    }
    .mail-frame {
      width: 100%;
      min-height: 560px;
      border: 1px solid var(--ec-line);
      border-radius: 8px;
      background: #fff;
    }
    .mail-readable {
      min-height: 260px;
      max-height: 720px;
    }
    .mail-view-tabs .nav-link {
      font-size: 13px;
    }
    .compose-form {
      max-width: 980px;
    }
    .compose-textarea {
      min-height: 180px;
    }
    .compose-sender-line {
      flex-wrap: wrap;
    }
    .compose-sender-line .form-select {
      min-width: min(100%, 360px);
      flex: 1 1 360px;
    }
    .compose-rich-editor {
      min-height: 260px;
      overflow: auto;
      background: #fff;
      border: 1px solid var(--ec-line);
      border-radius: 8px;
      padding: 14px;
    }
    .compose-rich-editor img {
      max-width: 100%;
      height: auto;
    }
    .compose-rich-editor:focus {
      border-color: var(--ec-accent);
      box-shadow: 0 0 0 .2rem rgba(43, 108, 176, .12);
      outline: none;
    }
    .compose-editor-toolbar {
      flex-wrap: wrap;
    }
    .sort-link {
      color: inherit;
      display: inline-flex;
      align-items: center;
      gap: 4px;
      text-decoration: none;
    }
    .sort-link:hover {
      color: var(--ec-accent);
      text-decoration: underline;
    }
    .sort-indicator {
      color: var(--ec-accent);
      font-size: 11px;
      font-weight: 700;
    }
    .headers-table td {
      vertical-align: top;
    }
    .header-value {
      margin: 0;
      white-space: pre-wrap;
      word-break: break-word;
    }
    .pagination .page-link {
      color: var(--ec-accent);
    }
    .pagination .page-current {
      display: block;
      min-width: 30px;
      padding: .25rem .5rem;
      color: var(--ec-ink);
      font-weight: 700;
      line-height: 1.5;
      text-align: center;
    }
    .pager-bar {
      flex-wrap: wrap;
    }
    .per-page-form {
      min-width: 190px;
    }
    .app-footer {
      color: var(--ec-muted);
    }
    .app-footer-inner {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      border-top: 1px solid var(--ec-line);
      padding-top: 16px;
    }
    .app-footer-copy {
      max-width: 72ch;
    }
    .app-footer-label {
      color: var(--ec-accent);
      font-weight: 700;
      margin-bottom: 2px;
    }
    .app-footer-star {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      min-height: 36px;
      white-space: nowrap;
    }
    .app-footer-star:hover {
      color: var(--ec-accent);
      border-color: var(--ec-accent);
    }
    @media (max-width: 575.98px) {
      .app-footer-inner {
        align-items: flex-start;
        flex-direction: column;
      }
    }
  </style>
</head>
<body>
  <nav class="navbar navbar-expand-lg sticky-top">
    <div class="container-fluid app-shell">
      <a class="navbar-brand fw-semibold" href="/inbounds"><?= mailwebhook_html_escape($appTitle) ?></a>
      <div class="navbar-nav">
        <?php foreach ($items as $key => [$href, $label]): ?>
          <a class="nav-link <?= $active === $key ? 'active fw-semibold' : '' ?>" href="<?= mailwebhook_html_escape($href) ?>"><?= mailwebhook_html_escape($label) ?></a>
        <?php endforeach; ?>
      </div>
    </div>
  </nav>
  <main class="container-fluid app-shell py-4">
    <?= $content ?>
  </main>
  <?= mailwebhook_footer_html() ?>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.11.1/highlight.min.js"></script>
  <script>
    document.addEventListener('DOMContentLoaded', function () {
      if (window.hljs) {
        window.hljs.highlightAll();
      }
      document.querySelectorAll('.compose-form').forEach(function (form) {
        var editor = form.querySelector('#compose_html_editor');
        var htmlInput = form.querySelector('#html_body');
        var textInput = form.querySelector('#text_body');
        var inlineCidInput = form.querySelector('#inline_image_cids');
        var inlineImageInputs = form.querySelector('[data-compose-inline-image-inputs]');
        var insertImageButton = form.querySelector('[data-compose-insert-image]');
        var attachmentList = form.querySelector('[data-compose-attachment-list]');
        var addAttachmentButton = form.querySelector('[data-compose-add-attachment]');
        var inlineImages = [];
        if (!editor || !htmlInput || !textInput) {
          return;
        }
        var htmlToPlainText = function (html) {
          var box = document.createElement('div');
          box.innerHTML = html;
          box.querySelectorAll('br').forEach(function (node) {
            node.replaceWith(document.createTextNode('\n'));
          });
          box.querySelectorAll('p, div, blockquote, li, tr, h1, h2, h3, h4, h5, h6').forEach(function (node) {
            node.appendChild(document.createTextNode('\n\n'));
          });
          return (box.textContent || '')
            .replace(/[ \t]+\n/g, '\n')
            .replace(/\n[ \t]+/g, '\n')
            .replace(/\n{3,}/g, '\n\n')
            .trim();
        };
        var syncHtml = function () {
          var clone = editor.cloneNode(true);
          clone.querySelectorAll('img[data-yamails-cid]').forEach(function (image) {
            var cid = image.getAttribute('data-yamails-cid');
            if (cid) {
              image.setAttribute('src', 'cid:' + cid);
            }
          });
          htmlInput.value = clone.innerHTML;
          textInput.value = htmlToPlainText(htmlInput.value);
          if (inlineCidInput) {
            inlineCidInput.value = JSON.stringify(inlineImages);
          }
        };
        form.addEventListener('submit', syncHtml);
        form.querySelectorAll('[data-compose-command]').forEach(function (button) {
          button.addEventListener('click', function () {
            var command = button.getAttribute('data-compose-command');
            var value = null;
            if (command === 'createLink') {
              value = window.prompt('链接地址');
              if (!value) {
                return;
              }
            }
            editor.focus();
            document.execCommand(command, false, value);
            syncHtml();
          });
        });
        editor.addEventListener('input', syncHtml);
        if (addAttachmentButton && attachmentList) {
          addAttachmentButton.addEventListener('click', function () {
            var input = document.createElement('input');
            input.className = 'form-control mt-2';
            input.name = 'attachments[]';
            input.type = 'file';
            input.multiple = true;
            attachmentList.appendChild(input);
          });
        }
        if (insertImageButton && inlineImageInputs) {
          insertImageButton.addEventListener('click', function () {
            var input = document.createElement('input');
            input.className = 'd-none';
            input.name = 'inline_images[]';
            input.type = 'file';
            input.accept = 'image/*';
            input.multiple = true;
            inlineImageInputs.appendChild(input);
            input.addEventListener('change', function () {
              Array.prototype.forEach.call(input.files || [], function (file) {
                if (!file.type || file.type.indexOf('image/') !== 0) {
                  return;
                }
                var cid = 'img-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2) + '@yamails.local';
                inlineImages.push({ cid: cid, name: file.name });
                var image = document.createElement('img');
                image.src = URL.createObjectURL(file);
                image.alt = file.name;
                image.setAttribute('data-yamails-cid', cid);
                editor.focus();
                editor.appendChild(image);
                editor.appendChild(document.createTextNode(' '));
              });
              syncHtml();
            });
            input.click();
          });
        }
      });
    });
  </script>
</body>
</html>
    <?php
    http_response_code(200);
    header('content-type: text/html; charset=utf-8');
    echo ob_get_clean();
    exit;
}

function mailwebhook_render_pagination(string $path, array $query, int $page, int $perPage, int $total): string
{
    $totalPages = mailwebhook_total_pages($total, $perPage);

    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    $html = '<nav class="pager-bar d-flex align-items-center justify-content-between gap-3" aria-label="分页">';
    $html .= '<div class="small text-secondary">共 ' . $total . ' 条，第 ' . $page . ' / ' . $totalPages . ' 页</div>';
    $html .= '<div class="d-flex align-items-center gap-2 flex-wrap">';
    $html .= mailwebhook_render_per_page_form($path, $query, $perPage);

    if ($totalPages <= 1) {
        $html .= '</div></nav>';
        return $html;
    }

    $html .= '<ul class="pagination pagination-sm mb-0">';
    $html .= mailwebhook_page_item($path, $query, 1, '首页', $page <= 1);
    $html .= mailwebhook_page_item($path, $query, max(1, $page - 1), '上一页', $page <= 1);
    if ($start > 1) {
        $html .= '<li class="page-item disabled"><span class="page-link">...</span></li>';
    }
    for ($candidate = $start; $candidate <= $end; $candidate++) {
        $html .= mailwebhook_page_item($path, $query, $candidate, (string) $candidate, false, $candidate === $page);
    }
    if ($end < $totalPages) {
        $html .= '<li class="page-item disabled"><span class="page-link">...</span></li>';
    }
    $html .= mailwebhook_page_item($path, $query, min($totalPages, $page + 1), '下一页', $page >= $totalPages);
    $html .= mailwebhook_page_item($path, $query, $totalPages, '末页', $page >= $totalPages);
    $html .= '</ul></div></nav>';
    return $html;
}

function mailwebhook_render_per_page_form(string $path, array $query, int $perPage): string
{
    $html = '<form class="per-page-form d-flex align-items-center gap-2" method="get" action="' . mailwebhook_html_escape($path) . '">';
    $html .= mailwebhook_hidden_query_inputs($query, ['page', 'per_page']);
    $html .= '<input type="hidden" name="page" value="1">';
    $html .= '<label class="small text-secondary text-nowrap" for="per_page_bottom">每页</label>';
    $html .= '<select class="form-select form-select-sm" id="per_page_bottom" name="per_page" onchange="this.form.submit()">';
    foreach ([10, 20, 50, 100] as $size) {
        $selected = $perPage === $size ? ' selected' : '';
        $html .= '<option value="' . $size . '"' . $selected . '>' . $size . '</option>';
    }
    $html .= '</select>';
    $html .= '</form>';
    return $html;
}

function mailwebhook_page_item(string $path, array $query, int $targetPage, string $label, bool $disabled, bool $active = false): string
{
    $class = 'page-item';
    if ($disabled) {
        $class .= ' disabled';
    }
    if ($active) {
        $class .= ' active';
        return '<li class="' . $class . '" aria-current="page"><span class="page-current">' . mailwebhook_html_escape($label) . '</span></li>';
    }
    if ($disabled) {
        return '<li class="' . $class . '"><span class="page-link">' . mailwebhook_html_escape($label) . '</span></li>';
    }
    $href = $path . '?' . mailwebhook_query_string($query, ['page' => $targetPage]);
    return '<li class="' . $class . '"><a class="page-link" href="' . mailwebhook_html_escape($href) . '">' . mailwebhook_html_escape($label) . '</a></li>';
}
