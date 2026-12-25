<?php

// 笔记保存目录。优先用文档根目录之外的 ../_tmp（存在且可写时），
// 避免 Nginx 等不执行 .htaccess 的服务器直访笔记文件；否则用项目内 _tmp/。
$notes_directory = __DIR__ . '/_tmp';
$outside_notes_directory = dirname(__DIR__) . '/_tmp';
if (is_dir($outside_notes_directory) && is_writable($outside_notes_directory)) {
    $notes_directory = $outside_notes_directory;
}
$absolute_notes_directory = realpath($notes_directory);

$MAX_NOTE_SIZE = 1024 * 100;   // 单篇笔记上限 100KB
$MAX_NAME_LENGTH = 64;         // 笔记名最大长度

// 随机名长度（字节数，十六进制字符数 = 字节数 × 2），默认 3 字节 = 6 位（24 bit）。
// 可用环境变量 TEXTSHARE_RANDOM_BYTES 自定义，取值 2–32；公开部署建议调大，太短会被枚举。
// Apache 可在 .htaccess 里写 SetEnv TEXTSHARE_RANDOM_BYTES 8，Nginx 用 fastcgi_param 传入。
$RANDOM_BYTES = 3;
$random_bytes_env = isset($_SERVER['TEXTSHARE_RANDOM_BYTES'])
    ? $_SERVER['TEXTSHARE_RANDOM_BYTES']
    : getenv('TEXTSHARE_RANDOM_BYTES');
if (is_string($random_bytes_env) && ctype_digit($random_bytes_env)) {
    $random_bytes_value = (int) $random_bytes_env;
    if ($random_bytes_value >= 2 && $random_bytes_value <= 32) {
        $RANDOM_BYTES = $random_bytes_value;
    }
}

function fail($code, $message)
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

function json_response($data, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function is_valid_note_name($name, $max_length)
{
    return is_string($name)
        && $name !== ''
        && strlen($name) <= $max_length
        && preg_match('/^[a-zA-Z0-9_-]+$/', $name) === 1;
}

function note_path($directory, $name)
{
    // 名称已通过正则校验（无斜杠、无点），basename 是第二道防线
    return $directory . DIRECTORY_SEPARATOR . basename($name);
}

// 在全局锁内原子写入：先写临时文件再 rename，读者永远看不到写一半的内容。
// $content 为空字符串时删除笔记。$must_not_exist 为 true 时目标已存在则返回 false（供随机名查重重试）。
function save_note($directory, $path, $content, $must_not_exist = false)
{
    $lock_handle = fopen($directory . DIRECTORY_SEPARATOR . '.lock', 'c');
    if ($lock_handle === false || !flock($lock_handle, LOCK_EX)) {
        if ($lock_handle !== false) {
            fclose($lock_handle);
        }
        return false;
    }

    $ok = true;
    if ($must_not_exist && file_exists($path)) {
        $ok = false;
    } elseif ($content === '') {
        if (is_file($path) && !unlink($path)) {
            $ok = false;
        }
    } else {
        $tmp_path = tempnam($directory, '.tmp-');
        if ($tmp_path === false
            || file_put_contents($tmp_path, $content) !== strlen($content)
            || !rename($tmp_path, $path)
        ) {
            if ($tmp_path !== false && is_file($tmp_path)) {
                unlink($tmp_path);
            }
            $ok = false;
        }
    }

    flock($lock_handle, LOCK_UN);
    fclose($lock_handle);
    return $ok;
}

// 读取 POST 写入的内容：优先表单字段 text，否则取原始请求体。
function read_post_text($max_size)
{
    // urlencode 后中文每字节变 3 字符，请求体上限按 3 倍放行，解码后再查真实大小。
    // 这道检查也防止 post_max_size 超限时 $_POST 为空、被误判为“清空笔记”。
    $content_length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
    if ($content_length > $max_size * 3 + 1024) {
        fail(413, 'Content too large');
    }
    if (isset($_POST['text'])) {
        if (!is_string($_POST['text'])) {
            fail(400, 'Invalid text');
        }
        $text = $_POST['text'];
    } else {
        $text = file_get_contents('php://input');
        if ($text === false) {
            $text = '';
        }
    }
    if (strlen($text) > $max_size) {
        fail(413, 'Content too large');
    }
    return $text;
}

// 部署在子目录时（SCRIPT_NAME 形如 /notes/index.php）返回 '/notes'，根目录返回 ''。
function base_path()
{
    $script = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/index.php';
    $dir = str_replace('\\', '/', dirname($script));
    return ($dir === '/' || $dir === '.') ? '' : rtrim($dir, '/');
}

function note_url($name)
{
    $path = base_path() . '/' . $name;
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
    // Host 头可伪造，只接受合法形态，否则退回相对路径
    if (!preg_match('/^[a-zA-Z0-9.-]+(:[0-9]+)?$/', $host)
        && !preg_match('/^\[[0-9a-fA-F:]+\](:[0-9]+)?$/', $host)
    ) {
        return $path;
    }
    $https = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https' : 'http') . '://' . $host . $path;
}

if (!$absolute_notes_directory || !is_dir($absolute_notes_directory)) {
    fail(500, 'Invalid save path');
}

// 安全头：笔记 URL 本身就是访问凭证，Referrer 必须掐掉，页面不允许被嵌套
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; style-src 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$note_name = isset($_GET['note']) ? $_GET['note'] : null;
if (is_string($note_name)) {
    $note_name = trim($note_name);
}

// 写操作只走 POST。旧版 GET ?text= 写接口已移除，明确返回 405，避免旧脚本静默丢数据。
if ($method === 'GET' && isset($_GET['text'])) {
    header('Allow: POST');
    fail(405, 'Method not allowed: use POST to save a note');
}

// API 1：新建随机地址笔记。POST /?new，表单字段 text 或原始请求体，返回 JSON（含 URL）
if ($method === 'POST' && isset($_GET['new'])) {
    $note_content = read_post_text($MAX_NOTE_SIZE);
    if ($note_content === '') {
        fail(400, 'Empty content');
    }
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $random_note_name = bin2hex(random_bytes($RANDOM_BYTES));
        $path = note_path($absolute_notes_directory, $random_note_name);
        if (save_note($absolute_notes_directory, $path, $note_content, true)) {
            json_response(['name' => $random_note_name, 'url' => note_url($random_note_name)], 201);
        }
        if (!file_exists($path)) {
            fail(500, 'Failed to save the note');
        }
        // 撞名则换一个重试，绝不覆盖已有笔记
    }
    fail(500, 'Failed to allocate a note name');
}

// 无有效笔记名：GET 跳转到一个新的随机地址，POST 直接报错
if (!is_valid_note_name($note_name, $MAX_NAME_LENGTH)) {
    if ($method === 'POST') {
        fail(400, 'Invalid note name');
    }
    do {
        $random_note_name = bin2hex(random_bytes($RANDOM_BYTES));
    } while (file_exists(note_path($absolute_notes_directory, $random_note_name)));
    header('Location: ' . base_path() . '/' . $random_note_name, true, 302);
    exit;
}

$note_file_path = note_path($absolute_notes_directory, $note_name);

// API 2：新建或修改指定名称笔记。POST /name，内容为空则删除该笔记
if ($method === 'POST') {
    $note_content = read_post_text($MAX_NOTE_SIZE);
    if (!save_note($absolute_notes_directory, $note_file_path, $note_content)) {
        fail(500, 'Failed to save the note');
    }
    json_response(['status' => 'success', 'message' => 'Note saved successfully.']);
}

if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD, POST');
    fail(405, 'Method not allowed');
}

// API 3：获取原始文本。GET /name?raw，或 curl/Wget 直接访问 /name
$user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
$is_cli_client = preg_match('/^(curl|Wget)\//i', $user_agent) === 1;
if (isset($_GET['raw']) || $is_cli_client) {
    if (!is_file($note_file_path)) {
        fail(404, 'Note not found');
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Length: ' . filesize($note_file_path));
    if ($method === 'GET') {
        readfile($note_file_path);
    }
    exit;
}

$is_new_note = !is_file($note_file_path);
$note_content = $is_new_note ? '' : file_get_contents($note_file_path);
if ($note_content === false) {
    fail(500, 'Failed to read the note');
}
// ENT_SUBSTITUTE：非法 UTF-8 时用替换字符显示，而不是整篇变空白
$note_content_escaped = htmlspecialchars($note_content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$note_name_escaped = htmlspecialchars($note_name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

// 标签页标题取内容首行，方便区分多个标签；空笔记用笔记名
$page_title = $note_name;
foreach (preg_split('/\R/', $note_content) as $line) {
    $line = trim($line);
    if ($line !== '') {
        $page_title = function_exists('mb_substr') ? mb_substr($line, 0, 20, 'UTF-8') : substr($line, 0, 60);
        break;
    }
}
$page_title_escaped = htmlspecialchars($page_title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?php echo $page_title_escaped; ?> · TextShare</title>
    <meta name="theme-color" media="(prefers-color-scheme: light)" content="#f4f5f7">
    <meta name="theme-color" media="(prefers-color-scheme: dark)" content="#14161a">
    <link rel="icon" href="<?php echo base_path(); ?>/favicon.ico" sizes="any">
    <link rel="icon" href="<?php echo base_path(); ?>/favicon.svg" type="image/svg+xml">
    <style>
        :root {
            --bg: #f4f5f7; --card: #fff; --text: #1a1d21; --muted: #9aa1ab;
            --border: #e6e8ec; --hover: #f7f8fa; --accent: #1a1d21; --on-accent: #fff;
            --danger: #d64541; --danger-bg: #fdf0ef; --link: #2563eb;
            --shadow: 0 8px 30px rgba(20, 24, 40, .06);
            color-scheme: light;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --bg: #14161a; --card: #1d2026; --text: #eceef1; --muted: #6e7683;
                --border: #2b2f37; --hover: #242832; --accent: #eceef1; --on-accent: #14161a;
                --danger: #ff8a7a; --danger-bg: #33231f; --link: #7aa7ff;
                --shadow: none; color-scheme: dark;
            }
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC",
                         "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
            background: var(--bg); color: var(--text);
            -webkit-tap-highlight-color: transparent;
        }
        ::selection { background: rgba(37, 99, 235, .22); }
        .container {
            display: flex; flex-direction: column; gap: 16px;
            max-width: 1180px; height: 100dvh; margin: 0 auto;
            padding: max(20px, env(safe-area-inset-top)) max(20px, env(safe-area-inset-right))
                     max(20px, env(safe-area-inset-bottom)) max(20px, env(safe-area-inset-left));
        }
        .content-area {
            flex: 1; display: flex; flex-direction: column; min-height: 0;
            background: var(--card); border: 1px solid var(--border);
            border-radius: 16px; box-shadow: var(--shadow); overflow: hidden;
        }
        #content, #readonly-content {
            flex: 1; margin: 0; padding: 24px 28px; overflow-y: auto; resize: none;
            width: 100%; border: none; background: transparent; color: inherit;
            font: inherit; font-size: 16px; line-height: 1.75; tab-size: 2;
            caret-color: var(--link); scrollbar-width: thin;
            scrollbar-color: var(--border) transparent; overscroll-behavior: contain;
        }
        #content::placeholder { color: var(--muted); }
        #content:focus { outline: none; }
        #readonly-content { white-space: pre-wrap; word-break: break-word; touch-action: manipulation; }
        #readonly-content a { color: var(--link); text-decoration: underline; text-underline-offset: 3px; word-break: break-all; }
        .status-bar {
            display: flex; justify-content: space-between; align-items: center; gap: 16px;
            min-height: 36px; padding: 6px 28px 10px; font-size: 13px; color: var(--muted);
            border-top: 1px solid var(--border);
        }
        #save-status { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        #save-status.error, #word-count.error { color: var(--danger); }
        .status-right { display: flex; align-items: center; gap: 12px; flex-shrink: 0; }
        .github-link { display: inline-flex; padding: 4px; margin: -4px; color: inherit; opacity: .65; border-radius: 6px; }
        .github-link svg { width: 16px; height: 16px; fill: currentColor; }
        .printable { display: none; }
        .button-container { display: flex; flex-wrap: wrap; gap: 10px; }
        .button-container button {
            flex: 1 1 100px; min-height: 46px; padding: 11px 16px;
            font: inherit; font-size: 15px; cursor: pointer;
            background: var(--card); color: var(--text);
            border: 1px solid var(--border); border-radius: 12px;
            box-shadow: 0 2px 10px rgba(20, 24, 40, .04);
            transition: background .15s ease, transform .1s ease;
            touch-action: manipulation; user-select: none; -webkit-user-select: none;
        }
        .button-container button:active { transform: scale(.98); }
        button:focus-visible, a:focus-visible { outline: 2px solid var(--link); outline-offset: 2px; }
        #toggle-mode { background: var(--accent); border-color: var(--accent); color: var(--on-accent); }
        #clear-button { color: var(--danger); }
        @media (hover: hover) {
            .button-container button:hover { background: var(--hover); }
            #toggle-mode:hover { background: var(--accent); opacity: .88; }
            #clear-button:hover { background: var(--danger-bg); }
            .github-link:hover { opacity: 1; }
        }
        .copy-success {
            position: fixed; left: 50%; transform: translateX(-50%);
            bottom: calc(28px + env(safe-area-inset-bottom));
            background: var(--accent); color: var(--on-accent);
            padding: 10px 18px; border-radius: 999px; font-size: 14px;
            box-shadow: 0 8px 24px rgba(20, 24, 40, .18);
            display: none; z-index: 1000; max-width: calc(100vw - 32px);
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        #qr-code-container {
            display: none; justify-content: center; background: #fff;
            border: 1px solid var(--border); border-radius: 16px;
            box-shadow: var(--shadow); padding: 16px; cursor: zoom-in;
        }
        #qr-code-container img, #qr-code-container canvas { display: block; }
        #qr-code-container.enlarged { cursor: zoom-out; }
        #qr-code-container.enlarged img, #qr-code-container.enlarged canvas { width: 256px; height: 256px; }
        @media (min-width: 768px) {
            .container { flex-direction: row; }
            .button-container { flex-direction: column; width: 176px; flex-shrink: 0; }
            .button-container button { flex: none; }
            #qr-code-container { display: flex; }
        }
        @media (max-width: 767px) {
            .container {
                gap: 12px;
                padding: max(14px, env(safe-area-inset-top)) max(14px, env(safe-area-inset-right))
                         max(14px, env(safe-area-inset-bottom)) max(14px, env(safe-area-inset-left));
            }
            #content, #readonly-content { padding: 18px 20px; }
            .status-bar { padding: 6px 20px 10px; }
            .button-container { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
            .button-container button { padding: 10px 6px; font-size: 14px; min-height: 44px; }
            #toggle-mode { grid-column: span 1; }
        }
        @media (max-height: 500px) and (orientation: landscape) {
            .container { padding-top: 10px; padding-bottom: 10px; gap: 10px; }
            #content, #readonly-content { padding: 14px 20px; }
            .button-container button { min-height: 40px; padding: 8px 12px; }
        }
        @media (prefers-reduced-motion: reduce) {
            * { transition: none !important; }
        }
        @media print {
            .container { display: none; }
            .printable {
                display: block; white-space: pre-wrap; word-break: break-word;
                font: inherit; line-height: 1.75;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="content-area">
            <textarea id="content" aria-label="笔记内容" placeholder="输入内容，自动保存。把链接发给对方即可分享。" style="display: none;"><?php echo $note_content_escaped; ?></textarea>
            <pre id="readonly-content" style="display: none;"><?php echo $note_content_escaped; ?></pre>
            <div class="status-bar"><div id="save-status" role="status" aria-live="polite"></div><div class="status-right"><div id="word-count"></div><a class="github-link" href="https://github.com/lgpay/textshare" target="_blank" rel="noopener" title="TextShare 项目地址" aria-label="TextShare 项目地址"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27s1.36.09 2 .27c1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.01 8.01 0 0 0 16 8c0-4.42-3.58-8-8-8Z"/></svg></a></div></div>
        </div>
        <div class="button-container">
            <button type="button" id="toggle-mode">编辑内容</button>
            <button type="button" id="new-button">新建笔记</button>
            <button type="button" id="copy-button">复制内容</button>
            <button type="button" id="copy-link-button">复制链接</button>
            <button type="button" id="clear-button">清除内容</button>
            <div id="qr-code-container" title="点击放大"></div>
        </div>
    </div>
    <pre class="printable"><?php echo $note_content_escaped; ?></pre>
    <div id="toast" class="copy-success"></div>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"
            integrity="sha512-CNgIRecGo7nphbeZ04Sc13ka07paqdeTu0WR1IM4kNcpmBAUSHSQX0FslNhTDadL4O5SAGapGt4FodqL8My0mA=="
            crossorigin="anonymous" referrerpolicy="no-referrer"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const textarea = document.getElementById('content');
            const readonlyContent = document.getElementById('readonly-content');
            const toggleButton = document.getElementById('toggle-mode');
            const newButton = document.getElementById('new-button');
            const copyButton = document.getElementById('copy-button');
            const copyLinkButton = document.getElementById('copy-link-button');
            const clearButton = document.getElementById('clear-button');
            const toast = document.getElementById('toast');
            const qrCodeContainer = document.getElementById('qr-code-container');
            const saveStatus = document.getElementById('save-status');
            const wordCount = document.getElementById('word-count');
            const printable = document.querySelector('.printable');

            let isEditMode = <?php echo $is_new_note ? 'true' : 'false'; ?>;

            function updateTitle() {
                const firstLine = textarea.value.split('\n')
                    .map(function(line) { return line.trim(); })
                    .filter(function(line) { return line !== ''; })[0];
                const name = decodeURIComponent(location.pathname.split('/').pop() || '');
                document.title = (firstLine ? firstLine.slice(0, 20) : name) + ' · TextShare';
            }
            updateTitle();

            function updateWordCount() {
                const text = textarea.value;
                const count = text.replace(/\s/g, '').length;
                const bytes = new TextEncoder().encode(text).length;
                const nearLimit = bytes > 1024 * 100 * 0.9;
                wordCount.textContent = count + ' 字' + (nearLimit ? ' · 接近上限' : '');
                wordCount.classList.toggle('error', nearLimit);
            }

            // 只读模式把网址、邮箱、手机号变成可点链接；用 DOM 节点拼装，不拼 innerHTML，防 XSS
            function renderReadonly() {
                const text = textarea.value;
                readonlyContent.textContent = '';
                const pattern = /(https?:\/\/[^\s<>"'，。；：！？、）】》]+|www\.[^\s<>"'，。；：！？、）】》]+|[\w.+-]+@[\w-]+\.[\w.-]+|1[3-9]\d{9})/g;
                let lastIndex = 0;
                let match;
                while ((match = pattern.exec(text)) !== null) {
                    let label = match[0];
                    const trailing = label.match(/[.,;:!?，。；：！？、）】》"']+$/);
                    if (trailing && !label.includes('@')) {
                        label = label.slice(0, -trailing[0].length);
                    }
                    if (label === '') {
                        continue;
                    }
                    readonlyContent.appendChild(document.createTextNode(text.slice(lastIndex, match.index)));
                    const link = document.createElement('a');
                    link.textContent = label;
                    if (label.includes('@')) {
                        link.href = 'mailto:' + label;
                    } else if (/^1[3-9]\d{9}$/.test(label)) {
                        link.href = 'tel:' + label;
                    } else {
                        link.href = label.startsWith('www.') ? 'https://' + label : label;
                        link.target = '_blank';
                        link.rel = 'noopener noreferrer';
                    }
                    readonlyContent.appendChild(link);
                    lastIndex = match.index + label.length;
                    pattern.lastIndex = lastIndex;
                }
                readonlyContent.appendChild(document.createTextNode(text.slice(lastIndex)));
            }

            // 未保存草稿存本地，断网/关页面后回来可恢复；保存成功即清除
            const draftKey = 'textshare-draft:' + location.pathname;
            function saveDraft() {
                try {
                    localStorage.setItem(draftKey, textarea.value);
                } catch (err) { /* 隐私模式等场景下忽略 */ }
            }
            function clearDraft() {
                try {
                    localStorage.removeItem(draftKey);
                } catch (err) { /* 同上 */ }
            }

            if (isEditMode) {
                textarea.style.display = 'block';
                toggleButton.textContent = '完成编辑';
                if (window.matchMedia('(pointer: fine)').matches) {
                    textarea.focus();
                }
            } else {
                readonlyContent.style.display = 'block';
            }
            renderReadonly();
            updateWordCount();

            // ---------- 自动保存：串行发送、显示状态、失败可见 ----------
            let saveTimer = null;
            let inFlight = false;
            let currentSave = null;
            let lastSaved = textarea.value;

            function setStatus(text, isError) {
                saveStatus.textContent = text;
                saveStatus.classList.toggle('error', !!isError);
            }

            function saveNow() {
                if (inFlight) {
                    // 已有保存请求在飞，等它结束再保存最新内容，保证顺序
                    return currentSave.then(function() { return saveNow(); });
                }
                if (textarea.value === lastSaved) {
                    return Promise.resolve(true);
                }
                const value = textarea.value;
                inFlight = true;
                setStatus('保存中…');
                currentSave = fetch(location.pathname, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'text=' + encodeURIComponent(value),
                    credentials: 'same-origin',
                    keepalive: encodeURIComponent(value).length < 60000
                }).then(function(res) {
                    if (!res.ok) {
                        throw new Error('HTTP ' + res.status);
                    }
                    lastSaved = value;
                    if (textarea.value === value) {
                        clearDraft();
                    }
                    setStatus('已保存 ' + new Date().toLocaleTimeString());
                    return true;
                }).catch(function() {
                    setStatus('保存失败，请重试', true);
                    return false;
                }).then(function(ok) {
                    inFlight = false;
                    // 保存期间又有新输入，接着保存最新内容，避免乱序覆盖
                    if (ok && textarea.value !== lastSaved) {
                        return saveNow();
                    }
                    return ok && textarea.value === lastSaved;
                });
                return currentSave;
            }

            function scheduleSave() {
                clearTimeout(saveTimer);
                saveTimer = setTimeout(saveNow, 300);
            }

            function flushSave() {
                clearTimeout(saveTimer);
                return saveNow();
            }

            document.addEventListener('keydown', function(e) {
                if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                    e.preventDefault();
                    flushSave().then(function(ok) {
                        if (ok) {
                            showToast('已保存');
                        }
                    });
                }
            });

            textarea.addEventListener('input', function() {
                printable.textContent = textarea.value;
                updateTitle();
                updateWordCount();
                saveDraft();
                if (textarea.value !== lastSaved) {
                    setStatus('未保存');
                }
                scheduleSave();
            });

            // 关页面/切后台时尽量把未保存内容发出去；发不出去就拦一下提醒
            window.addEventListener('beforeunload', function(e) {
                if (textarea.value === lastSaved) {
                    return;
                }
                const body = new URLSearchParams({ text: textarea.value });
                if (!inFlight && body.toString().length < 60000
                    && navigator.sendBeacon && navigator.sendBeacon(location.pathname, body)) {
                    lastSaved = textarea.value;
                    return;
                }
                e.preventDefault();
                e.returnValue = '';
            });
            window.addEventListener('online', function() {
                flushSave();
            });
            document.addEventListener('visibilitychange', function() {
                if (document.visibilityState === 'hidden') {
                    flushSave();
                }
            });
            window.addEventListener('beforeprint', function() {
                printable.textContent = isEditMode ? textarea.value : readonlyContent.textContent;
            });

            textarea.addEventListener('keydown', function(e) {
                if (e.key !== 'Tab') {
                    return;
                }
                e.preventDefault();
                const start = textarea.selectionStart;
                const end = textarea.selectionEnd;
                const value = textarea.value;
                if (!e.shiftKey && start === end) {
                    textarea.setRangeText('  ', start, end, 'end');
                } else {
                    const lineStart = value.lastIndexOf('\n', start - 1) + 1;
                    const block = value.slice(lineStart, end);
                    const changed = e.shiftKey
                        ? block.replace(/^ {1,2}/gm, '')
                        : block.replace(/^/gm, '  ');
                    textarea.setRangeText(changed, lineStart, end, 'select');
                }
                textarea.dispatchEvent(new Event('input'));
            });

            // ---------- 编辑/只读切换：切到只读前先保存成功 ----------
            function enterEditMode() {
                if (isEditMode) {
                    return;
                }
                isEditMode = true;
                readonlyContent.style.display = 'none';
                textarea.style.display = 'block';
                toggleButton.textContent = '完成编辑';
                textarea.focus();
            }

            function exitEditMode() {
                if (!isEditMode) {
                    return;
                }
                flushSave().then(function(ok) {
                    if (!ok) {
                        return; // 保存失败就留在编辑模式，状态栏已提示
                    }
                    isEditMode = false;
                    renderReadonly();
                    printable.textContent = textarea.value;
                    readonlyContent.style.display = 'block';
                    textarea.style.display = 'none';
                    toggleButton.textContent = '编辑内容';
                });
            }

            toggleButton.addEventListener('click', function() {
                if (isEditMode) {
                    exitEditMode();
                } else {
                    enterEditMode();
                }
            });
            readonlyContent.addEventListener('dblclick', enterEditMode);
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && isEditMode) {
                    exitEditMode();
                }
            });

            // ---------- 新建笔记：先保存当前内容，再跳到新随机地址 ----------
            newButton.addEventListener('click', function() {
                flushSave().then(function(ok) {
                    if (!ok) {
                        showToast('保存失败，未新建');
                        return;
                    }
                    location.href = location.pathname.replace(/[^/]*$/, '');
                });
            });

            // ---------- 复制：clipboard API 不可用时（http 等）走 execCommand 兜底 ----------
            let toastTimer = null;
            function showToast(text) {
                toast.textContent = text;
                toast.style.display = 'block';
                clearTimeout(toastTimer);
                toastTimer = setTimeout(function() { toast.style.display = 'none'; }, 2000);
            }

            function copyText(text, successText) {
                function fallback() {
                    const helper = document.createElement('textarea');
                    helper.value = text;
                    helper.style.position = 'fixed';
                    helper.style.opacity = '0';
                    document.body.appendChild(helper);
                    helper.select();
                    let ok = false;
                    try {
                        ok = document.execCommand('copy');
                    } catch (err) {
                        ok = false;
                    }
                    document.body.removeChild(helper);
                    showToast(ok ? successText : '复制失败，请手动复制');
                }
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(text).then(function() {
                        showToast(successText);
                    }, fallback);
                } else {
                    fallback();
                }
            }

            copyButton.addEventListener('click', function() {
                const text = isEditMode ? textarea.value : readonlyContent.textContent;
                if (text === '') {
                    showToast('没有内容');
                    return;
                }
                copyText(text, '已复制内容');
            });
            copyLinkButton.addEventListener('click', function() {
                copyText(window.location.href, '已复制链接');
            });

            // ---------- 清除内容：删除笔记并释放链接 ----------
            clearButton.addEventListener('click', function() {
                if (textarea.value === '' && lastSaved === '') {
                    showToast('没有内容');
                    return;
                }
                if (!window.confirm('确定清除内容吗？')) {
                    return;
                }
                clearTimeout(saveTimer);
                textarea.value = '';
                renderReadonly();
                printable.textContent = '';
                updateTitle();
                updateWordCount();
                // POST 空内容即删除服务器上的笔记文件；若有保存请求在飞会排队在其后执行
                flushSave().then(function(ok) {
                    if (!ok) {
                        setStatus('清除失败，请重试', true);
                        return;
                    }
                    isEditMode = true;
                    readonlyContent.style.display = 'none';
                    textarea.style.display = 'block';
                    toggleButton.textContent = '完成编辑';
                    clearDraft();
                    setStatus('已清除，链接已释放');
                    showToast('已清除');
                    textarea.focus();
                });
            });

            // ---------- 二维码：最后生成且隔离失败，CDN 挂了不影响编辑保存 ----------
            try {
                if (typeof QRCode !== 'undefined') {
                    new QRCode(qrCodeContainer, {
                        text: window.location.href,
                        width: 128,
                        height: 128
                    });
                } else {
                    qrCodeContainer.style.display = 'none';
                }
            } catch (err) {
                qrCodeContainer.style.display = 'none';
            }
            qrCodeContainer.addEventListener('click', function() {
                qrCodeContainer.classList.toggle('enlarged');
            });

            try {
                const draft = localStorage.getItem(draftKey);
                if (draft !== null && draft !== textarea.value) {
                    textarea.value = draft;
                    printable.textContent = draft;
                    updateTitle();
                    updateWordCount();
                    renderReadonly();
                    setStatus('已恢复未保存草稿');
                    scheduleSave();
                }
            } catch (err) { /* 隐私模式等场景下忽略 */ }
        });
    </script>
</body>
</html>
