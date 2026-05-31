# yamails

中文 | [English](README.en.md)

`yamails` 是 **Yet Another Mail System** 的缩写。它是一个小型入站邮件系统，适合团队把工作邮箱收到的邮件转成 webhook，解析成人能阅读的内容，把附件保存到文件系统，并通过一个简单的 Web 后台查看。

这个项目刻意保持克制：

- 不需要自己维护公开 SMTP 收信服务；
- 不需要在源站维护邮件队列和反垃圾邮件栈；
- 不把完整 raw MIME 大对象塞进 MySQL；
- 使用 PHP-FPM + MySQL + Nginx，部署和排查都比较直接；
- 使用 Cloudflare Email Routing 和 Email Worker 把入站邮件转成带签名的 HTTPS webhook。
 

## 功能

- 通过 Cloudflare Email Routing 和 Email Worker 接收入站邮件。
- 使用 HMAC 验证 webhook 请求。
- 解析 MIME 邮件，提取主题、headers、文本正文、HTML 正文和附件。
- 附件文件保存到文件系统，邮件和附件元数据保存到 MySQL。
- 入站邮件列表支持分页、筛选、排序，以及 HTML / Text / 源码阅读模式。
- 后台支持写信、回复、保存草稿和查看已发送邮件；草稿和已发送复用同一张邮件表，用 box/status 区分。
- 写信页支持富文本 HTML 正文、自动生成纯文本正文、CID 内联图片、多个附件上传和发信身份选择。
- 附件列表支持分页、搜索和下载，下载通过 Nginx 内部路径加速。
- 支持工作邮箱名单管理和查看。
- 邮箱名单页显示每个邮箱对应的邮件数量，点击数量可直接跳到按收件人筛选后的入站邮件列表。
- 后台标题和展示时区可在界面中设置。
- 界面文案面向使用者，不暴露服务器路径、配置文件位置等内部细节。

## 目录结构

```text
yamails/
  app/php/receiver.php              PHP 入口文件，只负责加载模块并分发 HTTP 请求
  app/php/src/bootstrap.php         自动加载 Composer 和项目模块
  app/php/src/config.php            环境变量、配置文件、PDO、通用 HTTP 响应
  app/php/src/inbound.php           webhook 验签、邮件入库、MIME 解析、附件落盘
  app/php/src/mailboxes.php         PSK 保护的邮箱名单管理 API
  app/php/src/outbound.php          写信、回复、MIME 构造、sendmail 提交和草稿/已发送入库
  app/php/src/router.php            HTTP 路由分发
  app/php/src/dashboard/            后台布局、写信、列表、详情、附件和设置页面
  examples/php/                     PHP sendmail / SMTP 发信示例
  examples/go/                      Go sendmail / SMTP 发信示例
  sql/email_schema.sql              MySQL schema
  worker/email-to-webhook.mjs       Cloudflare Email Worker
  worker/wrangler.toml.example      Worker 配置示例
  scripts/install-origin.sh         在服务器本机执行，安装 webhook 源站
  scripts/install-dashboard.sh      在服务器本机执行，安装查看后台
  scripts/mailboxes.py              管理邮箱名单和 Cloudflare Email Routing 规则
  scripts/remote-install.sh         在本地执行，上传当前 checkout 并远程运行安装脚本
```

## 架构

```mermaid
flowchart TD
  A["发件人<br/>user@example.net"] --> B["Cloudflare Email Routing"]
  B --> C["Email Worker<br/>raw MIME + metadata"]
  C --> D["签名 HTTPS webhook<br/>/email/inbound"]
  D --> E["PHP-FPM 应用"]
  E --> F["MySQL<br/>邮件 / 邮箱 / 附件元数据"]
  E --> G["文件系统<br/>附件文件"]
  E --> K["Postfix + OpenDKIM<br/>出站发送"]
  H["浏览器"] --> I["Nginx Basic Auth"]
  I --> E
  E --> J["Nginx 内部文件响应<br/>附件下载"]
  J --> H
  K --> L["公网收件方"]

  style A fill:#d7e8ff,stroke:#6d95c7,color:#10263f
  style B fill:#fff1b8,stroke:#c99a2e,color:#332400
  style C fill:#d6f5e3,stroke:#62aa78,color:#12351f
  style D fill:#d8f3f0,stroke:#58a8a0,color:#123532
  style E fill:#e7f0ff,stroke:#6d95c7,color:#10263f
  style F fill:#f5dcff,stroke:#a879bf,color:#32183d
  style G fill:#ffe2c6,stroke:#d4853d,color:#3f220b
  style H fill:#d7e8ff,stroke:#6d95c7,color:#10263f
  style I fill:#f5dcff,stroke:#a879bf,color:#32183d
  style J fill:#e7f0ff,stroke:#6d95c7,color:#10263f
  style K fill:#ffe2c6,stroke:#d4853d,color:#3f220b
  style L fill:#d6f5e3,stroke:#62aa78,color:#12351f
```

## 请求流程

```mermaid
sequenceDiagram
  participant Sender as 发件人
  participant CF as Cloudflare Email Routing
  participant Worker as Email Worker
  participant App as yamails PHP 应用
  participant DB as MySQL
  participant FS as 附件存储

  Sender->>CF: 发送邮件到 support@example.com
  CF->>Worker: 调用 email handler
  Worker->>Worker: 检查 raw MIME 大小
  Worker->>App: POST 签名 JSON webhook
  App->>App: 验证 HMAC 并解析 MIME
  App->>DB: 保存邮件和元数据
  App->>FS: 保存附件文件
  App-->>Worker: 202 Accepted
```

## 运行要求

- Ubuntu 24.04 或相近 Linux 服务器
- Nginx
- PHP-FPM 8.2+
- MySQL 8+
- Composer
- Postfix / OpenDKIM，`install-origin.sh` 会安装并配置为仅本机出站
- Cloudflare 账号，并为你的域名启用 Email Routing
- Wrangler CLI，用于部署 Cloudflare Worker

安装脚本是可读、可改的部署辅助脚本，不是包管理器。执行前建议先打开脚本确认路径、域名和权限策略符合你的服务器。

## 快速开始

先在服务器上 clone 项目，然后在服务器本机执行安装脚本：

```bash
git clone https://github.com/etng/yamails.git
cd yamails
```

准备 webhook secret：

```bash
openssl rand -hex 32
```

安装 webhook 源站：

```bash
WEBHOOK_SECRET=replace-with-a-long-random-secret \
ROOT_DOMAIN=example.com \
WWW_DOMAIN=www.example.com \
MAIL_DOMAIN=example.com \
sudo -E scripts/install-origin.sh --yes
```

`install-origin.sh` 会同时完成：

- 部署 `/email/inbound` webhook 和 `/email/admin/mailboxes` 管理 API；
- 初始化 MySQL schema、附件目录、webhook secret 和 admin PSK；
- 安装 Nginx、PHP-FPM、MySQL；
- 安装 Postfix 和 OpenDKIM，并把 Postfix 配成只监听本机 loopback；
- 生成 DKIM key，并在脚本输出中打印 SPF、DKIM、DMARC、PTR/rDNS 等后续 DNS 配置建议。

安装查看后台：

```bash
UI_PASSWORD=replace-with-a-dashboard-password \
DASHBOARD_DOMAIN=mail.example.com \
sudo -E scripts/install-dashboard.sh --yes
```

如果你希望在本地机器上触发远程安装，使用单独的远程脚本：

```bash
HOST=root@203.0.113.10 \
WEBHOOK_SECRET=replace-with-a-long-random-secret \
ROOT_DOMAIN=example.com \
WWW_DOMAIN=www.example.com \
MAIL_DOMAIN=example.com \
scripts/remote-install.sh origin --yes

HOST=root@203.0.113.10 \
UI_PASSWORD=replace-with-a-dashboard-password \
DASHBOARD_DOMAIN=mail.example.com \
scripts/remote-install.sh dashboard --yes
```

远程脚本只负责上传当前 checkout 并在服务器上执行对应的 `install-*.sh`，实际安装逻辑仍然在服务器侧脚本里。

部署 Worker：

```bash
cp worker/wrangler.toml.example worker/wrangler.toml
cd worker
wrangler secret put WEBHOOK_URL
wrangler secret put WEBHOOK_SECRET
wrangler deploy
```

`WEBHOOK_URL` 示例：

```text
https://example.com/email/inbound
```

在 Cloudflare Email Routing 中添加路由规则：

```text
support@example.com -> Send to Worker -> yamails-email-to-webhook
sales@example.com   -> Send to Worker -> yamails-email-to-webhook
```

也可以用脚本管理邮箱名单和 Cloudflare Email Routing 规则：

```bash
MAIL_ADMIN_PSK=replace-with-admin-psk \
MAIL_ADMIN_URL=https://example.com/email/admin/mailboxes \
MAIL_DOMAIN=example.com \
CF_WORKER=yamails-email-to-webhook \
python3 scripts/mailboxes.py add support \
  --display-name "Support" \
  --staff-name "Alice" \
  --department "Ops"

MAIL_ADMIN_PSK=replace-with-admin-psk \
MAIL_DOMAIN=example.com \
python3 scripts/mailboxes.py list

MAIL_ADMIN_PSK=replace-with-admin-psk \
MAIL_DOMAIN=example.com \
python3 scripts/mailboxes.py disable support
```

如果当前机器已经登录 Wrangler，`add` 默认会创建 Cloudflare Email Routing 规则；只想写入数据库时加 `--no-cf`。批量补齐缺失规则可以运行：

```bash
MAIL_ADMIN_PSK=replace-with-admin-psk \
MAIL_DOMAIN=example.com \
python3 scripts/mailboxes.py sync-cf
```

## 出站发信

`install-origin.sh` 默认安装出站能力：本机程序可以通过 `/usr/sbin/sendmail` 或 `127.0.0.1:25` 提交邮件，Postfix 负责出站投递，OpenDKIM 负责签名。Postfix 默认只监听 loopback，不对公网开放 SMTP。

查看后台也提供一个简要写信界面：

- `/compose`：写信，支持发信身份、收件人、抄送、密送、标题、纯文本正文、富文本 HTML 正文和附件。
- 抄送和密送默认收起，通过发信身份旁边的按钮展开。
- 正文默认编辑富文本 HTML，提交时自动生成 `text/plain` 版本，后端也会兜底转换。
- 富文本中的图片使用邮件标准的 `cid:` 方式发送：HTML 引用 `cid:...`，图片 MIME part 带 `Content-ID` 和 `Content-Disposition: inline`，整段 HTML 和内联图片放在 `multipart/related` 中。
- `/inbounds?box=drafts`：草稿箱，点击草稿详情可以继续编辑。
- `/inbounds?box=sent`：已发送。
- 邮件详情页的“回复”会预填收件人、`Re:` 标题、`In-Reply-To` 和 `References`。项目暂不提供联系人管理和会话线程视图。

草稿只保存到 MySQL，不调用 sendmail。发送成功后会把发送记录和附件元数据保存到 MySQL，附件文件仍落在文件系统中。

PHP sendmail 示例：

```bash
MAIL_FROM=web@example.com \
MAIL_TO=user@example.net \
MAIL_SUBJECT='PHP sendmail test' \
MAIL_BODY='Hello from yamails.' \
php examples/php/sendmail.php
```

PHP SMTP 示例：

```bash
MAIL_FROM=web@example.com \
MAIL_TO=user@example.net \
SMTP_HOST=127.0.0.1 \
SMTP_PORT=25 \
SMTP_ENCRYPTION=none \
php examples/php/smtp.php
```

Go sendmail / SMTP 示例：

```bash
MAIL_FROM=web@example.com MAIL_TO=user@example.net go run ./examples/go/sendmail
MAIL_FROM=web@example.com MAIL_TO=user@example.net SMTP_HOST=127.0.0.1 SMTP_PORT=25 SMTP_ENCRYPTION=none go run ./examples/go/smtp
```

如果要改用第三方 SMTP relay，把 `SMTP_HOST`、`SMTP_PORT`、`SMTP_ENCRYPTION=starttls`、`SMTP_USERNAME`、`SMTP_PASSWORD` 设置成服务商提供的值。

## 配置

常用 Worker 配置：

| 名称 | 作用 |
| --- | --- |
| `MAX_RAW_BYTES` | Worker 接受的 raw MIME 最大大小，示例值是 10 MiB。 |
| `REJECT_ON_WEBHOOK_FAILURE` | 设为 `1` 时，webhook 返回非 2xx 会拒收邮件。 |
| `FORWARD_TO_ON_FAILURE` | webhook 失败时可选的已验证备份转发地址。 |
| `FORWARD_TO_ON_SUCCESS` | 成功处理后可选的已验证备份转发地址。 |

常用应用配置：

| 名称 | 作用 |
| --- | --- |
| `EMAIL_DB_DSN` | MySQL PDO DSN。 |
| `EMAIL_DB_USER` | 最小权限 MySQL 用户。 |
| `EMAIL_DB_PASSWORD` | MySQL 密码。 |
| `EMAIL_ATTACHMENT_DIR` | 附件存储根目录。 |
| `EMAIL_SETTINGS_FILE` | 后台设置文件。 |
| `MAIL_DOMAIN` | 邮箱 API 使用的默认域名。 |
| `MAIL_ADMIN_PSK` | 邮箱管理脚本访问 admin API 的共享密钥。 |
| `SENDMAIL_PATH` | 写信界面调用的 sendmail 路径，默认 `/usr/sbin/sendmail`。 |
| `MAX_OUTBOUND_UPLOAD_BYTES` | 写信附件总大小限制，默认 `10485760`。 |

## 邮箱 API

应用提供一个使用 PSK 保护的小型邮箱管理 API，便于自动化：

```text
GET    /email/admin/mailboxes
POST   /email/admin/mailboxes
PATCH  /email/admin/mailboxes/{address}
DELETE /email/admin/mailboxes/{address}
```

后台使用者可以在 `/mailboxes` 查看邮箱记录。每行会显示已保存的入站邮件数量，并链接到 `/inbounds?box=inbox&to=<address>`。

## 存储模型

MySQL 保存：

- 邮箱记录；
- 邮件元数据；`mail_box` 区分 `inbox`、`drafts`、`sent`；
- 解码后的主题和选定 headers；
- text / HTML 正文；
- 附件元数据；
- raw MIME 的 SHA-256 哈希，用于去重。

文件系统保存附件文件。应用不把完整 raw MIME 存进 MySQL。

## 大小限制

Worker 示例默认接受 10 MiB raw MIME：

```toml
MAX_RAW_BYTES = "10485760"
```

Nginx webhook 入口使用 `client_max_body_size 32m`，因为 Worker 发送的是 base64 JSON，比原始 raw MIME 更大。

后台写信入口同样使用 `client_max_body_size 32m`，安装脚本会为 PHP-FPM 设置 `upload_max_filesize=12M` 和 `post_max_size=16M`。应用层默认限制单封邮件附件总量 10 MiB，可通过 `MAX_OUTBOUND_UPLOAD_BYTES` 调整。

## 安全注意事项

- webhook 应使用 HTTPS。
- 不要把 `WEBHOOK_SECRET`、`MAIL_ADMIN_PSK`、数据库密码提交到 git。
- 使用最小权限数据库用户。
- 后台 Basic Auth 应放在 TLS 后面。
- 在确认 webhook 稳定前，建议保持 `REJECT_ON_WEBHOOK_FAILURE=0`，或者配置备份转发地址。
- 如果要把后台开放给更多使用者，应先复核 HTML 邮件清洗策略。

## 公开文档卫生

示例统一使用 `example.com`、`203.0.113.10` 等占位符。不要在公开文档、示例配置或 issue 中发布真实域名、IP、账号 ID、个人邮箱、本地路径、密钥或服务商账号名称。

## License

MIT.
