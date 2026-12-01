"""Uso: python3 generar.py datos.json [plantilla.html] [salida.pdf]
Campos que acaban en _html se insertan como HTML; los que falten quedan marcados en naranja [campo]."""
import json,sys,re,subprocess,os,html
here=os.path.dirname(os.path.abspath(__file__))
d=json.load(open(sys.argv[1])) if len(sys.argv)>1 else {}
tpl=sys.argv[2] if len(sys.argv)>2 else 'plantilla.html'
t=open(os.path.join(here,tpl)).read()
def rep(m):
    k=m.group(1); v=d.get(k)
    if v is not None and str(v).strip(): return str(v) if k.endswith('_html') else html.escape(str(v))
    return k if re.fullmatch(r's\d',k) else f'<span class="f">[{k}]</span>'
out=re.sub(r'\{\{(\w+)\}\}',rep,t)
falta=sorted(set(re.findall(r'\[(\w+)\]</span>',out)))
if falta: print('AVISO: campos sin rellenar: '+', '.join(falta),file=sys.stderr)
base=re.sub(r'[^A-Za-z0-9]+','-',d.get('empresa','plantilla')).strip('-')
pdf=sys.argv[3] if len(sys.argv)>3 else os.path.join(here,'Auditoria-%s-innovAI.pdf'%base)
tmp=os.path.join(here,'_tmp_'+os.path.basename(tpl)); open(tmp,'w').write(out)
nm=os.environ.get('NODE_MODULES','/home/claude/catalogo/node_modules')
exe=os.environ.get('CHROME','/opt/pw-browsers/chromium_headless_shell-1243/chrome-headless-shell-linux64/chrome-headless-shell')
js="const {chromium}=require(%r+'/playwright');(async()=>{const b=await chromium.launch(%s);const p=await b.newPage();await p.goto('file://'+%r);await p.evaluate(()=>document.fonts.ready);await p.pdf({path:%r,format:'A4',printBackground:true,preferCSSPageSize:true});await b.close();})();"%(nm,('{executablePath:%r}'%exe) if os.path.exists(exe) else '{}',tmp,pdf)
subprocess.run(['node','-e',js],check=True)
print(pdf)
