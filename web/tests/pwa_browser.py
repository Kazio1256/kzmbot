"""Browser test of the actual public assets and SW, using only synthetic HTML.
Does not execute PHP, MySQL, Telegram or Marzban."""
import functools,http.server,os,shutil,tempfile,threading
from pathlib import Path
from playwright.sync_api import sync_playwright
web=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as d:
    p=Path(d)/'public';shutil.copytree(web/'public',p)
    view=(web/'view.php').read_text()
    start=view.index('<section class="hero">')
    end=view.index("<?php elseif($page==='vpn'):?>")
    home=view[start:end]
    (p/'test.html').write_text('''<!doctype html><html dir="rtl" lang="fa"><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="manifest" href="/manifest.webmanifest"><link rel="stylesheet" href="/assets/style.css"><script defer src="/assets/app.js"></script><body><main class="shell">'''+home+'''<div class="filter"><select id="duration"><option value="">All</option><option value="30">30 days</option></select></div><article class="plan" data-days="30">Synthetic 30</article><article class="plan" data-days="60">Synthetic 60</article><button id="install-help">help</button><p hidden id="instructions">install help</p></main></body></html>''')
    # Never serve PHP source from the local static test server.
    (p/'index.php').unlink()
    class Handler(http.server.SimpleHTTPRequestHandler):
        def log_message(self,*a):pass
    srv=http.server.ThreadingHTTPServer(('127.0.0.1',0),functools.partial(Handler,directory=p))
    threading.Thread(target=srv.serve_forever,daemon=True).start()
    url=f'http://127.0.0.1:{srv.server_port}'
    try:
        with sync_playwright() as pw:
            executable=os.environ.get('CHROMIUM_BIN') or shutil.which('chromium')
            b=pw.chromium.launch(executable_path=executable,headless=True,args=['--no-sandbox'])
            context=b.new_context(viewport={'width':390,'height':844})
            page=context.new_page();page.goto(url+'/test.html')
            page.evaluate('navigator.serviceWorker.ready')
            page.wait_for_function('navigator.serviceWorker.controller !== null')
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
            print('PASS mobile home layout (390 px), no horizontal overflow')
            page.select_option('#duration','30')
            assert page.locator('[data-days="60"]').is_hidden()
            page.click('#install-help');assert page.locator('#instructions').is_visible()
            print('PASS duration filter and install instructions')
            page.set_viewport_size({'width':1440,'height':900})
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
            print('PASS desktop home layout (1440 px), no horizontal overflow')
            keys=page.evaluate('''async()=>{const c=await caches.open('midgard-public-v2');return (await c.keys()).map(x=>new URL(x.url).pathname)}''')
            assert '/test.html' not in keys and '/offline.html' in keys and all(x.startswith('/assets/') or x in ['/offline.html','/manifest.webmanifest'] for x in keys)
            print('PASS service worker installed; cache contains public static files only')
            context.set_offline(True)
            page.goto(url+'/test.html?account=synthetic',wait_until='domcontentloaded')
            assert 'اتصال اینترنت برقرار نیست' in page.locator('h1').inner_text()
            print('PASS offline navigation returns generic offline screen; no cached private page')
            b.close()
    finally:srv.shutdown()
