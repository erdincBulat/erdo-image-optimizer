"""Store screenshots: real plugin UI from the local demo site, framed with a headline.
Usage: ERDO_DEMO_PASS=... python docs/brand/screenshots/shoot.py   (site: http://localhost:8881, needs playwright + Chrome)
"""
import base64, os, pathlib
from playwright.sync_api import sync_playwright

BASE = 'http://localhost:8881'
PAGE = BASE + '/wp-admin/admin.php?page=erdo-image-optimizer'
OUT  = pathlib.Path('assets')
W, H = 1200, 700
SHOTS = [
    ('overview', 'See what holds your images back', 'One health score and a to-do list sorted by SEO impact'),
    ('library', 'Every image gets a score from 0 to 100', 'Filter by missing alt text, weak file name, size or format'),
    ('detail', 'Fix an image in one place', 'Why it scored that way, where it is used, and every field to edit'),
    ('ai', 'AI alt text that you approve', 'Uses your own Claude, Gemini or OpenAI key. Nothing is saved until you accept it'),
    ('cleanup', 'Clean up without the risk', 'Unused images move to a quarantine and can be restored in one click'),
    ('rename', 'Readable file names, links stay intact', 'Preview first. Links are updated, old URLs redirect, and you can undo it'),
    ('settings', 'WebP and AVIF, originals untouched', 'Copies are made in the background and kept only if they are smaller'),
    ('setup', 'Ready in a minute', 'The setup tests what your server can really do and suggests settings'),
]
FRAME = '''<style>*{box-sizing:border-box;margin:0}body{width:1600px;height:1000px;overflow:hidden;position:relative;color:#fff;
font-family:"Segoe UI Variable Display","Segoe UI",system-ui,sans-serif;background:radial-gradient(900px 500px at 88%% -10%%,#6FA0FF 0,transparent 70%%),linear-gradient(135deg,#3568F5,#2856E8 45%%,#1B3FB8)}
h1{position:absolute;left:80px;top:34px;font-size:46px;font-weight:700;letter-spacing:-.8px}p{position:absolute;left:82px;top:98px;font-size:23px;color:#DCE6FF}
img{position:absolute;left:80px;top:156px;width:1440px;border-radius:16px 16px 0 0;box-shadow:0 24px 70px rgba(8,22,90,.45)}</style><h1>%s</h1><p>%s</p><img src="data:image/png;base64,%s">'''

def go(pg, name):
    tab = {'detail': 'library', 'rename': 'overview'}.get(name, name)
    pg.goto(PAGE + '&tab=' + tab); pg.wait_for_load_state('networkidle'); pg.wait_for_timeout(1200)
    if name == 'detail':
        pg.locator('.erdo-tile', has_text='DSC_0193').first.click(); pg.wait_for_selector('#erdo-input-filename'); pg.wait_for_timeout(900)
    if name == 'rename':
        pg.get_by_role('button', name='Preview new names').first.click(); pg.wait_for_timeout(2500)
    if name == 'setup':
        pg.wait_for_selector('#erdo-setup-next:not([disabled])', timeout=20000)

with sync_playwright() as p:
    b = p.chromium.launch(channel='chrome')
    c = b.new_context(viewport={'width': W, 'height': H}, device_scale_factor=2, locale='en-US')
    pg = c.new_page()
    pg.goto(BASE + '/wp-login.php'); pg.fill('#user_login', 'admin'); pg.fill('#user_pass', os.environ['ERDO_DEMO_PASS']); pg.click('#wp-submit'); pg.wait_for_load_state()
    fr = b.new_page(viewport={'width': 1600, 'height': 1000})
    for i, (name, title, sub) in enumerate(SHOTS, 1):
        go(pg, name)
        pg.add_style_tag(content='#wpadminbar,#wpfooter,.notice:not(.inline),#adminmenumain{display:none!important}html.wp-toolbar{padding-top:0!important}#wpcontent{margin-left:0!important;padding-left:24px!important}#wpbody-content{padding-bottom:0!important}::-webkit-scrollbar{display:none}#erdo-drawer .erdo-drawer,.erdo-drawer{top:0!important}')
        pg.wait_for_timeout(300)
        raw = base64.b64encode(pg.screenshot()).decode()
        fr.set_content(FRAME % (title, sub, raw)); fr.wait_for_timeout(150)
        fr.screenshot(path=str(OUT / f'screenshot-{i}.png'))
        print(i, name)
    b.close()
