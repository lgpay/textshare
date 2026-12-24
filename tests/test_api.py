#!/usr/bin/env python3
"""TextShare API 回归测试。

用法：
    python3 tests/test_api.py            # 自动用 PHP 内置服务器起实例
    TEXTSHARE_BASE_URL=http://127.0.0.1:8080 python3 tests/test_api.py
                                         # 对已部署实例（如 Apache）跑同一套
"""
import concurrent.futures
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
BASE = os.environ.get("TEXTSHARE_BASE_URL", "http://127.0.0.1:18099")
created = []
results = []


def req(method, path, data=None, headers=None):
    body = data.encode() if isinstance(data, str) else data
    request = urllib.request.Request(BASE + path, data=body, method=method,
                                       headers=headers or {})

    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, *args, **kwargs):
            return None

    opener = urllib.request.build_opener(NoRedirect)
    try:
        with opener.open(request) as resp:
            return resp.status, dict(resp.headers), resp.read()
    except urllib.error.HTTPError as e:
        return e.code, dict(e.headers), e.read()


def check(name, cond, extra=""):
    results.append(cond)
    print(("PASS" if cond else "FAIL"), name, extra)


FORM = {"Content-Type": "application/x-www-form-urlencoded"}
BROWSER = {"User-Agent": "Mozilla/5.0"}


def run_tests():
    s, h, _ = req("GET", "/")
    check("root redirect 12hex",
          s == 302 and re.fullmatch(r"/[0-9a-f]{12}", h.get("Location", "")) is not None,
          h.get("Location", ""))

    s, h, b = req("POST", "/?new", "text=" + urllib.parse.quote("你好 world"), FORM)
    j = json.loads(b)
    name = j["name"]
    created.append(name)
    check("POST new 201 12hex",
          s == 201 and re.fullmatch(r"[0-9a-f]{12}", name) is not None, b.decode())
    check("url absolute", j["url"].endswith("/" + name), j["url"])

    s, h, b = req("GET", f"/{name}?raw", headers=BROWSER)
    check("raw content+charset",
          s == 200 and b.decode() == "你好 world"
          and "charset=utf-8" in h.get("Content-Type", ""))
    check("security headers",
          "no-referrer" in h.get("Referrer-Policy", "")
          and "nosniff" in h.get("X-Content-Type-Options", "")
          and "frame-ancestors 'none'" in h.get("Content-Security-Policy", ""))

    s, _, _ = req("GET", f"/{name}?text=hacked")
    _, _, b2 = req("GET", f"/{name}?raw", headers=BROWSER)
    check("GET write 405 unchanged", s == 405 and b2.decode() == "你好 world")

    created.append("my-note")
    s, _, _ = req("POST", "/my-note", "raw-body-中文".encode(),
                  {"Content-Type": "text/plain"})
    _, _, b2 = req("GET", "/my-note", headers={"User-Agent": "curl/8.0"})
    check("raw POST + curl UA read", s == 200 and b2.decode() == "raw-body-中文")

    created.append("xss-note")
    req("POST", "/xss-note",
        "text=" + urllib.parse.quote("<script>alert(1)</script>"), FORM)
    _, _, b = req("GET", "/xss-note", headers=BROWSER)
    html = b.decode()
    check("XSS escaped",
          "<script>alert(1)</script>" not in html and "&lt;script&gt;" in html)
    check("page bits",
          'lang="zh-CN"' in html and 'id="save-status"' in html
          and 'id="clear-button"' in html and 'id="new-button"' in html
          and 'integrity="sha512-' in html)

    created.append("big-note")
    s, _, _ = req("POST", "/big-note", b"x" * 102401, {"Content-Type": "text/plain"})
    check("too large 413", s == 413, str(s))
    s, _, _ = req("POST", "/big-note", b"x" * 102400, {"Content-Type": "text/plain"})
    check("exactly 100KB ok", s == 200, str(s))

    s, _, _ = req("POST", "/index.php?note=bad!", "text=x", FORM)
    check("invalid name POST 400", s == 400, str(s))
    s, _, _ = req("POST", "/index.php?note[]=x", "text=x", FORM)
    check("array name POST 400", s == 400, str(s))

    s, _, _ = req("PUT", "/my-note", b"x")
    check("PUT 405", s == 405, str(s))
    s, h, b = req("HEAD", "/my-note?raw")
    check("HEAD raw no body",
          s == 200 and b == b"" and int(h.get("Content-Length", "0")) > 0)

    s, _, b = req("POST", "/?new", "text=hi",
                  {**FORM, "Host": 'evil.example.com"><script>'})
    if s == 400:
        # Apache 等服务器会在到达 PHP 前直接拒绝非法 Host，同样安全
        check("host spoof rejected", True, "HTTP 400")
    else:
        try:
            j = json.loads(b)
            created.append(j["name"])
            check("host spoof relative url",
                  j["url"].startswith("/") and "evil" not in j["url"], j["url"])
        except Exception:
            check("host spoof relative url", False, b.decode()[:120])

    def new_one(i):
        _, _, b = req("POST", "/?new", f"text=note-{i}", FORM)
        return json.loads(b)["name"]

    with concurrent.futures.ThreadPoolExecutor(10) as ex:
        names = list(ex.map(new_one, range(30)))
    created.extend(names)
    check("30 concurrent new unique", len(set(names)) == 30)
    contents = set()
    for n in names:
        _, _, b = req("GET", f"/{n}?raw", headers=BROWSER)
        contents.add(b.decode())
    check("30 concurrent contents intact",
          contents == {f"note-{i}" for i in range(30)})

    created.append("race-note")

    def write_one(i):
        return req("POST", "/race-note",
                   (f"version-{i}-" + "y" * 5000).encode(),
                   {"Content-Type": "text/plain"})[0]

    with concurrent.futures.ThreadPoolExecutor(10) as ex:
        list(ex.map(write_one, range(20)))
    _, _, b = req("GET", "/race-note?raw", headers=BROWSER)
    check("race final intact",
          re.fullmatch(rb"version-\d+-y{5000}", b) is not None)

    s, _, _ = req("POST", "/my-note", "text=", FORM)
    s2, _, _ = req("GET", "/my-note?raw", headers=BROWSER)
    check("empty POST deletes -> 404", s == 200 and s2 == 404)


def cleanup():
    for name in set(created):
        try:
            req("POST", f"/{name}", "text=", FORM)
        except Exception:
            pass


def main():
    server = None
    if "TEXTSHARE_BASE_URL" not in os.environ:
        server = subprocess.Popen(
            ["php", "-S", "127.0.0.1:18099", "-t", ROOT,
             os.path.join(ROOT, "tests", "router.php")],
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(50):
            try:
                req("GET", "/")
                break
            except Exception:
                time.sleep(0.1)
    try:
        run_tests()
    finally:
        cleanup()
        if server:
            server.terminate()
    print(f"\n{sum(results)}/{len(results)} passed")
    return 0 if all(results) else 1


if __name__ == "__main__":
    sys.exit(main())
