<?php
declare(strict_types=1);

function mailwebhook_handle_compose(): never
{
    $senders = mailwebhook_enabled_sender_mailboxes();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        mailwebhook_handle_compose_post($senders);
    }

    $values = mailwebhook_blank_compose_values($senders);
    $heading = '写信';
    if (isset($_GET['reply_to']) && ctype_digit((string) $_GET['reply_to'])) {
        $mail = mailwebhook_fetch_inbound((int) $_GET['reply_to']);
        if (!$mail) {
            mailwebhook_reject(404, 'mail not found');
        }
        $values = mailwebhook_reply_compose_values($mail, $senders);
        $heading = '回复邮件';
    } elseif (isset($_GET['draft_id']) && ctype_digit((string) $_GET['draft_id'])) {
        $draft = mailwebhook_fetch_inbound((int) $_GET['draft_id']);
        if (!$draft || (string) ($draft['mail_box'] ?? '') !== 'drafts') {
            mailwebhook_reject(404, 'draft not found');
        }
        $values = mailwebhook_compose_values_from_draft($draft, $senders);
        $heading = '编辑草稿';
    }

    mailwebhook_render_compose_page($heading, $values, $senders, null);
}

function mailwebhook_handle_compose_post(array $senders): never
{
    $values = mailwebhook_compose_values_from_post($_POST, $senders);
    $action = (string) ($_POST['compose_action'] ?? 'send');
    try {
        if (!$senders) {
            throw new RuntimeException('还没有可用的发信身份');
        }
        if (!mailwebhook_sender_is_allowed($values['from'], $senders)) {
            throw new RuntimeException('请选择可用的发信身份');
        }

        $to = mailwebhook_parse_address_list($values['to']);
        $cc = mailwebhook_parse_address_list($values['cc']);
        $bcc = mailwebhook_parse_address_list($values['bcc']);
        $recipients = array_values(array_unique(array_merge($to, $cc, $bcc)));
        $inlineImages = mailwebhook_read_uploaded_inline_images($_FILES, $values['html_body'], $_POST['inline_image_cids'] ?? '[]');
        $attachments = array_merge($inlineImages, mailwebhook_read_uploaded_attachments($_FILES));
        $payload = mailwebhook_outbound_payload($values, $to, $cc, $bcc);

        if ($action === 'save_draft') {
            $id = mailwebhook_store_outbound_message($payload, $recipients, $attachments, 'drafts', 'draft', null);
            header('location: /inbounds/' . $id . '?box=drafts', true, 303);
            exit;
        }

        if (!$recipients) {
            throw new RuntimeException('请至少填写一个收件人');
        }

        $mime = mailwebhook_build_outbound_mime($payload, $attachments);
        mailwebhook_send_mime_via_sendmail($values['from'], $mime);
        $id = mailwebhook_store_outbound_message($payload, $recipients, $attachments, 'sent', 'sent', $mime);
        header('location: /inbounds/' . $id . '?box=sent', true, 303);
        exit;
    } catch (Throwable $exc) {
        mailwebhook_render_compose_page('写信', $values, $senders, $exc->getMessage());
    }
}

function mailwebhook_render_compose_page(string $heading, array $values, array $senders, ?string $error): never
{
    ob_start();
    ?>
    <div class="d-flex align-items-end justify-content-between gap-3 mb-3">
      <div>
        <h1 class="h4 mb-1"><?= mailwebhook_html_escape($heading) ?></h1>
      </div>
    </div>
    <?= mailwebhook_render_compose_form($values, $senders, $error) ?>
    <?php
    mailwebhook_render_layout($heading, 'compose', ob_get_clean());
}

function mailwebhook_render_compose_form(array $values, array $senders, ?string $error): string
{
    $ccClass = trim((string) ($values['cc'] ?? '')) !== '' ? 'filter-row collapse show' : 'filter-row collapse';
    $bccClass = trim((string) ($values['bcc'] ?? '')) !== '' ? 'filter-row collapse show' : 'filter-row collapse';
    $editorHtml = trim((string) ($values['html_body'] ?? '')) !== ''
        ? mailwebhook_sanitize_email_html((string) $values['html_body'])
        : mailwebhook_text_body_to_editor_html((string) ($values['text_body'] ?? ''));
    ob_start();
    ?>
    <form class="toolbar compose-form p-3" method="post" action="/compose" enctype="multipart/form-data">
      <?php if ($error !== null && $error !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= mailwebhook_html_escape($error) ?></div>
      <?php endif; ?>
      <div class="filter-row">
        <label class="form-label small text-secondary" for="from">发信身份</label>
        <div class="compose-sender-line d-flex align-items-center gap-2">
          <select class="form-select" id="from" name="from" required>
            <?php foreach ($senders as $sender): ?>
              <?php $address = (string) $sender['address']; ?>
              <option value="<?= mailwebhook_html_escape($address) ?>" <?= strcasecmp($address, (string) $values['from']) === 0 ? 'selected' : '' ?>>
                <?= mailwebhook_html_escape($sender['display_name'] ? $sender['display_name'] . ' <' . $address . '>' : $address) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <button class="btn btn-outline-secondary text-nowrap" type="button" data-bs-toggle="collapse" data-bs-target="#cc-row" aria-controls="cc-row">抄送</button>
          <button class="btn btn-outline-secondary text-nowrap" type="button" data-bs-toggle="collapse" data-bs-target="#bcc-row" aria-controls="bcc-row">密送</button>
        </div>
      </div>
      <div class="filter-row">
        <label class="form-label small text-secondary" for="to">收件人</label>
        <input class="form-control" id="to" name="to" value="<?= mailwebhook_html_escape($values['to']) ?>" placeholder="name@example.com">
      </div>
      <div id="cc-row" class="<?= $ccClass ?>">
        <label class="form-label small text-secondary" for="cc">抄送</label>
        <input class="form-control" id="cc" name="cc" value="<?= mailwebhook_html_escape($values['cc']) ?>" placeholder="copy@example.com">
      </div>
      <div id="bcc-row" class="<?= $bccClass ?>">
        <label class="form-label small text-secondary" for="bcc">密送</label>
        <input class="form-control" id="bcc" name="bcc" value="<?= mailwebhook_html_escape($values['bcc']) ?>" placeholder="hidden@example.com">
      </div>
      <div class="filter-row">
        <label class="form-label small text-secondary" for="subject">标题</label>
        <input class="form-control" id="subject" name="subject" value="<?= mailwebhook_html_escape($values['subject']) ?>">
      </div>
      <div class="filter-row">
        <label class="form-label small text-secondary" for="compose_html_editor">富文本正文</label>
        <div class="compose-editor-toolbar btn-group btn-group-sm mb-2" role="group" aria-label="富文本工具">
          <button class="btn btn-outline-secondary" type="button" data-compose-command="bold"><strong>B</strong></button>
          <button class="btn btn-outline-secondary" type="button" data-compose-command="italic"><em>I</em></button>
          <button class="btn btn-outline-secondary" type="button" data-compose-command="insertUnorderedList">列表</button>
          <button class="btn btn-outline-secondary" type="button" data-compose-command="createLink">链接</button>
          <button class="btn btn-outline-secondary" type="button" data-compose-insert-image>图片</button>
        </div>
        <div class="compose-rich-editor" id="compose_html_editor" contenteditable="true"><?= $editorHtml ?></div>
        <textarea class="d-none" id="text_body" name="text_body"><?= mailwebhook_html_escape($values['text_body']) ?></textarea>
        <textarea class="d-none" id="html_body" name="html_body"><?= mailwebhook_html_escape($values['html_body']) ?></textarea>
        <input type="hidden" id="inline_image_cids" name="inline_image_cids" value="[]">
        <div class="d-none" data-compose-inline-image-inputs>
          <input class="d-none" name="inline_images[]" type="file" accept="image/*" multiple disabled>
        </div>
      </div>
      <div class="filter-row">
        <label class="form-label small text-secondary" for="attachments">附件</label>
        <div data-compose-attachment-list>
          <input class="form-control" id="attachments" name="attachments[]" type="file" multiple>
        </div>
        <button class="btn btn-outline-secondary btn-sm mt-2" type="button" data-compose-add-attachment>添加附件</button>
      </div>
      <input type="hidden" name="in_reply_to" value="<?= mailwebhook_html_escape($values['in_reply_to']) ?>">
      <input type="hidden" name="references_header" value="<?= mailwebhook_html_escape($values['references_header']) ?>">
      <div class="filter-row filter-actions d-flex align-items-center gap-2">
        <button class="btn btn-primary" type="submit" name="compose_action" value="send">发送</button>
        <button class="btn btn-outline-secondary" type="submit" name="compose_action" value="save_draft">保存草稿</button>
      </div>
    </form>
    <?php
    return ob_get_clean();
}

function mailwebhook_text_body_to_editor_html(string $text): string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    $paragraphs = preg_split("/\n{2,}/", $text) ?: [$text];
    $html = '';
    foreach ($paragraphs as $paragraph) {
        $html .= '<p>' . nl2br(mailwebhook_html_escape(trim($paragraph)), false) . '</p>';
    }
    return $html;
}
