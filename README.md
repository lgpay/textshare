# TextShare

一个轻量、简洁、开箱即用的在线文本分享工具。

TextShare 适合快速记录、临时分享、跨设备查看纯文本内容：打开网页即可使用，无需注册，无需数据库，部署成本低。

## 特性

- **轻量部署**：单文件 PHP 应用，数据直接存储为本地文件
- **即开即用**：访问站点即可自动创建一个新的笔记地址
- **自动保存**：编辑后自动保存并显示保存状态，失败会明确提示，关页面前会尽量补发未保存内容
- **只读 / 编辑切换**：已存在笔记默认以只读方式打开，可手动切换到编辑模式
- **便于分享**：支持复制内容、复制链接、生成二维码；一键清除内容并释放链接
- **多端可用**：兼容桌面端和移动端浏览器
- **原始文本输出**：支持直接获取笔记纯文本内容，适合命令行或脚本调用

---

## 项目结构

```text
.
├── index.php      # 主程序
├── 404.html       # 自定义 404 页（可选，服务器层配置）
├── .htaccess      # Apache 重写规则
├── _tmp/          # 笔记存储目录（内容不进 Git）
├── favicon.ico / favicon.svg
├── LICENSE        # Apache-2.0
└── README.md
```

---

## 运行要求

- PHP 7.4+（推荐 PHP 8.x）
- Apache，并启用 `mod_rewrite`
- Web 服务进程对 `_tmp/` 目录有读写权限

> 当前路由依赖 `.htaccess`，因此默认部署方式是 Apache。

---

## 部署

### 1. 克隆仓库

```bash
git clone https://github.com/lgpay/textshare.git
cd textshare
```

### 2. 准备存储目录

程序优先使用文档根目录之外的 `../_tmp`（存在且可写时），否则使用项目内的 `_tmp/`。公开部署建议把存储目录放在根目录之外，避免 Nginx 等不执行 `.htaccess` 的服务器直访笔记文件。

请确认所用目录存在，并且 Web 服务用户有读写权限。

例如：

```bash
mkdir -p _tmp
chmod 775 _tmp
```

### 3. 配置 Apache

确保已启用：

- `mod_rewrite`
- `AllowOverride All`

示例虚拟主机配置：

```apache
<VirtualHost *:80>
    ServerName your-domain.com
    DocumentRoot /path/to/textshare

    <Directory /path/to/textshare>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

### 4. 访问站点

打开：

```text
http://your-domain.com/
```

系统会自动跳转到一个随机笔记地址。

### 5. 可选配置：随机名长度

随机笔记名默认 6 位十六进制（3 字节，24 bit）。可用环境变量 `TEXTSHARE_RANDOM_BYTES` 自定义字节数（十六进制字符数 = 字节数 × 2，取值 2–32；公开部署建议调大，太短会被枚举）：

```apache
# .htaccess 中加一行，例如改成 16 位
SetEnv TEXTSHARE_RANDOM_BYTES 8
```

Nginx + PHP-FPM 则用 `fastcgi_param TEXTSHARE_RANDOM_BYTES 8;`。不设环境变量时也可以直接改 `index.php` 顶部的 `$RANDOM_BYTES` 默认值。已有笔记的地址不受影响，只影响新建的随机名。

---

## 使用方式

### 创建笔记

访问站点根路径：

```text
/
```

服务端会自动生成一个随机笔记地址，并跳转到该页面。

### 编辑笔记

新建笔记默认进入编辑模式，输入后自动保存，页面底部会显示保存状态和字数（也可以按 Ctrl/Cmd+S 立即保存，Tab 键缩进）。断网时未保存内容会留在浏览器本地草稿里，恢复网络或重新打开页面会自动续存。

对于已存在的笔记，页面默认显示只读内容，点击“编辑内容”或双击正文进入编辑，改完点击“完成编辑”或按 Esc 回到只读。浏览器标签页标题会取内容首行，方便区分多篇笔记。

### 分享笔记

页面提供：

- **新建笔记**：先保存当前内容，再跳到一个新的随机地址
- **复制内容**
- **复制链接**
- **二维码分享**：桌面端显示，点击可放大方便扫码
- 只读模式下网址、邮箱、手机号会自动变成可点击链接
- **清除内容**：确认后删除笔记并释放链接，之后打开该链接是空白新笔记（不可恢复）

适合在手机和桌面端之间快速传递文本。

---

## URL 规则

`.htaccess` 会将以下路径：

```text
/your-note-name
```

重写为：

```text
index.php?note=your-note-name
```

笔记名称只允许以下字符：

- `a-z`
- `A-Z`
- `0-9`
- `_`
- `-`

最大长度为 **64** 个字符。

---

## API / 接口说明

写操作只走 **POST**（旧版的 `GET ?text=` 写接口已移除，调用会返回 `405`，避免内容进 URL 日志、被预取或爬虫触发）。

### 1. 创建随机地址笔记

创建一个随机名称的笔记，并写入文本内容。随机名为 6 位十六进制（24 bit），撞名会自动换一个重试，不会覆盖已有笔记。

```http
POST /?new
Content-Type: application/x-www-form-urlencoded

text=hello
```

也支持直接将内容作为请求体发送。返回 `201` 和 JSON：

```json
{
  "name": "a1b2c3d4e5f6",
  "url": "http://your-domain.com/a1b2c3d4e5f6"
}
```

---

### 2. 创建或更新指定名称笔记

```http
POST /my-note
Content-Type: application/x-www-form-urlencoded

text=hello
```

也支持直接将内容作为请求体发送；内容为空则删除该笔记。返回 JSON：

```json
{
  "status": "success",
  "message": "Note saved successfully."
}
```

---

### 3. 获取笔记原始内容

```http
GET /my-note?raw
```

返回纯文本内容：

```text
hello
```

如果笔记不存在，返回 `404`。

---

## 命令行示例

### 创建随机笔记

```bash
curl -X POST -d "text=hello" "http://your-domain.com/?new"
```

### 创建或更新指定笔记

```bash
curl -X POST -d "text=hello" "http://your-domain.com/my-note"
# 或直接发送原始文本（适合管道）
cat file.txt | curl -X POST --data-binary @- "http://your-domain.com/my-note"
```

### 读取原始内容

```bash
curl "http://your-domain.com/my-note?raw"
# curl/Wget 直接访问笔记地址也会返回纯文本
curl "http://your-domain.com/my-note"
```

---

## 存储方式

每个笔记对应 `_tmp/` 目录中的一个文件，文件名即笔记名。

例如：

```text
_tmp/my-note
```

这意味着：

- 不依赖数据库
- 便于备份和迁移
- 适合轻量、自托管、低并发场景

---

## 已知限制

- 当前默认依赖 Apache URL Rewrite
- 笔记内容大小限制为 **100 KB**，超限返回 `413`
- 不包含用户系统、权限系统、历史版本或协作编辑：**知道笔记 URL 的人就能读、改、删这篇笔记**，请把链接当作凭证保管，不要公开贴出
- 指定名称的笔记（如 `/my-note`）名称可猜，敏感内容请用随机地址
- 没有限流、过期清理和总量配额，公开部署前请在 Web 服务器层加限流并定期清理 `_tmp/`

---

## 适用场景

TextShare 适合：

- 快速分享一段文本
- 临时记录命令、链接、草稿
- 手机 / 电脑之间传递内容
- 自建一个极简在线记事本

不适合：

- 复杂文档协作
- 富文本排版
- 多用户权限管理
- 高频并发写入场景

---

## 安全建议

如果要公开部署，建议至少考虑：

- 将 `_tmp` 移到文档根目录之外（程序会自动优先使用 `../_tmp`）。站内默认位置靠 `_tmp/.htaccess` 拒绝直接访问，这只对 Apache 有效；用 Nginx 等服务器时必须外移存储或自己配置拦截 `/_tmp/`，否则笔记可被直接下载
- 配置 HTTPS（复制按钮在 http 下走兜底逻辑，剪贴板 API 需要安全上下文）
- 通过 Web 服务器增加基础认证、访问控制和限流
- 定期清理无用笔记

`.htaccess` 中已经预留了 Basic Auth 的示例配置注释。

已内置的防护：随机名撞名重试不覆盖（默认 6 位，公开部署建议用 TEXTSHARE_RANDOM_BYTES 调大）、写操作只走 POST、写入加锁并原子落盘（临时文件 + rename）、安全响应头（CSP、`Referrer-Policy: no-referrer`、`X-Frame-Options: DENY`、`nosniff`）、二维码脚本带 SRI 且加载失败不影响编辑保存。

---

## 致谢与许可证

本项目基于 [minimalist-web-notepad](https://github.com/pereorga/minimalist-web-notepad) 改进，感谢原作者 Pere Orga 的开源贡献。

本项目以 [Apache License 2.0](LICENSE) 发布。
