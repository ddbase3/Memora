"""SQLite fixture for compiled MySQL SQL. This is not a MariaDB integration test."""
import re
import sqlite3
import subprocess
from pathlib import Path

path = Path(__file__).with_name('SearchQueryCompilerSmoke.php')
def compiled_query(term):
	# SQLite cannot emulate MariaDB/MySQL collation coercibility. The PHP compiler
	# assertions check the actual CAST syntax before translating for this fixture.
	sql = subprocess.check_output(['php', str(path), term], text=True)
	sql = re.sub(r'CAST\(CHAR\(([^)]*)\) AS CHAR CHARACTER SET UTF8MB4\)', r'UTF8CHAR(\1)', sql)
	return re.sub(r'CAST\((`[^`]+`\.`[^`]+`) AS CHAR CHARACTER SET UTF8MB4\)', r'CAST(\1 AS TEXT)', sql)

db = sqlite3.connect(':memory:')
db.create_function('UTF8CHAR', -1, lambda *x: bytes(x).decode())
db.create_function('LOCATE', 2, lambda x, y: (y or '').casefold().find(x.casefold()) + 1)
db.executescript('''CREATE TABLE base3system_sysentry(id INTEGER,uuid,archive,dellock,connections,etag,created,changed,type_id INTEGER);
CREATE TABLE base3system_systype(id INTEGER, alias TEXT);
CREATE TABLE base3system_sysname(entry_id INTEGER,lang_id INTEGER,name TEXT);
CREATE TABLE base3system_sysuseraccess(entry_id INTEGER,user_id INTEGER,mode TEXT);
CREATE TABLE base3system_sysgroupaccess(entry_id INTEGER,group_id INTEGER,mode TEXT);
CREATE TABLE base3system_systagdesc(tag TEXT,description TEXT);
CREATE TABLE base3system_systag(entry_id INTEGER,tag TEXT);
CREATE TABLE base3system_systypedesc(type_id INTEGER,lang_id INTEGER,name TEXT);
CREATE TABLE base3system_sysuser(id INTEGER,lang_id INTEGER);
CREATE TABLE base3system_sysallocview(entry_id INTEGER,peer_id INTEGER);
CREATE TABLE base3system_entrytag(id INTEGER,tag TEXT);
CREATE TABLE base3system_syssearch(entry_id INTEGER,lang_id INTEGER,word INTEGER);
INSERT INTO base3system_systype VALUES(1,'contact'),(2,'tag');
INSERT INTO base3system_sysuser VALUES(42,2);''')
for i in range(1, 21):
	db.execute('INSERT INTO base3system_sysentry VALUES (?,"uuid",?,0,0,"etag","date","date",?)', (i, int(i in (6, 19)), {9: 2, 10: 2, 12: 3, 13: 4}.get(i, 1)))
	db.execute('INSERT INTO base3system_sysname VALUES(?,1,?)', (i, f'Default {i}'))
	db.execute('INSERT INTO base3system_sysuseraccess VALUES(?,?,?)', (i, 99 if i in (4, 8, 10, 20) else 42 if i in (3, 7) else 1, 'owner' if i in (4, 8, 10, 20) else 'visitor'))
	if i <= 6 or i == 8:
		db.execute('INSERT INTO base3system_syssearch VALUES(?,?,756)', (i, 3 if i == 5 else 1))
		db.execute('INSERT INTO base3system_syssearch VALUES(?,1,246)', (i,))
db.executescript('''INSERT INTO base3system_sysname VALUES(2,2,'Current 2');
INSERT INTO base3system_sysgroupaccess VALUES(8,3,'visitor');
DELETE FROM base3system_sysuseraccess WHERE entry_id=8;
INSERT INTO base3system_entrytag VALUES(9,'Müler Nacht'),(10,'Müler Nacht');
INSERT INTO base3system_sysallocview VALUES(7,9),(4,10),(14,10);
INSERT INTO base3system_systype VALUES(3,'type3'),(4,'type4');
INSERT INTO base3system_systag VALUES(11,'MÜLER NACHT'),(16,'Müler'),(18,'EMMA');
INSERT INTO base3system_systypedesc VALUES(3,2,'MÜLER NACHT'),(4,3,'MÜLER NACHT');
INSERT INTO base3system_syssearch VALUES(17,1,60),(19,1,60),(20,1,60);''')
rows = [(row[0], row[-1]) for row in db.execute(compiled_query('Müler Nacht'))]
assert rows == [(2, 'Current 2'), (3, 'Default 3'), (7, 'Default 7'), (8, 'Default 8'), (11, 'Default 11'), (12, 'Default 12')], rows
rows = [(row[0], row[-1]) for row in db.execute(compiled_query('emma'))]
assert rows == [(17, 'Default 17'), (18, 'Default 18')], rows
# User-controlled punctuation stays encoded as numeric CHAR arguments.
compiled_query("a%_\\'b")
print('Compiled SQL fixture: OK (Emma, literal tags/type labels, language, AND terms, user/group ACL, archive, linked tags)')
