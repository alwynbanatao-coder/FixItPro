"""Corrected academic figures and retained Chapter I/II illustrations.

Run after generate_figures.py. Geometry is authored here; SVG remains editable.
"""
from generate_figures import Scene, ROOT, SCHEMA, heading, COL
from PIL import ImageFont
import math, html

def oval(s,x,y,w,h,label,fill='pale',size=25):
 c=COL[fill];s.d.ellipse((x*2,y*2,(x+w)*2,(y+h)*2),fill=c,outline=COL['blue'],width=3)
 s.svg.append(f'<ellipse cx="{x+w/2}" cy="{y+h/2}" rx="{w/2}" ry="{h/2}" fill="{c}" stroke="{COL["blue"]}" stroke-width="2"/>')
 s.text(x+w/2,y+h/2-size/2,label,size,'ink',center=True,max_width=None)

def circle(s,cx,cy,r,fill='white',stroke='blue'):
 s.d.ellipse(((cx-r)*2,(cy-r)*2,(cx+r)*2,(cy+r)*2),fill=COL[fill],outline=COL[stroke],width=3)
 s.svg.append(f'<circle cx="{cx}" cy="{cy}" r="{r}" fill="{COL[fill]}" stroke="{COL[stroke]}" stroke-width="2"/>')

def poly(s,pts,label=None,lxy=None,color='blue',arrow=True):
 for a,b in zip(pts,pts[1:]):s.line(*a,*b,color,2)
 if arrow:
  a,b=pts[-2:];ang=math.atan2(b[1]-a[1],b[0]-a[0]);q=11
  points=[b,(b[0]-q*math.cos(ang-.5),b[1]-q*math.sin(ang-.5)),(b[0]-q*math.cos(ang+.5),b[1]-q*math.sin(ang+.5))]
  s.d.polygon([(int(x*2),int(y*2)) for x,y in points],fill=COL[color]);s.svg.append('<polygon points="'+' '.join(f'{x:.1f},{y:.1f}' for x,y in points)+'" fill="'+COL[color]+'"/>')
 if label and lxy:s.text(lxy[0],lxy[1],label,17,'muted',center=True)

def actor(s,cx,cy,label):
 circle(s,cx,cy,24);s.line(cx,cy+24,cx,cy+103,'blue',3)
 s.line(cx-45,cy+55,cx+45,cy+55,'blue',3)
 s.line(cx,cy+103,cx-40,cy+155,'blue',3);s.line(cx,cy+103,cx+40,cy+155,'blue',3)
 s.text(cx,cy+165,label,25,'ink',True,center=True)

def store(s,x,y,w,label):
 s.line(x,y,x+w,y,'blue',2);s.line(x,y+65,x+w,y+65,'blue',2);s.line(x,y,x,y+65,'blue',2)
 s.text(x+15,y+12,label,20,'ink')

def corrected_fig1():
 s=Scene(1700,900);heading(s,'Agile System Development Lifecycle','FixItPro development activities within an iterative cycle')
 rows=[
  ('Requirements gathering','Identify customer search, worker response, and administrator review needs.'),
  ('Planning','Prioritize role modules, booking milestones, data and evaluation tasks.'),
  ('System design','Model database relations, DSS weights, geofence rules, and screens.'),
  ('Development','Build PHP services, MariaDB access, and responsive role interfaces.'),
  ('Testing','Check offers, scheduling, authorization, travel, arrival, and cash records.'),
  ('Evaluation','Assess task outcomes and planned ISO/IEC 25010 quality criteria.'),
  ('Iteration and refinement','Revise findings, update the design, and repeat targeted tests.'),
 ]
 pos=[(65,180),(455,180),(845,180),(1235,180),(1235,525),(845,525),(455,525)]
 for i,((t,b),(x,y)) in enumerate(zip(rows,pos)):
  s.box(x,y,360,200,f'{i+1}. {t}',b,'gpale' if i==6 else 'pale',23,20)
 for i in range(3):s.arrow(pos[i][0]+360,280,pos[i+1][0]-12,280)
 s.arrow(1415,380,1415,515)
 for i in (4,5):s.arrow(pos[i][0]-12,625,pos[i+1][0]+360,625)
 poly(s,[(455,625),(235,625),(235,380)],'next iteration',(260,760))
 s.save('Figure_01_Agile')

def corrected_fig8():
 s=Scene(2100,1500);heading(s,'UML Use Case Diagram','FixItPro system boundary and actor associations')
 s.rect(385,315,1660,1105,'white','blue',0);s.text(1215,325,'FixItPro',30,'ink',True,center=True)
 actors=[('Customer',660),('Worker',1180),('Administrator',1700)]
 cases=[
  ['Register or log in','View DSS recommendations','Select worker and send offer','Track or cancel booking','Confirm cash and review'],
  ['Register and verify','Manage profile and schedule','Accept or decline offer','Travel and verify arrival','Complete work and record cash'],
  ['Authenticate by OTP','Verify worker documents','Manage users and services','Oversee bookings and disputes','Monitor cash and audit records'],
 ]
 for j,(name,cx) in enumerate(actors):
  actor(s,cx,85,name)
  x=420+j*520;bus=x+18
  for i,case in enumerate(cases[j]):
   y=380+i*200
   # Separate association for each oval; an external side route avoids crossing use cases.
   poly(s,[(cx,305),(bus-5-i*3,305),(bus-5-i*3,y+67),(x+48,y+67)],arrow=False,color='line')
   oval(s,x+48,y,395,135,case,'gpale' if 'cash' in case.lower() else 'pale',22)
 s.save('Figure_08_Use_Cases')

def corrected_fig10():
 s=Scene(2050,1490);heading(s,'Data Flow Diagram Level 1','Decomposition of Process 0; arrows show data, not control sequence')
 # External entities use square corners; numbered processes use round corners; stores use open rectangles.
 entities=[('Customer',45,265),('Worker',1660,220),('Worker (same entity)',45,1110),('Administrator',1660,690),('Location and mail services',1660,1080)]
 for name,x,y in entities:s.rect(x,y,340,130,'white','blue',0);s.text(x+170,y+43,name,22,'ink',True,center=True)
 processes=[('1.0 Account management',460,160),('2.0 Discovery and DSS',460,505),('3.0 Booking and scheduling',1040,160),('4.0 Travel and arrival',1040,505),('5.0 Completion, cash and review',460,850),('6.0 Cancellation and oversight',1040,850)]
 for name,x,y in processes:s.rect(x,y,360,170,'gpale','blue',32);s.text(x+180,y+57,name,22,'ink',True,center=True)
 stores=[('D1 Accounts and profiles',450,375),('D2 Bookings and offers',1030,375),('D3 GPS and arrival',1030,720),('D4 Cash, reviews, cases',450,1065),('D5 Audit and notices',1030,1065)]
 for name,x,y in stores:store(s,x,y,380,name)
 # Balanced external exchanges from the Level 0 context diagram.
 poly(s,[(385,290),(460,220)],'credentials',(410,210));poly(s,[(460,282),(385,340)],'auth status',(414,322))
 poly(s,[(385,360),(420,360),(420,590),(460,590)],'search criteria',(390,510));poly(s,[(460,650),(405,650),(405,390),(385,390)],'ranked options',(345,660))
 poly(s,[(385,275),(420,275),(420,125),(1040,125),(1040,185)],'selected offer',(910,108))
 poly(s,[(1660,260),(1400,260)],'offer response',(1510,225));poly(s,[(1400,315),(1660,315)],'offers / status',(1515,325))
 poly(s,[(1660,335),(1590,335),(1590,610),(1400,610)],'GPS / arrival',(1505,510))
 poly(s,[(385,1150),(460,950)],'cash record',(375,1020));poly(s,[(460,1000),(385,1200)],'cash status',(405,1115))
 poly(s,[(1660,730),(1400,925)],'decisions',(1545,790));poly(s,[(1400,965),(1660,780)],'queues / reports',(1540,940))
 poly(s,[(1660,1130),(1470,1130),(1470,635),(1400,635)],'map / location data',(1510,585))
 poly(s,[(1400,970),(1540,970),(1540,1180),(1660,1180)],'notification requests',(1550,1010))
 # Process-to-process and store exchanges; these are data dependencies.
 poly(s,[(820,245),(1040,245)],'eligible identity',(930,205))
 poly(s,[(820,590),(1040,590)],'selected worker / criteria',(920,550))
 poly(s,[(1220,330),(1220,375)],'booking records',(1330,343));poly(s,[(1220,440),(1220,505)],'accepted booking',(1328,448))
 poly(s,[(1220,675),(1220,720)],'GPS evidence',(1320,685));poly(s,[(1030,765),(1000,765),(1000,935),(820,935)],'completion state',(905,805))
 poly(s,[(640,330),(640,375)],'account data',(735,340));poly(s,[(640,440),(640,505)],'worker profile',(730,450))
 poly(s,[(640,675),(640,850)],'recommendation context',(720,745))
 poly(s,[(640,1020),(640,1065)],'cash / reviews',(740,1030))
 poly(s,[(1220,1020),(1220,1065)],'case / audit',(1320,1030))
 # Cash confirmation and review enter 5.0 from Customer; administrative handling remains 6.0.
 poly(s,[(385,390),(395,390),(395,935),(460,935)],'cash response / review',(340,850))
 s.text(45,1385,'D1–D5 are logical groups of the verified MariaDB tables. External flow categories match Figure 9.',20,'muted')
 s.save('Figure_10_DFD_Level_1')

def corrected_fig11():
 s=Scene(1200,1330);heading(s,'Entity Relationship Diagram','Readable core; Appendix A contains every physical relationship')
 nodes=[('users',35,170),('worker_profiles',425,170),('categories',815,170),('bookings',425,520),('booking_cancellation_cases',35,895),('booking_payment_acknowledgments',425,895),('reviews',815,895)]
 coords={n:(x,y,350,230) for n,x,y in nodes}
 rel=[('users','worker_profiles','0..1'),('users','bookings','0..*'),('categories','bookings','0..*'),('bookings','booking_cancellation_cases','0..*'),('bookings','booking_payment_acknowledgments','0..1'),('bookings','reviews','0..1')]
 for parent,child,card in rel:
  a=coords[parent];b=coords[child];start=(a[0]+175,a[1]+230);end=(b[0]+175,b[1]);
  if parent=='users' and child=='worker_profiles':start=(a[0]+350,a[1]+110);end=(b[0],b[1]+110)
  if parent=='categories' and child=='bookings':start=(a[0]+100,a[1]+230);end=(b[0]+350,b[1]+80)
  poly(s,[start,end],arrow=False,color='line');s.text(start[0]+8,start[1]+5,'1',23,'blue',True);s.text(end[0]+8,end[1]-35,card,22,'blue',True)
 for n,x,y in nodes:
  cs=[c for c in SCHEMA['columns'] if c['TABLE_NAME']==n];pks=[c['COLUMN_NAME'] for c in cs if c['COLUMN_KEY']=='PRI'];fks=[f for f in SCHEMA['foreign_keys'] if f['TABLE_NAME']==n]
  body='PK '+', '.join(pks)+'\n'+'\n'.join(f"FK {f['COLUMN_NAME']}" for f in fks[:5])
  s.box(x,y,350,230,n,body,'gpale' if n=='bookings' else 'pale',23 if len(n)<22 else 19,22)
 s.text(35,1215,'1 = one parent; 0..1 = optional unique child; 0..* = zero or many children.',24,'muted')
 s.text(35,1255,'The Appendix A key list includes every FK target, including links omitted from this focused view.',22,'muted')
 s.save('Figure_11_Core_ERD')

def complete_erd():
 s=Scene(5000,3450);heading(s,'Complete Physical Entity Relationship Diagram','31 tables; 55 declared foreign keys from the current skilledworkers schema')
 cols={t:[] for t in SCHEMA['tables']}
 for c in SCHEMA['columns']:cols[c['TABLE_NAME']].append(c)
 positions={n:(60+(i%6)*820,155+(i//6)*530) for i,n in enumerate(SCHEMA['tables'])}
 for f in SCHEMA['foreign_keys']:
  a=positions[f['REFERENCED_TABLE_NAME']];b=positions[f['TABLE_NAME']]
  s.line(a[0]+355,a[1]+180,b[0]+355,b[1]+180,'line',2)
 for n,(x,y) in positions.items():
  pk=[c['COLUMN_NAME'] for c in cols[n] if c['COLUMN_KEY']=='PRI']
  fk=[f"{f['COLUMN_NAME']} → {f['REFERENCED_TABLE_NAME']}.{f['REFERENCED_COLUMN_NAME']}" for f in SCHEMA['foreign_keys'] if f['TABLE_NAME']==n]
  body='PK: '+', '.join(pk)+'\n'+'\n'.join(fk or ['No declared FK'])
  s.box(x,y,710,370,n,body,'gpale' if n=='bookings' else 'pale',24 if len(n)<27 else 21,18)
 s.text(60,3310,'Lines show declared relationships. Each child FK names its parent key; cardinalities and all key pairs are tabulated in Appendix A.',21,'muted')
 s.save('Supplement_Complete_31_Table_ERD')

def chapter1():
 s=Scene(1400,1130);heading(s,'FixItPro household service workflow','Customer choice, worker response, and administrator oversight')
 lanes=[('Customer',60),('Worker',490),('Administrator',920)]
 for name,x in lanes:s.rect(x,140,410,900,'white','line',0);s.text(x+205,155,name,27,'ink',True,center=True)
 steps=[
  ['Register / log in','Compare services and DSS results','Select worker and submit offers','Review response and track booking','Confirm cash record; leave review'],
  ['Register; submit credentials','Set profile, services, schedule','Review and respond to offers','Travel; verify arrival; complete','Record cash received or not received'],
  ['OTP-protected sign in','Review worker documents','Approve or reject verification','Oversee bookings and disputes','Monitor cash acknowledgments'],
 ]
 for j,(_,x) in enumerate(lanes):
  for i,label in enumerate(steps[j]):
   y=225+i*156;s.box(x+28,y,354,105,label,'','gpale' if i==3 else 'pale',19)
   if i<4:s.arrow(x+205,y+105,x+205,y+145)
 poly(s,[(410,512),(490,512)],'offer',(450,474));poly(s,[(845,668),(920,668)],'oversight',(875,630))
 s.text(60,1070,'Cash is exchanged directly by participants; the platform records acknowledgments, not payment processing or worker payouts.',18,'muted')
 s.save('Chapter_I_Service_Workflow')

def chapter2():
 s=Scene(1440,1030);heading(s,'Conceptual Framework','Input–Process–Output with feedback to refinement')
 boxes=[('INPUT',50,'Customer request and location\nWorker profile, services and schedule\nRatings and verified status\nBooking and travel data'),('PROCESS',505,'Bacolod geofence and eligibility\nRule-based DSS ranking\nCustomer selects worker\nMultiple Booking Offers\nWorker response, service completion\nCash Payment Acknowledgment'),('OUTPUT',960,'Ranked provider options\nSelected booking and status\nArrival and completion records\nCash acknowledgment state\nReviews and admin records')]
 for title,x,body in boxes:s.box(x,190,430,600,title,body,'gpale' if title=='PROCESS' else 'pale',29,22)
 s.arrow(480,485,495,485);s.arrow(935,485,950,485)
 s.box(270,845,900,120,'USER FEEDBACK','Customer review or discrepancy; worker response; administrator review; results inform the next iteration.','opale',25,19)
 poly(s,[(1175,790),(1175,835)],arrow=True);poly(s,[(270,905),(80,905),(80,805)],arrow=True)
 s.save('Chapter_II_Conceptual_Framework')

for f in (corrected_fig1,corrected_fig8,corrected_fig10,corrected_fig11,complete_erd,chapter1,chapter2):f()
