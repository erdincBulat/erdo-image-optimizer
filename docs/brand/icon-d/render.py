import sys,pathlib
from playwright.sync_api import sync_playwright
svg=pathlib.Path('docs/brand/icon-d/icon.svg').read_text(encoding='utf-8').replace('</style>','*{animation:none!important}</style>')
with sync_playwright() as p:
    b=p.chromium.launch(channel='chrome'); 
    for s in (128,256):
        pg=b.new_page(viewport={'width':s,'height':s}); pg.set_content('<body style="margin:0">'+svg.replace('width="256" height="256">',f'width="{s}" height="{s}">',1)); pg.screenshot(path=f'docs/brand/icon-d/icon-{s}x{s}.png',omit_background=True)
    pg=b.new_page(viewport={'width':560,'height':300}); u=''.join(f'<span style="display:inline-block;width:{s}px;height:{s}px;margin:10px">{svg.replace("width=\"256\" height=\"256\">","width=\"100%\" height=\"100%\">",1)}</span>' for s in (256,96,48,32,20)); pg.set_content('<body style="margin:0;background:#f0f0f1">'+u); pg.screenshot(path='docs/brand/icon-d/preview.png'); b.close()
