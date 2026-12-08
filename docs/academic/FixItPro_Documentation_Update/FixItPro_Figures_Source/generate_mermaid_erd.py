"""Write a complete editable Mermaid physical ERD from read-only schema metadata."""
from pathlib import Path
import json
p=Path(__file__).resolve().parent
s=json.loads((p/'verified_schema.json').read_text(encoding='utf-8-sig'))
by_table={t:[] for t in s['tables']}
fk={(f['TABLE_NAME'],f['COLUMN_NAME']) for f in s['foreign_keys']}
for c in s['columns']:
 t=c['TABLE_NAME'];n=c['COLUMN_NAME'];key='PK' if c['COLUMN_KEY']=='PRI' else ('FK' if (t,n) in fk else '')
 if key:by_table[t].append(f'    string {n} {key}')
out=['erDiagram','    %% Generated from the local skilledworkers information_schema snapshot.','    %% Child FK to parent is many-to-one unless a unique/primary constraint applies.']
for t,columns in by_table.items():out += [f'  {t} {{',*columns,'  }']
for f in s['foreign_keys']:
 c=next(c for c in s['columns'] if c['TABLE_NAME']==f['TABLE_NAME'] and c['COLUMN_NAME']==f['COLUMN_NAME'])
 card='||--o|' if c['COLUMN_KEY'] in ('PRI','UNI') else '||--o{'
 out.append(f"  {f['REFERENCED_TABLE_NAME']} {card} {f['TABLE_NAME']} : {f['COLUMN_NAME']}")
(p/'Supplement_Complete_31_Table_ERD.mmd').write_text('\n'.join(out)+'\n',encoding='utf-8')
print(len(s['tables']),'tables',len(s['foreign_keys']),'relationships')
