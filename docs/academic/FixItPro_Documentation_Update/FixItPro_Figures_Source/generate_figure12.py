"""Create legible Figure 12 plates from fresh Playwright captures of current public pages."""
from pathlib import Path
from PIL import Image,ImageDraw,ImageFont
import base64,html

ROOT=Path(__file__).resolve().parent
CAP=ROOT/'current_captures'
SCREENS=[
 ('Public worker discovery',CAP/'home.png',(55,85,660,755)),
 ('Login',CAP/'login.png',(730,165,1185,795)),
 ('Customer registration',CAP/'register.png',(735,125,1180,895)),
 ('Worker registration',CAP/'worker_registration.png',(735,120,1180,895)),
]
plates=[]
for i,(label,path,crop) in enumerate(SCREENS,1):
 src=Image.open(path).convert('RGB').crop(crop)
 w,h=src.size;pad=34;head=65
 plate=Image.new('RGB',((w+pad*2)*3,(h+pad*2+head)*3),'white')
 d=ImageDraw.Draw(plate);font=ImageFont.truetype('C:/Windows/Fonts/arialbd.ttf',66)
 d.text((pad*3,pad*2),label,font=font,fill='#203247')
 plate.paste(src.resize((w*3,h*3),Image.Resampling.LANCZOS),(pad*3,(pad+head)*3))
 d.rectangle((pad*3,(pad+head)*3,(pad+w)*3,(pad+head+h)*3),outline='#A9BBC9',width=4)
 name=f'Figure_12_Screen_{i:02}.png';plate.save(ROOT/name,dpi=(300,300),optimize=True);plates.append((label,plate))
 b64=base64.b64encode((ROOT/name).read_bytes()).decode()
 svg=f'<svg xmlns="http://www.w3.org/2000/svg" width="{w+pad*2}" height="{h+pad*2+head}" viewBox="0 0 {w+pad*2} {h+pad*2+head}"><rect width="100%" height="100%" fill="white"/><text x="{pad}" y="{pad+24}" font-family="Arial" font-size="22" font-weight="700" fill="#203247">{html.escape(label)}</text><image x="{pad}" y="{pad+head}" width="{w}" height="{h}" href="data:image/png;base64,{b64}"/></svg>'
 (ROOT/f'Figure_12_Screen_{i:02}.svg').write_text(svg,encoding='utf-8')
# Compact preview retained for source browsing. The Word documents use the four full-size plates.
preview=Image.new('RGB',(1600,1600),'white')
for i,(_,im) in enumerate(plates):
 thumb=im.copy();thumb.thumbnail((745,745));preview.paste(thumb,(30+(i%2)*800,30+(i//2)*800))
preview.save(ROOT/'Figure_12_Input_Screens.png',dpi=(300,300),optimize=True)
(ROOT/'Figure_12_Input_Screens.svg').write_text('<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="1600"><text x="30" y="40" font-family="Arial" font-size="24">Figure 12 source plates are Figure_12_Screen_01 through 04</text></svg>',encoding='utf-8')
