from pathlib import Path
from docx import Document
from PIL import Image
import json,re,zipfile,xml.etree.ElementTree as ET

p=Path(__file__).resolve().parent
src=Document('C:/Users/empoy/Downloads/FixItPro_Chapters_1-3 (1).docx')
out=Document(p/'FixItPro_Chapters_1-3_UPDATED.docx')
fig=Document(p/'FixItPro_Figures_1-12.docx')
refs=lambda d:[q.text for q in d.paragraphs if re.match(r'^[A-Z][^.]{2,100}\. \(\d{4}|n\.d\.',q.text)]
assert refs(src)==refs(out),'Reference entries changed'
def tail(d):
 a=[q.text for q in d.paragraphs][next(i for i,q in enumerate(d.paragraphs) if q.text.strip()=='REFERENCES'):next((i for i,q in enumerate(d.paragraphs) if q.text.startswith('Appendix A.')),None)]
 while a and not a[-1].strip():a.pop()
 return a
assert tail(src)==tail(out),'Reference section changed'
texts=[q.text for q in out.paragraphs]
captions=[t for t in texts if re.match(r'^Figure \d+\.',t)]
assert len(captions)==12, captions
assert [int(re.match(r'^Figure (\d+)',t).group(1)) for t in captions]==list(range(1,13))
assert len(out.inline_shapes)==18,(len(out.inline_shapes),'expected 11 main figures, 4 screen plates, 2 corrected chapter illustrations and physical ERD')
assert len(fig.inline_shapes)==16
assert 'trusted_devices' not in json.loads((p/'FixItPro_Figures_Source/verified_schema.json').read_text(encoding='utf-8-sig'))['tables']
schema=json.loads((p/'FixItPro_Figures_Source/verified_schema.json').read_text(encoding='utf-8-sig'))
assert len(schema['tables'])==31 and len(schema['foreign_keys'])==55
database_svg=(p/'FixItPro_Figures_Source/Figure_03_Database.svg').read_text(encoding='utf-8')
physical_svg=(p/'FixItPro_Figures_Source/Supplement_Complete_31_Table_ERD.svg').read_text(encoding='utf-8')
assert all(t in database_svg and t in physical_svg for t in schema['tables'])
mermaid=(p/'FixItPro_Figures_Source/Supplement_Complete_31_Table_ERD.mmd').read_text(encoding='utf-8')
assert sum(' : ' in line and ('--o{' in line or '--o|' in line) for line in mermaid.splitlines())==55
source=p/'FixItPro_Figures_Source'
for i in range(1,13):
 files=list(source.glob(f'Figure_{i:02d}_*.png'))
 main=[f for f in files if not f.name.startswith('Figure_12_Screen')]
 assert len(main)==1,(i,files)
 assert main[0].with_suffix('.svg').exists(),main[0]
 with Image.open(main[0]) as im:assert im.width>=1600 and im.height>=1500,(main[0],im.size)
 ET.parse(main[0].with_suffix('.svg'))
for i in range(1,5):
 plate=source/f'Figure_12_Screen_{i:02}.png'
 assert plate.exists() and plate.with_suffix('.svg').exists()
 ET.parse(plate.with_suffix('.svg'))
assert all(any(q.text.startswith('Appendix A.') for q in d.paragraphs) for d in (out,fig))
for d in (out,fig):
 assert len(d.tables)>=2
 assert len(d.tables[-2].rows)==32 and len(d.tables[-1].rows)==56
for f in (p/'FixItPro_Chapters_1-3_UPDATED.docx',p/'FixItPro_Figures_1-12.docx'):
 with zipfile.ZipFile(f) as z:assert z.testzip() is None
 print(f.name,f.stat().st_size,'bytes')
print('Captions',len(captions),'manuscript images',len(out.inline_shapes),'separate images',len(fig.inline_shapes))
print('References',len(refs(out)),'tables',len(schema['tables']),'FKs',len(schema['foreign_keys']))
