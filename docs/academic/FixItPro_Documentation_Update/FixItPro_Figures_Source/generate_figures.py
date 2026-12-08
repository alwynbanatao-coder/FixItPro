"""Generate editable SVG and high-resolution PNG figures from verified FixItPro data."""
from pathlib import Path
from PIL import Image, ImageDraw, ImageFont
import json, html, math

ROOT=Path(__file__).resolve().parent
SCHEMA=json.loads((ROOT/'verified_schema.json').read_text(encoding='utf-8-sig'))
FONT='C:/Windows/Fonts/arial.ttf'
COL={'ink':'#203247','blue':'#255C83','pale':'#EAF3F8','green':'#2B786D','gpale':'#E8F3F0','orange':'#A66A26','opale':'#FBF1E5','line':'#A9BBC9','white':'#FFFFFF','muted':'#536A7E'}

class Scene:
 def __init__(self,w=1600,h=900):
  self.w,self.h=w,h; self.im=Image.new('RGB',(w*2,h*2),'white'); self.d=ImageDraw.Draw(self.im); self.svg=[f'<svg xmlns="http://www.w3.org/2000/svg" width="{w}" height="{h}" viewBox="0 0 {w} {h}">',f'<rect width="{w}" height="{h}" fill="white"/>']
 def f(self,size,bold=False):
  p='C:/Windows/Fonts/arialbd.ttf' if bold else FONT
  return ImageFont.truetype(p,size*2)
 def rect(self,x,y,w,h,fill='pale',stroke='line',r=14):
  a=[int(v*2) for v in (x,y,x+w,y+h)]; self.d.rounded_rectangle(a,radius=r*2,fill=COL.get(fill,fill),outline=COL.get(stroke,stroke),width=2)
  self.svg.append(f'<rect x="{x}" y="{y}" width="{w}" height="{h}" rx="{r}" fill="{COL.get(fill,fill)}" stroke="{COL.get(stroke,stroke)}" stroke-width="1.4"/>')
 def line(self,x1,y1,x2,y2,color='line',width=2):
  c=COL.get(color,color); self.d.line((x1*2,y1*2,x2*2,y2*2),fill=c,width=width*2); self.svg.append(f'<line x1="{x1}" y1="{y1}" x2="{x2}" y2="{y2}" stroke="{c}" stroke-width="{width}"/>')
 def arrow(self,x1,y1,x2,y2,label=None,color='blue'):
  self.line(x1,y1,x2,y2,color,2); a=math.atan2(y2-y1,x2-x1); q=12
  pts=[(x2,y2),(x2-q*math.cos(a-.5),y2-q*math.sin(a-.5)),(x2-q*math.cos(a+.5),y2-q*math.sin(a+.5))]
  self.d.polygon([(int(x*2),int(y*2)) for x,y in pts],fill=COL[color]); self.svg.append('<polygon points="'+' '.join(f'{x:.1f},{y:.1f}' for x,y in pts)+'" fill="'+COL[color]+'"/>')
  if label:self.text((x1+x2)/2,(y1+y2)/2-20,label,16,'muted',center=True)
 def text(self,x,y,s,size=22,color='ink',bold=False,center=False,max_width=None):
  s=str(s); lines=[]
  if max_width:
   for raw in s.split('\n'):
    words=raw.split(' '); cur=''
    for word in words:
     nxt=(cur+' '+word).strip()
     if self.d.textbbox((0,0),nxt,font=self.f(size,bold))[2]>max_width*2 and cur:lines.append(cur);cur=word
     else:cur=nxt
    lines.append(cur)
  else:lines=s.split('\n')
  for i,t in enumerate(lines):
   yy=y+i*(size+7); box=self.d.textbbox((0,0),t,font=self.f(size,bold)); xx=x-(box[2]/4) if center else x
   self.d.text((int(xx*2),int(yy*2)),t,font=self.f(size,bold),fill=COL.get(color,color))
   anchor='middle' if center else 'start'; self.svg.append(f'<text x="{x}" y="{yy+size}" text-anchor="{anchor}" font-family="Arial" font-size="{size}" font-weight="{700 if bold else 400}" fill="{COL.get(color,color)}">{html.escape(t)}</text>')
 def box(self,x,y,w,h,title,body='',fill='pale',ts=22,bs=18):
  self.rect(x,y,w,h,fill); self.text(x+18,y+14,title,ts,'blue',True,max_width=w-36)
  title_width=self.d.textbbox((0,0),title,font=self.f(ts,True))[2]/2
  if body:self.text(x+18,y+(82 if title_width>w-36 else 54),body,bs,'ink',max_width=w-36)
 def save(self,name):
  self.svg.append('</svg>'); (ROOT/f'{name}.svg').write_text('\n'.join(self.svg),encoding='utf-8'); self.im.save(ROOT/f'{name}.png',dpi=(300,300),optimize=True)

def heading(s,title,sub=''):
 s.text(55,30,title,31,'ink',True); s.line(55,82,s.w-55,82,'line',2)
 if sub:s.text(55,91,sub,16,'muted')

def fig1():
 s=Scene();heading(s,'Agile development cycle','Iterative research and system development')
 labels=['Requirements gathering','Planning','System design','Development','Testing','Evaluation','Iteration and refinement']; xs=[95,445,795,1145,1145,795,445];ys=[195,195,195,195,520,520,520]
 for i,(x,y) in enumerate(zip(xs,ys)):s.box(x,y,275,150,f'{i+1:02d}  {labels[i]}','FixItPro modules and user feedback',fill='gpale' if i==6 else 'pale',ts=21,bs=17)
 for i in range(3):s.arrow(xs[i]+275,ys[i]+75,xs[i+1]-10,ys[i+1]+75)
 s.arrow(1280,345,1280,510)
 for i in (4,5):s.arrow(xs[i]-10,ys[i]+75,xs[i+1]+275,ys[i+1]+75)
 s.arrow(445,590,180,590);s.arrow(180,590,180,360);s.text(230,675,'Feedback returns to requirements and planning for the next iteration.',20,'muted')
 s.save('Figure_01_Agile')

def fig2():
 s=Scene();heading(s,'Network architecture','Verified local XAMPP environment; public hosting is not asserted')
 for y,t in [(170,'Customer browser'),(355,'Worker browser'),(540,'Administrator browser')]:s.box(80,y,330,130,t,'Phone or computer; internet or local network')
 s.box(610,320,370,170,'Apache and PHP application','HTTP requests, role pages, APIs and business rules','gpale')
 s.box(1170,190,330,140,'MariaDB on port 3307','skilledworkers database')
 s.box(1170,505,330,140,'External services','Map tiles, browser geolocation and email where configured','opale')
 for y in (235,420,605):s.arrow(410,y,610,405)
 s.arrow(980,370,1170,260,'SQL');s.arrow(980,435,1170,575,'Map / mail')
 s.save('Figure_02_Network')

groups=[('Accounts and authentication',['users','email_verifications','password_resets','login_attempts','account_deletion_requests']),('Worker profiles and scheduling',['worker_profiles','worker_services','categories','worker_schedule','worker_unavailable_dates','worker_verifications','worker_certifications','portfolio_images']),('Booking and offers',['bookings','booking_status_history','booking_notification_outbox','messages']),('Cancellation and disputes',['booking_cancellation_policies','booking_policy_acknowledgments','booking_cancellation_cases','booking_cancellation_events','complaints']),('Location and feedback',['worker_locations','booking_arrival_requests','reviews','review_reports']),('Cash payment and administration',['booking_payment_acknowledgments','booking_payment_events','notifications','admin_audit_log','system_jobs'])]
def fig3():
 s=Scene(1800,1020);heading(s,'Database architecture','31 verified tables grouped by responsibility; table names match the live schema')
 for i,(title,names) in enumerate(groups):
  x=55+(i%3)*585;y=155+(i//3)*415
  s.box(x,y,555,375,title,'\n'.join(names),fill='gpale' if i==2 else 'pale',ts=24,bs=19)
 s.save('Figure_03_Database')

def fig4():
 s=Scene(1800,1000);heading(s,'Application and module architecture','Role interfaces share PHP services and the relational data layer')
 roles=[('Customer module','Registration and login\nWorker discovery and DSS\nProfiles and booking offers\nTracking and history\nCash confirmation; reviews; complaints'),('Worker module','Registration and verification\nProfile, services and availability\nOffers: accept or reject\nNavigation and arrival\nCompletion, cash acknowledgment, history'),('Administrator module','OTP authentication\nWorker and user management\nBooking and cancellation oversight\nDispute and payment monitoring\nAudit and system records')]
 for i,(a,b) in enumerate(roles):s.box(65+i*585,160,545,475,a,b,fill='pale',ts=25,bs=22)
 s.box(260,745,1280,160,'Shared PHP services','Authentication and CSRF  |  DSS and geofence  |  Booking lifecycle  |  Notifications  |  MariaDB','gpale',26,23)
 for x in (335,900,1465):s.arrow(x,635,x,745)
 s.save('Figure_04_Modules')

def fig5():
 s=Scene();heading(s,'Security architecture','Controls confirmed in current PHP pages and services')
 boxes=[('Identity and session','Password hashing; login attempt checks; administrator email OTP; session handling'),('Request protection','Role checks; CSRF tokens; input validation; route authorization'),('Workflow authorization','Booking ownership and valid state changes; cash acknowledgment participation checks'),('Protected records','Private document access checks; admin audit log; notification and status history')]
 for i,(a,b) in enumerate(boxes):s.box(105+(i%2)*720,175+(i//2)*330,655,235,a,b,'gpale' if i==3 else 'pale',24,21)
 s.save('Figure_05_Security')

def fig6():
 s=Scene(1800,1000);heading(s,'Integration architecture','Internal modules and external services are shown separately')
 s.box(55,265,350,370,'Browser interfaces','Customer\nWorker\nAdministrator\nLeaflet map presentation',ts=24,bs=22)
 s.box(610,230,560,470,'PHP application and APIs','Authentication and OTP\nDSS recommendation engine\nBooking and notifications\nGeofence and tracking\nCash Payment Acknowledgment',fill='gpale',ts=25,bs=22)
 s.box(1360,170,390,215,'MariaDB','31 application tables',ts=24,bs=22)
 s.box(1360,445,390,285,'External services','Browser Geolocation API\nMap tile / geocoding service\nConfigured email transport','opale',24,21)
 s.arrow(405,430,610,430,'Requests');s.arrow(1170,350,1360,285,'SQL');s.arrow(1170,585,1360,585,'API / mail')
 s.save('Figure_06_Integration')

def fig7():
 s=Scene();heading(s,'Deployment architecture','Local development and verification environment')
 s.box(100,220,345,360,'Browser clients','Customer phone / PC\nWorker phone / PC\nAdministrator PC',ts=24,bs=22)
 s.box(620,175,425,450,'Local XAMPP host','Apache web server\nPHP application and APIs\nConfiguration / environment\nPrivate document storage',fill='gpale',ts=24,bs=22)
 s.box(1210,270,310,260,'MariaDB','skilledworkers\nPort 3307',ts=24,bs=22)
 s.arrow(445,400,620,400,'HTTP');s.arrow(1045,400,1210,400,'SQL');s.text(145,740,'Production host, TLS configuration and provider delivery require separate deployment verification.',20,'muted')
 s.save('Figure_07_Deployment')

def fig8():
 s=Scene(1800,1020);heading(s,'Use case diagram','UML actor associations; customer selects the worker')
 rows=[('Customer',['Register / log in','Discover and rank workers','Select worker / create offers','Track / cancel / review']),('Worker',['Register / verify','Manage profile / availability','Respond to offers','Travel / complete / cash record']),('Administrator',['OTP log in','Verify workers / users','Oversee booking / disputes','Monitor cash / audit'])]
 for i,(actor,cases) in enumerate(rows):
  y=170+i*270;s.box(55,y+40,255,130,actor,'Primary actor',ts=23,bs=17)
  s.line(310,y+105,380,y+105,'line',2)
  for j,case in enumerate(cases):
   x=380+j*350;s.box(x,y+28,300,155,case,'',fill='gpale' if 'cash' in case.lower() else 'pale',ts=20,bs=16)
 s.text(60,970,'Associations show role access. Booking offers are created after customer selection; workers decide whether to accept.',18,'muted')
 s.save('Figure_08_Use_Cases')

def fig9():
 s=Scene(1800,1000);heading(s,'Data flow diagram level 0','Context diagram: a single Process 0 boundary')
 s.box(680,325,450,310,'Process 0  FixItPro System','Accounts, recommendations, bookings, tracking, cash acknowledgment and records','gpale',28,22)
 ext=[('Customer',70,175),('Worker',70,680),('Administrator',1390,175),('Verified external services',1390,680)]
 for a,x,y in ext:s.box(x,y,330,130,a,'External entity',ts=23,bs=17)
 s.arrow(400,250,680,385,'Requests / selections');s.arrow(680,445,400,290,'Results / status');s.arrow(400,745,680,570,'Offers / GPS / cash');s.arrow(680,625,400,800,'Assignments / status');s.arrow(1390,250,1130,385,'Decisions');s.arrow(1130,445,1390,290,'Queues / reports');s.arrow(1390,745,1130,570,'Location / email');s.arrow(1130,625,1390,800,'Requests / messages')
 s.save('Figure_09_DFD_Level_0')

def fig10():
 s=Scene(2000,1150);heading(s,'Data flow diagram level 1','Processes decompose Process 0; stores are internal to this level')
 procs=[('1  Account management','Accounts / OTP'),('2  Worker management','Profiles / verification'),('3  Discovery and DSS','Eligibility / ranking'),('4  Booking and scheduling','Offers / status'),('5  Location and arrival','Travel GPS / evidence'),('6  Cancellation and disputes','Cases / decisions'),('7  Cash acknowledgment','Worker record / customer response'),('8  Review and monitoring','Feedback / admin oversight')]
 for i,(a,b) in enumerate(procs):
  x=70+(i%4)*485;y=190+(i//4)*315;s.box(x,y,440,205,a,b,'gpale' if i in (3,6) else 'pale',21,19)
 for i in range(3):s.arrow(510+i*485,285,555+i*485,285)
 for i in range(4,7):s.arrow(510+(i-4)*485,600,555+(i-4)*485,600)
 s.arrow(1720,395,1720,505);s.arrow(290,395,290,505)
 s.box(70,875,1865,160,'Internal data stores','users / worker_profiles  |  bookings / offer history  |  worker_locations / arrival  |  cancellation / complaints  |  payment acknowledgments / reviews / notifications',ts=25,bs=20)
 for x in (290,775,1260,1745):s.arrow(x,710,x,875)
 s.text(70,1070,'External inputs and outputs remain those of Figure 9: customer, worker, administrator and verified services.',18,'muted')
 s.save('Figure_10_DFD_Level_1')

def fig11():
 s=Scene(1900,1120);heading(s,'Entity relationship diagram','Readable core relationships; complete 31-table physical ERD is supplied separately')
 names=['users','worker_profiles','categories','worker_services','bookings','booking_status_history','booking_arrival_requests','worker_locations','booking_cancellation_cases','complaints','booking_payment_acknowledgments','booking_payment_events','reviews','notifications','admin_audit_log']
 cols={}
 for c in SCHEMA['columns']:cols.setdefault(c['TABLE_NAME'],[]).append(c)
 fks={}
 for f in SCHEMA['foreign_keys']:fks.setdefault(f['TABLE_NAME'],[]).append(f['COLUMN_NAME'])
 for i,n in enumerate(names):
  x=55+(i%5)*370;y=150+(i//5)*300
  pk=[c['COLUMN_NAME'] for c in cols[n] if c['COLUMN_KEY']=='PRI']
  fk=[f"{f['COLUMN_NAME']} -> {f['REFERENCED_TABLE_NAME']}" for f in SCHEMA['foreign_keys'] if f['TABLE_NAME']==n]
  body='PK: '+', '.join(pk)+'\n'+'\n'.join(fk[:4] if fk else ['No declared FK'])
  s.box(x,y,340,225,n,body,'gpale' if n=='bookings' else 'pale',15 if len(n)>24 else 18,16)
 s.text(60,1080,'Each FK names its parent table (many-to-one); parent to child is one-to-many unless a unique constraint narrows the relation.',16,'muted')
 s.save('Figure_11_Core_ERD')
 full=Scene(5000,3400);heading(full,'Complete physical entity relationship diagram','31 live tables; PK and FK columns, with declared FK targets and one-to-many parent-child links')
 for i,n in enumerate(SCHEMA['tables']):
  x=45+(i%6)*825;y=145+(i//6)*530
  pk=[c['COLUMN_NAME'] for c in cols[n] if c['COLUMN_KEY']=='PRI']
  rel=[f"{f['COLUMN_NAME']} -> {f['REFERENCED_TABLE_NAME']}.{f['REFERENCED_COLUMN_NAME']}" for f in SCHEMA['foreign_keys'] if f['TABLE_NAME']==n]
  body='PK: '+', '.join(pk)+'\n'+'\n'.join(rel[:8])
  full.box(x,y,785,485,n,body,'gpale' if n=='bookings' else 'pale',25,18)
 full.save('Supplement_Complete_31_Table_ERD')

if __name__ == '__main__':
 for fn in (fig1,fig2,fig3,fig4,fig5,fig6,fig7,fig8,fig9,fig10,fig11):fn()
