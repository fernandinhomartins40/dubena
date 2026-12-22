from pathlib import Path
import shutil,json
from PIL import Image,ImageOps,ImageDraw,ImageFont
ROOT=Path(__file__).parent
GEN=Path(r'C:\Users\fusea\.codex\generated_images\01a18975-f66f-7f90-b6b3-a55615589664')
FONT=ROOT.parent/'app-gas-em-casa/node_modules/@expo-google-fonts/sora'
def font(n,bold=True): return ImageFont.truetype(str(FONT/('Sora_700Bold.ttf' if bold else 'Sora_400Regular.ttf')),n)
DATA={
'gasemcasa':('Gás em Casa','exec-bb6b9b47-3a5b-4562-ab35-0ade3cd6e39c.png',[
('05-inicio-catalogo.png','Peça gás em poucos toques','Escolha seu produto no app'),
('02-login-telefone.png','Entre com seu celular','Acesso com código por SMS'),
('08-carrinho.png','Confira seu pedido','Produtos e pagamento em um lugar'),
('07-entregador-no-mapa.png','Acompanhe pelo mapa','Veja o andamento da entrega'),
('09-historico-pedidos.png','Seus pedidos à mão','Consulte o histórico e peça novamente'),
('10-revenda-e-ajuda.png','Sua revenda por perto','Contato e ajuda quando precisar')]),
'entregador':('Gás em Casa Entregador','exec-7fe9941f-2724-44e3-beba-e9aea89b01b7.png',[
('02-inicio.png','Sua jornada em um toque','Acesse os atalhos da sua rotina'),
('03-iniciar-jornada.png','Prepare sua jornada','Confira o veículo antes de sair'),
('04-entregas.png','Entregas organizadas em fila','Consulte os pedidos disponíveis'),
('05-detalhe-entrega.png','Detalhes para cada entrega','Endereço e ações do pedido'),
('01-login.png','Acesso da equipe','Entre com sua conta de colaborador')])}
def save(im,p,mode='RGB'):
 p.parent.mkdir(parents=True,exist_ok=True); im.convert(mode).save(p,optimize=True)
def centered(d,text,y,size,color):
 f=font(size); box=d.textbbox((0,0),text,font=f); d.text(((1080-(box[2]-box[0]))/2,y),text,font=f,fill=color)
def build():
 for app,(name,icon,slides) in DATA.items():
  out=ROOT/app/'play'; out.mkdir(parents=True,exist_ok=True)
  local_icon=ROOT/app/'sources/icone-aprovado.png'
  src=Image.open(local_icon if local_icon.exists() else GEN/icon).convert('RGB'); save(src.resize((512,512),Image.Resampling.LANCZOS),out/'icon-512.png','RGBA')
  source=ROOT/app/'sources';source.mkdir(exist_ok=True);shutil.copy2(GEN/icon,source/'icone-aprovado.png')
  for i,(raw,title,sub) in enumerate(slides,1):
   bg=ImageOps.fit(Image.open(ROOT/'gasemcasa/sources/fundo-gerado.png').convert('RGB'),(1080,1920))
   d=ImageDraw.Draw(bg);d.text((82,60),name,font=font(29),fill='#FF6200')
   words=title.split(); lines=[];line=''
   for word in words:
    trial=(line+' '+word).strip()
    if d.textbbox((0,0),trial,font=font(64))[2]>920:lines.append(line);line=word
    else:line=trial
   lines.append(line)
   for j,line in enumerate(lines):centered(d,line,135+j*82,64,'#1F2328')
   centered(d,sub,155+len(lines)*82,31,'#1F2328')
   screen=Image.open(ROOT/app/'raw'/raw).convert('RGB');screen.thumbnail((708,1390),Image.Resampling.LANCZOS)
   w,h=screen.size;x=(1080-w)//2;y=430
   d.rounded_rectangle((x-17,y-17,x+w+17,y+h+17),radius=52,fill='#1F2328')
   bg.paste(screen,(x,y));save(bg,out/f'phone-{i:02}.png')
  banner=ROOT/app/'sources/feature-generated.png'
  if banner.exists():save(ImageOps.fit(Image.open(banner),(1024,500)),out/'feature-graphic.png')
  meta={'name':name,'slides':[{'output':f'phone-{i:02}.png','raw':r,'title':t,'subtitle':s} for i,(r,t,s) in enumerate(slides,1)]}
  (ROOT/app/'sources/manifest.json').write_text(json.dumps(meta,ensure_ascii=False,indent=2),encoding='utf8')
def validate():
 rows=['arquivo | dimensão | alfa | KB | OK/FALHA','--- | --- | --- | --- | ---']; failed=[]
 for app in DATA:
  files=list((ROOT/app/'play').glob('*.png'))
  assert len(files)==len(DATA[app][2])+2, f'Arquivos ausentes: {app}'
  for p in sorted(files):
   im=Image.open(p);im.load();alpha='A' in im.getbands();expected=(512,512) if p.name=='icon-512.png' else (1024,500) if p.name=='feature-graphic.png' else (1080,1920)
   ok=im.size==expected and (im.mode=='RGBA' and p.stat().st_size<=1048576 if p.name=='icon-512.png' else im.mode=='RGB' and not alpha)
   row=f'{p.relative_to(ROOT)} | {im.width}×{im.height} | {"sim" if alpha else "não"} | {p.stat().st_size/1024:.1f} | {"OK" if ok else "FALHA"}';rows.append(row)
   if not ok:failed.append(str(p))
 report='\n'.join(rows);print(report);(ROOT/'validacao-play.md').write_text(report,encoding='utf8');assert not failed,failed
if __name__=='__main__':build();validate()
