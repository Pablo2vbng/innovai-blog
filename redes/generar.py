#!/usr/bin/env python3
"""Genera las imágenes P17-P29 de innovAI (1080x1350, sin personas) a partir de contenido.json.
Uso: python3 generar.py [carpeta_salida]"""
import json, sys, html, pathlib
from playwright.sync_api import sync_playwright

AQUI = pathlib.Path(__file__).resolve().parent
RAIZ = AQUI.parent
OUT = pathlib.Path(sys.argv[1]) if len(sys.argv) > 1 else AQUI
FONT = (RAIZ / "humor/motor").as_uri()
LOGO = ('<span class="logo"><svg viewBox="0 0 48 48"><path d="M7 42 L24 7 L41 42" fill="none" stroke="#FFFFFF" stroke-width="6" '
        'stroke-linecap="round" stroke-linejoin="round"/><circle cx="24" cy="31" r="5" fill="#2F6BFF"/></svg>'
        '<b>innov<i>AI</i></b></span>')

CSS = f"""
@font-face{{font-family:SG;src:url({FONT}/space-grotesk-latin-400-normal.woff2);font-weight:400}}
@font-face{{font-family:SG;src:url({FONT}/space-grotesk-latin-700-normal.woff2);font-weight:700}}
*{{margin:0;padding:0;box-sizing:border-box}}
body{{width:1080px;height:1350px;overflow:hidden;font-family:SG,sans-serif;color:#fff;
 background:radial-gradient(900px 700px at 92% 4%,rgba(47,107,255,.32),transparent 60%),#05070B;position:relative}}
.grid{{position:absolute;inset:0;background-image:linear-gradient(rgba(255,255,255,.025) 1px,transparent 1px),
 linear-gradient(90deg,rgba(255,255,255,.025) 1px,transparent 1px);background-size:54px 54px}}
.wrap{{position:absolute;inset:100px 90px 70px 90px;display:flex;flex-direction:column}}
.top{{display:flex;justify-content:space-between;align-items:center}}
.tag{{border:3px solid #2F6BFF;border-radius:40px;padding:14px 26px;color:#5B8BFF;font-weight:700;
 font-size:26px;letter-spacing:4px}}
.num{{color:#9AA3B5;font-size:30px}}
h1{{margin-top:80px;font-weight:700;line-height:1.08;letter-spacing:-2px;font-size:104px}}
h1 .b{{color:#2F6BFF;display:block}}
.sub{{margin-top:44px;font-size:40px;line-height:1.38;color:#C9CED8;max-width:880px}}
.big{{position:absolute;right:-20px;top:640px;font-size:400px;font-weight:700;color:rgba(47,107,255,.10);
 letter-spacing:-20px;line-height:1}}
.chat{{margin-top:90px;display:flex;flex-direction:column;gap:46px}}
.who{{font-size:26px;letter-spacing:3px;color:#9AA3B5;font-weight:700;margin-bottom:14px}}
.bub{{font-size:46px;line-height:1.32;padding:34px 40px;border-radius:34px;max-width:800px}}
.c{{align-self:flex-start}} .c .bub{{background:#161B26;border:2px solid #262E3E;border-top-left-radius:8px}}
.i{{align-self:flex-end;text-align:right}} .i .bub{{background:#2F6BFF;border-top-right-radius:8px;text-align:left}}
.spacer{{flex:1}}
.cta{{border:2px solid #22346A;background:#0B1120;border-radius:30px;padding:36px 40px;display:flex;
 justify-content:space-between;align-items:center;font-size:36px;font-weight:700;margin-bottom:70px}}
.cta span:last-child{{color:#5B8BFF}}
.foot{{display:flex;justify-content:space-between;align-items:center}}
.logo{{display:flex;align-items:center;gap:18px}}.logo svg{{height:60px;width:60px}}
.logo b{{font-size:50px;font-weight:700;letter-spacing:-1px}}.logo i{{font-style:normal;color:#2F6BFF}}
.foot .t{{color:#9AA3B5;font-size:30px}}
"""

def slide(s, i, n):
    e = html.escape
    parts = [f'<div class="grid"></div>']
    if s.get("big"):
        parts.append(f'<div class="big">{e(s["big"])}</div>')
    body = [f'<div class="top"><div class="tag">{e(s["tag"])}</div><div class="num">{i}/{n}</div></div>']
    if "chat" in s:
        msgs = "".join(
            f'<div class="{w}"><div class="who">{"CLIENTE" if w == "c" else "INÉS"}</div>'
            f'<div class="bub">{e(t)}</div></div>' for w, t in s["chat"])
        body.append(f'<div class="chat">{msgs}</div>')
    else:
        body.append(f'<h1 id="h">{e(s["t1"])}<span class="b">{e(s["t2"])}</span></h1>')
        if s.get("sub"):
            body.append(f'<p class="sub">{e(s["sub"])}</p>')
    body.append('<div class="spacer"></div>')
    if s.get("cta"):
        a, b = s["cta"]
        body.append(f'<div class="cta"><span>{e(a)}</span><span>{e(b)}</span></div>')
    body.append(f'<div class="foot">{LOGO}<span class="t">Webs · IA · Automatización</span></div>')
    parts.append('<div class="wrap">' + "".join(body) + '</div>')
    return f'<!doctype html><html lang="es"><head><meta charset="utf-8"><style>{CSS}</style></head><body>{"".join(parts)}</body></html>'

FIT = """() => { const h = document.getElementById('h'); if (!h) return 0;
 let fs = 104; while ((h.scrollWidth > h.clientWidth + 1 || h.offsetHeight > 360) && fs > 56) { fs -= 2; h.style.fontSize = fs + 'px'; }
 return fs; }"""

def main():
    data = json.loads((AQUI / "contenido.json").read_text())
    OUT.mkdir(parents=True, exist_ok=True)
    with sync_playwright() as p:
        b = p.chromium.launch()
        pg = b.new_page(viewport={"width": 1080, "height": 1350})
        for pieza, slides in data.items():
            for i, s in enumerate(slides, 1):
                tmp = AQUI / "_tmp.html"
                tmp.write_text(slide(s, i, len(slides)))
                pg.goto(tmp.as_uri(), wait_until="load")
                pg.evaluate("document.fonts.ready")
                assert pg.evaluate("document.fonts.check('700 50px SG')"), "fuente no cargada"
                fs = pg.evaluate(FIT)
                over = pg.evaluate("""() => { const w = document.querySelector('.wrap');
                    return [...w.querySelectorAll('*')].some(el => { const r = el.getBoundingClientRect();
                    return r.right > 1080 - 60 || r.bottom > 1350 - 40; }); }""")
                f = OUT / f"{pieza}-{i}.jpg"
                pg.screenshot(path=str(f), type="jpeg", quality=92)
                print(f.name, "titulo", fs, "SE SALE" if over else "ok")
        b.close()
    (AQUI / "_tmp.html").unlink(missing_ok=True)

if __name__ == "__main__":
    main()
