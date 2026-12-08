from pathlib import Path
from docx import Document
from docx.shared import Inches,Pt
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from io import BytesIO
import re,json
from docx.enum.section import WD_SECTION_START

BASE=Path(__file__).resolve().parent
SRC=Path('C:/Users/empoy/Downloads/FixItPro_Chapters_1-3 (1).docx')
FIG=BASE/'FixItPro_Figures_Source'
OUT=BASE/'FixItPro_Chapters_1-3_UPDATED.docx'
FIGDOC=BASE/'FixItPro_Figures_1-12.docx'

figures=[
 ('Agile System Development Lifecycle','Figure_01_Agile.png','Requirements identify the role workflows; planning prioritizes modules; design models schema, DSS weights, geofence rules, and screens; development builds PHP and MariaDB features; testing checks booking, location, authorization, and cash records; evaluation examines task outcomes; refinement applies findings to the next iteration.'),
 ('Network Architecture','Figure_02_Network.png','Customer, worker, and administrator browsers communicate with the PHP application, which reads the MariaDB database and calls configured location, mapping, or mail services. The verified environment is local XAMPP.'),
 ('Database Architecture','Figure_03_Database.png','The 31 verified tables are grouped by accounts, worker data, bookings, cancellation, location, feedback, cash acknowledgments, and administrative records. The groups represent responsibilities rather than separate databases.'),
 ('Application / Module Architecture','Figure_04_Modules.png','The customer, worker, and administrator interfaces use shared PHP services for authentication, recommendations, booking, notifications, and database operations.'),
 ('Security Architecture','Figure_05_Security.png','The diagram identifies password and session controls, administrator OTP, role and request authorization, CSRF checks, protected document access, and audit records confirmed in the codebase.'),
 ('Integration Architecture','Figure_06_Integration.png','The application connects its role interfaces and internal APIs to MariaDB. Browser geolocation, map services, and configured email transport are external dependencies; cash acknowledgment is an internal workflow.'),
 ('Deployment Architecture','Figure_07_Deployment.png','The verified local deployment uses browser clients, Apache and PHP in XAMPP, private file storage, and the skilledworkers MariaDB database on port 3307. Public hosting remains subject to separate deployment verification.'),
 ('UML Use Case Diagram','Figure_08_Use_Cases.png','Customer, Worker, and Administrator are actors outside the FixItPro system boundary. Each association connects an actor to a role-specific oval use case. Customer selection creates an offer; worker response and service delivery follow; administrators verify and oversee records.'),
 ('Data Flow Diagram – Level 0 (Context Diagram)','Figure_09_DFD_Level_0.png','Process 0 receives requests and decisions from customers, workers, and administrators and exchanges only required data with verified external services. Internal data stores are intentionally outside this context diagram.'),
 ('Data Flow Diagram – Level 1','Figure_10_DFD_Level_1.png','Process 0 is decomposed into six numbered processes with D1–D5 logical data stores. Labeled arrows identify data exchanged with Customer, Worker, Administrator, and location or mail services. The external exchange categories balance with Figure 9; the process positions do not imply a fixed execution order.'),
 ('Entity-Relationship Diagram (ERD)','Figure_11_Core_ERD.png','The core physical view shows visible parent-child links, PK and FK fields, and cardinalities for the principal tables. Appendix A embeds the complete 31-table physical ERD and tabulates every one of the 55 declared foreign keys from the current skilledworkers database.'),
 ('Input Screens Layout','Figure_12_Input_Screens.png','These four plates are fresh browser captures of the current public worker discovery, login, customer registration, and worker registration pages. Protected role pages are described in the text but are not claimed as verified screenshots.'),
]

replacements={
92:"Location is particularly important in household repair because a service technician must travel to the customer's home. Location-based recommendation research supports using location and available time to present relevant options (Yu et al., 2009), while geofencing research describes virtual boundaries that can improve location relevance (Sasaki et al., 2024). FixItPro applies a Bacolod City service boundary to discovery. During an accepted booking, an authorized worker may share booking-specific GPS positions after starting travel. Arrival requires an explicit worker action supported by a fresh, accurate GPS fix near the confirmed destination, or independent customer or administrator confirmation when the GPS route is unavailable; routine GPS updates alone do not mark arrival.",
94:"FixItPro is a web-based Decision Support System for household repair service booking and provider selection in Bacolod City. The implemented prototype uses HTML, CSS, JavaScript, PHP, and MariaDB. Customers can compare worker profiles, services, ratings, availability, and rule-based recommendations, then select a worker and submit a booking offer. The platform supports multiple pending offers subject to eligibility and scheduling checks; the selected worker accepts, declines, or proposes another time. The system does not assign a worker automatically.",
95:"FixItPro does not employ technicians, supply tools, inspect completed work, or process online payments. Cash changes hands directly between the customer and worker. After a completed booking, the worker may record cash received or not received, and the customer may confirm the reported amount or report a discrepancy; the record is an acknowledgment, not a gateway transaction or platform payout. Complaints and cancellation disputes can be reviewed by administrators, but the platform does not guarantee workmanship. Browser location access requires permission and an appropriate secure context (MDN Web Docs, 2024). Password hashing is used for account security, consistent with OWASP guidance against plaintext password storage (OWASP Foundation, 2025).",
96:"Figure A. FixItPro household service workflow",
100:"To develop a Bacolod City location feature that filters eligible workers, presents nearby providers on an interactive map, supports booking-specific travel tracking, and verifies arrival through eligible GPS evidence or independent manual confirmation.",
101:"To develop customer-selected booking and multiple-offer workflows, appointment scheduling and rescheduling, worker acceptance or rejection, cancellation and dispute handling, service completion, and worker availability management.",
102:"To design a rule-based decision support feature that ranks eligible workers using Bayesian-adjusted service quality (40%), proximity (40%), and availability (20%), while leaving the final provider choice to the customer.",
106:"This study covers the design and implementation of FixItPro as a mobile-responsive web application for household repair service booking and provider selection in Bacolod City. The prototype supports customer and worker accounts, administrator worker verification, worker profiles and services, schedule availability, rule-based DSS recommendations, customer-selected multiple booking offers, worker responses, scheduling and rescheduling, booking cancellation and disputes, authorized travel tracking, arrival verification, service completion, reviews, notifications, and Cash Payment Acknowledgment. The front end uses HTML, CSS, and JavaScript; PHP provides server logic; MariaDB stores relational records. Users access the interface through a browser on a phone or computer. Researcher-led pilot evaluation remains a planned academic activity.",
108:"The study is limited to household service categories supported by the platform in Bacolod City and excludes large-scale construction and specialized industrial work. The rule-based DSS is not predictive AI or machine learning, and a recommendation never assigns a worker automatically. Browser GPS requires permission and suitable device conditions; tracking is restricted to an authorized accepted-booking travel session. GPS arrival is conditional on a confirmed destination and valid fix, with an independent manual route when those conditions cannot be met. Cash is exchanged directly by participants; the system records acknowledgments and discrepancies but does not process payment, manage payouts or platform revenue, generate invoices, or bill overtime. Internet, GPS, browser, and local deployment conditions can affect operation.",
119:"DECISION SUPPORT SYSTEM. This is the rule-based feature that filters eligible workers and ranks them using Bayesian-adjusted customer ratings (40%), proximity (40%), and availability (20%). The customer compares the results and makes the final selection.",
121:"GEOFENCING. This refers to applying a virtual geographic boundary to location information (Sasaki et al., 2024). FixItPro uses a Bacolod City service boundary in worker discovery and a conditional 100-meter arrival threshold for a confirmed booking destination; an authorized worker must explicitly initiate arrival verification.",
159:"Input. Customer accounts and requests; service categories; worker profiles, approved services and schedules; booking address or coordinates; Bayesian-adjusted ratings; authorized travel fixes; completion records; cash acknowledgment and dispute information.",
160:"Process. The system validates accounts and worker eligibility, filters the Bacolod City service area, ranks eligible providers using weighted quality, proximity, and availability criteria, accepts customer-selected booking offers, checks schedules and status changes, handles travel and conditional arrival verification, records completion, and manages reviews, disputes, and participant cash acknowledgments.",
161:"Output. The system presents ranked eligible worker options, map and profile information, booking offers and status history, authorized travel status, arrival and completion records, review information, and cash acknowledgment states. These outputs support customer choice and administrator oversight.",
162:"User Feedback. Customers may submit ratings and reviews after eligible completed services and report booking or cash discrepancies. Workers may respond to offers and submit relevant evidence. Administrators may review verification and dispute records. Feedback and tested findings inform later Agile refinement.",
187:"This study will use a Developmental Research Design to design, implement, test, and refine FixItPro as a web-based Decision Support System for household repair booking and provider selection in Bacolod City. The implemented software provides the technical artifact; the planned study evaluation will assess whether the artifact meets the approved research objectives.",
188:"The developmental work translates customer, worker, and administrator needs into account, verification, discovery, booking, scheduling, travel, arrival, review, cancellation, and cash acknowledgment functions. Any data gathered from respondents and formal quality assessment will be reported only after the planned instruments and evaluation activities are completed.",
190:"The researchers will use an Agile System Development Lifecycle for FixItPro. The approach supports iterative refinement of related modules as workflow, interface, and validation findings are examined. Agile principles emphasize working software, collaboration, and response to change (Agile Manifesto, 2001).",
191:"The lifecycle comprises requirements gathering, planning, system design, development, testing, evaluation, and iteration or refinement. Each iteration may focus on connected features such as authentication, worker verification, DSS discovery, booking offers, location services, or cash acknowledgment. Figure 1 summarizes this cycle.",
207:"FixItPro uses a browser-based client-server architecture with PHP application logic and a centralized MariaDB database. Customer, worker, and administrator pages are mobile-responsive web interfaces. The application handles authentication, eligibility, recommendations, booking transactions, arrival evidence, payment acknowledgments, and administrative oversight.",
208:"The logical request path is browser interface to Apache/PHP, then application services to MariaDB or a configured external service, and back to the browser. Customer selection creates an offer to a named worker. Worker acceptance and later travel, arrival, completion, and cash acknowledgment are distinct controlled steps.",
210:"Customer, worker, and administrator devices use a browser to reach the PHP application. The verified local stack is XAMPP Apache with the skilledworkers MariaDB database on port 3307. Map tiles, browser geolocation, geocoding where configured, and email transport are separate service dependencies. Figure 2 identifies these network relationships without assuming a public cloud deployment.",
211:"Browser geolocation requires user permission and a supported secure context (MDN Web Docs, 2024). The application must handle unavailable coordinates and permission denial. Booking addresses without confirmed exact coordinates use the independent manual arrival path; they are not treated as GPS-proven destinations.",
216:"The current skilledworkers schema contains 31 base tables and 55 declared foreign keys, verified by read-only queries against the local database. It separates users, worker profiles and schedules, booking and offer history, cancellation cases, GPS and arrival records, reviews, cash acknowledgment records, notifications, and administrative logs. Figure 3 groups all current tables by responsibility; the retired trusted_devices table is absent.",
221:"The application has customer, worker, and administrator role interfaces backed by shared PHP services. Customer functions cover registration, discovery, DSS results, profiles, booking, tracking, history, cash confirmation, reviews, and complaints. Worker functions cover verification, profile and services, availability, offer responses, travel, completion, cash records, and work history. Administrator functions cover OTP access, worker and user management, booking oversight, disputes, payment acknowledgment monitoring, and audit records.",
222:"Customer Module – registration and login; eligible worker discovery and DSS ranking; profile comparison; customer-selected multiple booking offers; schedule choice; tracking and history; permitted cancellation or rescheduling; cash acknowledgment confirmation or discrepancy report; reviews and complaints.",
223:"Worker Module – registration and document verification; profile, services, and schedule management; incoming offers with acceptance, rejection, or alternate-time proposal; authorized travel and arrival; service completion; cash receipt or nonreceipt record; and confirmed cash history.",
224:"Administrator Module – OTP-protected authentication; worker verification; account and service management; booking and cancellation oversight; complaint and review moderation; cash acknowledgment monitoring; and recorded administrative actions.",
228:"The codebase uses hashed passwords, login-attempt checks, role-based page restrictions, sessions, CSRF tokens, input validation, protected private-document delivery, and booking and cash-acknowledgment authorization. Administrator login has a separate email OTP step. These are application controls; the diagram does not claim a trusted-device feature or unverified encryption controls.",
229:"Customer and worker booking actions check the participating account and allowable booking state. Cash acknowledgment actions check the worker or customer role and the completed booking. Administrative interventions are recorded in admin_audit_log. The security mechanisms are summarized in Figure 5.",
230:"Deployment should configure HTTPS and session-cookie settings appropriate to its host. Such production configuration is a deployment requirement, not evidence that a public production site has been deployed. Password hashing follows the principle of storing verifiers rather than plaintext (OWASP Foundation, 2025).",
234:"FixItPro's internal integrations connect browser interfaces, PHP APIs, DSS scoring, booking services, notifications, geofence logic, and MariaDB. External dependencies include browser geolocation, mapping or geocoding services, and configured email delivery for OTP or notifications. The Cash Payment Acknowledgment workflow records participant statements in internal tables; it does not invoke a payment gateway.",
235:"Customer selection remains the source of a booking offer, subject to worker eligibility and schedule validation. A worker can accept, decline, or propose another time; the system does not assign workers automatically. Figure 6 distinguishes internal components from external services.",
240:"The verified development environment is local XAMPP: Apache serves the PHP application, MariaDB stores skilledworkers records on port 3307, and the application uses configuration and protected file storage. Browser-based customer, worker, and administrator clients communicate with the application. Figure 7 represents this verified environment.",
241:"FixItPro is a mobile-responsive web application rather than a native mobile application. A production host, public domain, TLS setup, and external-service delivery must be documented separately if deployed; they are not assumed from the local source tree.",
246:"The three primary actors are Customer, Worker, and Administrator. Customers discover and select workers, create and manage offers, track accepted work, confirm cash records, and review completed services. Workers manage profiles and schedules, respond to offers, share authorized travel location, verify arrival, complete work, and record cash status. Administrators verify worker documents, oversee bookings and disputes, and review acknowledgment and audit records. Figure 8 presents the role use cases.",
250:"The Level 0 DFD treats FixItPro as one process exchanging data with Customer, Worker, Administrator, and verified external location or mail services. It omits internal tables. The Level 1 DFD decomposes that process into six numbered functions: account management; discovery and DSS; booking and scheduling; travel and arrival; completion, cash, and review; and cancellation and oversight. Its D1–D5 data stores group related verified tables. Figures 9 and 10 present the two levels.",
251:"Customer inputs include account data, service and location criteria, selected worker and schedule, booking decisions, cash confirmation or discrepancy, review, and complaint details. Worker inputs include account and verification data, services and availability, offer decisions, authorized GPS fixes, arrival or completion actions, and cash records. Administrators submit verification, account, booking, and dispute decisions. Verified external services provide location, map, or mail responses. The same external exchange categories appear in both DFD levels.",
255:"The live schema uses users as core identity, worker_profiles for provider details, categories and worker_services for service classification, and bookings for customer-selected transactions. Child tables hold status history, arrival requests, cancellations, complaints, reviews, notifications, and cash-payment acknowledgments or events. Figure 11 shows principal PK and FK relationships. Appendix A contains the complete 31-table physical ERD and all 55 declared foreign-key pairs.",
259:"The principal schema entries below are drawn from the verified local database. Figure 3 groups all 31 tables; Figure 11 shows the readable core relationships; Appendix A embeds the complete physical ERD and a table of every declared foreign key.",
263:"The implemented interface is a responsive web interface with role-specific navigation. Customer screens support worker discovery, profiles, selected-worker booking, tracking, history, reviews, and cash confirmation. Worker screens support schedule and service management, incoming offers, travel, completion, and cash records. Administrator screens support verification, booking and dispute oversight, and payment acknowledgment monitoring.",
264:"Figure 12 presents fresh captures of four current public browser pages: worker discovery, login, customer registration, and worker registration. The crops keep forms readable and exclude worker names from the discovery panel. Protected booking and administrator screens remain described by the interface workflow; they were not independently captured for this revision.",
}

def set_text(p,t):
 p.text=t

def after(doc,anchor,text='',style='Normal'):
 p=doc.add_paragraph(style=style);p.text=text
 anchor._p.addnext(p._p)
 return p

def add_figure(doc,anchor,num):
 title,name,explanation=figures[num-1]
 if num==12:
  cap=after(doc,anchor,f'Figure 12. {title}')
  cap.alignment=WD_ALIGN_PARAGRAPH.CENTER
  exp=after(doc,cap,explanation)
  for i in range(1,5):
   plate=after(doc,exp if i==1 else plate,'')
   plate.alignment=WD_ALIGN_PARAGRAPH.CENTER
   plate.add_run().add_picture(str(FIG/f'Figure_12_Screen_{i:02}.png'),width=Inches(4.7))
   plate.paragraph_format.keep_together=True
  return plate
 img=after(doc,anchor,'')
 img.alignment=WD_ALIGN_PARAGRAPH.CENTER
 img.paragraph_format.space_before=Pt(9);img.paragraph_format.space_after=Pt(4)
 img.add_run().add_picture(str(FIG/name),width=Inches(5.75))
 cap=after(doc,img,f'Figure {num}. {title}')
 cap.alignment=WD_ALIGN_PARAGRAPH.CENTER
 cap.paragraph_format.space_after=Pt(5)
 cap.paragraph_format.keep_with_next=True
 exp=after(doc,cap,explanation)
 exp.paragraph_format.space_after=Pt(9)
 return exp

schema=json.loads((FIG/'verified_schema.json').read_text(encoding='utf-8-sig'))
def add_physical_appendix(target,landscape=False,new_page=True):
 if new_page:target.add_page_break()
 target.add_paragraph('Appendix A. Complete Physical Entity-Relationship Diagram',style='Heading 1')
 target.add_paragraph('The embedded overview covers all 31 current skilledworkers tables. The tables following it make every primary key and all 55 declared foreign-key relationships legible at normal page scale. A child cardinality of 0..1 denotes a unique foreign key; 0..* denotes a nonunique foreign key.')
 img=target.add_paragraph();img.alignment=WD_ALIGN_PARAGRAPH.CENTER
 img.add_run().add_picture(str(FIG/'Supplement_Complete_31_Table_ERD.png'),width=Inches(8.3 if landscape else 5.7))
 h=target.add_paragraph();h.add_run('A1. Tables and primary keys').bold=True
 table=target.add_table(rows=1,cols=2);table.style='Table Grid'
 table.rows[0].cells[0].text='Table';table.rows[0].cells[1].text='Primary key'
 table.rows[0]._tr.get_or_add_trPr().append(OxmlElement('w:tblHeader'))
 for name in schema['tables']:
  keys=[c['COLUMN_NAME'] for c in schema['columns'] if c['TABLE_NAME']==name and c['COLUMN_KEY']=='PRI']
  row=table.add_row();row.cells[0].text=name;row.cells[1].text=', '.join(keys) or '(none declared)'
 h=target.add_paragraph();h.add_run('A2. Declared foreign keys and cardinalities').bold=True
 table=target.add_table(rows=1,cols=3);table.style='Table Grid'
 for cell,value in zip(table.rows[0].cells,('Child foreign key','Referenced parent key','Parent → child')):cell.text=value
 table.rows[0]._tr.get_or_add_trPr().append(OxmlElement('w:tblHeader'))
 for f in schema['foreign_keys']:
  col=next(c for c in schema['columns'] if c['TABLE_NAME']==f['TABLE_NAME'] and c['COLUMN_NAME']==f['COLUMN_NAME'])
  card='1 → 0..1' if col['COLUMN_KEY']=='UNI' else '1 → 0..*'
  row=table.add_row()
  for cell,value in zip(row.cells,(f["TABLE_NAME"]+'.'+f['COLUMN_NAME'],f['REFERENCED_TABLE_NAME']+'.'+f['REFERENCED_COLUMN_NAME'],card)):cell.text=value
 for table in target.tables[-2:]:
  for row in table.rows:
   for cell in row.cells:
    for p in cell.paragraphs:
     for run in p.runs:run.font.size=Pt(8)

doc=Document(SRC)
orig=list(doc.paragraphs)
for i,t in replacements.items():set_text(orig[i],t)
# Correct the two pre-existing Chapter I and II illustrations in place.
orig[96].style='Normal'
chapter1_image=after(doc,orig[96],'')
chapter1_image.alignment=WD_ALIGN_PARAGRAPH.CENTER
chapter1_image.add_run().add_picture(str(FIG/'Chapter_I_Service_Workflow.png'),width=Inches(5.6))
orig[164].clear()
orig[164].alignment=WD_ALIGN_PARAGRAPH.CENTER
orig[164].add_run().add_picture(str(FIG/'Chapter_II_Conceptual_Framework.png'),width=Inches(5.6))
# Replace old Chapter III images and captions after recording original paragraph references.
for i in [193,212,217,225,231,236,242,247,252,256]:
 orig[i]._element.getparent().remove(orig[i]._element)
for i in [194,213,218,226,232,237,243,248,253,257]:
 orig[i]._element.getparent().remove(orig[i]._element)
anchors=[191,211,216,224,230,235,241,246,251,251,255,265]
last={}
for n,i in enumerate(anchors,1):
 anchor=last.get(i,orig[i]);last[i]=add_figure(doc,anchor,n)

# Add a specific objective without renumbering the approved section structure.
p=after(doc,orig[102],"To support customer and worker records for service completion, Cash Payment Acknowledgment, reviews, notifications, and administrator oversight while keeping cash settlement directly between participants.")

principal=[
 ('users','Core customer, worker, and administrator accounts.'),
 ('worker_profiles','Worker details, rate, location, and rating aggregates; user_id references users.'),
 ('categories','Service classifications used in discovery and bookings.'),
 ('worker_services','Worker-to-category relationship.'),
 ('bookings','Selected customer, worker, category, appointment, and lifecycle status.'),
 ('booking_status_history','Booking transitions and the account that caused them.'),
 ('booking_arrival_requests','Manual arrival request and resolver record.'),
 ('booking_payment_acknowledgments','Participant cash status for a completed booking.'),
]
for tid in (2,3):
 table=doc.tables[tid]
 for row,(name,desc) in zip(table.rows[1:],principal):
  row.cells[0].text=name
  if tid==2:row.cells[1].text=desc
  else:
   cols=[c['COLUMN_NAME'] for c in __import__('json').loads((FIG/'verified_schema.json').read_text(encoding='utf-8-sig'))['columns'] if c['TABLE_NAME']==name]
   row.cells[1].text='; '.join(cols[:8]) + ('; …' if len(cols)>8 else '')

prior_body=list(doc._body._body)
add_physical_appendix(doc)
# This legacy file carries references after an earlier section boundary. Move the
# newly appended appendix past the final reference paragraph in XML order.
new_body=[el for el in doc._body._body if el not in prior_body]
anchor=orig[-1]._p
for el in new_body:
 el.getparent().remove(el)
 anchor.addnext(el)
 anchor=el
doc.save(OUT)

separate=Document()
sec=separate.sections[0];sec.page_width=Inches(11);sec.page_height=Inches(8.5);sec.left_margin=Inches(.7);sec.right_margin=Inches(.7);sec.top_margin=Inches(.6);sec.bottom_margin=Inches(.6)
separate.add_paragraph('FixItPro Figures 1 to 12',style='Title')
separate.add_paragraph('Chapter 3 system design figures and explanations',style='Subtitle')
for n,(title,name,exp) in enumerate(figures,1):
 if n==12:
  sec=separate.add_section(WD_SECTION_START.NEW_PAGE)
  sec.page_width=Inches(8.5);sec.page_height=Inches(11)
  sec.left_margin=Inches(.7);sec.right_margin=Inches(.7);sec.top_margin=Inches(.6);sec.bottom_margin=Inches(.6)
 elif n>1:separate.add_page_break()
 p=separate.add_paragraph(f'Figure {n}. {title}');p.style='Heading 1'
 if n==12:
  separate.add_paragraph(exp)
  for i in range(1,5):
   if i>1:separate.add_page_break()
   q=separate.add_paragraph();q.alignment=WD_ALIGN_PARAGRAPH.CENTER
   q.add_run().add_picture(str(FIG/f'Figure_12_Screen_{i:02}.png'),width=Inches(4.8))
   separate.add_paragraph(f'Figure 12 continued: {("Public worker discovery", "Login", "Customer registration", "Worker registration")[i-1]}')
  continue
 q=separate.add_paragraph();q.alignment=WD_ALIGN_PARAGRAPH.CENTER
 q.add_run().add_picture(str(FIG/name),width=Inches(5.1 if n==11 else 8.2 if n in (8,10) else 9.35))
 separate.add_paragraph(exp)
sec=separate.add_section(WD_SECTION_START.NEW_PAGE)
sec.page_width=Inches(11);sec.page_height=Inches(8.5)
sec.left_margin=Inches(.7);sec.right_margin=Inches(.7);sec.top_margin=Inches(.6);sec.bottom_margin=Inches(.6)
add_physical_appendix(separate,landscape=True,new_page=False)
separate.save(FIGDOC)
print(OUT)
print(FIGDOC)
