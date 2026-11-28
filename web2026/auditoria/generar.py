"""Uso: python3 generar.py datos.json  ->  Auditoria-<empresa>.pdf
Los campos que falten se quedan marcados en naranja como [campo] para que se vean."""
import json,sys,re,subprocess,os,html
d=json.load(open(sys.argv[1])) if len(sys.argv)>1 else {}
t=open(os.path.join(os.path.dirname(__file__) or '.','plantilla.html')).read()
def rep(m):
    k=m.group(1)
    if k in d and str(d[k]).strip(): return html.escape(str(d[k]))
    return k if k.startswith('s') and len(k)==2 else f'<span class="f">[{k}]</span>'
out=re.sub(r'\{\{(\w+)\}\}',rep,t)
base=re.sub(r'[^A-Za-z0-9]+','-',d.get('empresa','plantilla')).strip('-')
open('_tmp.html','w').write(out)
subprocess.run(['node','-e',f"""const {{chromium}}=require('/home/claude/catalogo/node_modules/playwright');(async()=>{{const b=await chromium.launch({{executablePath:'/opt/pw-browsers/chromium_headless_shell-1243/chrome-headless-shell-linux64/chrome-headless-shell'}});const p=await b.newPage();await p.goto('file://'+process.cwd()+'/_tmp.html');await p.evaluate(()=>document.fonts.ready);await p.pdf({{path:'Auditoria-{base}-innovAI.pdf',format:'A4',printBackground:true,preferCSSPageSize:true}});await b.close();}})();"""],check=True)
print('Auditoria-%s-innovAI.pdf'%base)
