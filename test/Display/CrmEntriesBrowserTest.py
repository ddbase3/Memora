"""Browser acceptance for CRM entries.

Default uses actual PHP fragments and TabControl. --component-only verifies
production JavaScript with a minimal test mount (not host acceptance).
"""
import argparse
import configparser
import html
import json
import subprocess
import threading
import os
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlparse, parse_qs

from playwright.sync_api import sync_playwright, expect

HERE = Path(__file__).resolve().parent
parser = argparse.ArgumentParser()
parser.add_argument('--root', type=Path, default=HERE.parents[3])
parser.add_argument('--component-only', action='store_true')
args = parser.parse_args()
root = args.root.resolve()
memora = HERE.parents[1]
fixture = HERE / 'CrmEntriesBrowserFixture.php'

def get_catalog(lang):
	cfg = configparser.ConfigParser(interpolation=None)
	cfg.optionxform = str
	cfg.read(memora / 'lang/CrmEntries' / (lang + '.ini'), encoding='utf-8')
	return {k: v.strip('"') for k, v in cfg['crm_entries'].items()}

def fragment(lang, dev):
	if not args.component_only:
		return subprocess.check_output(['php', str(fixture), lang, 'fragment', 'dev' if dev else 'asset'], text=True)
	text = get_catalog(lang)
	grid = '/plugin/ClientStack/' + ('dev/ModularGrid/src/' if dev else 'assets/modulargrid/')
	dialog = '/plugin/ClientStack/assets/modulardialog/'
	config = {'text': text, 'gridUrl': grid+'index.js', 'dialogUrl': dialog+'index.js',
		'endpoint': '/fixture/entries', 'exportEndpoint': '/fixture/export',
		'exportOptions': {'exporters': [{'name':'jsonreportexporter','label':'JSON'},{'name':'csvreportexporter','label':'CSV'}],
			'fields':[{'key':'id','label':'ID'},{'key':'name','label':'Name'}], 'defaultFields':['id','name']}}
	return f'''<link rel="stylesheet" href="{grid}styles/modulargrid.css"><link rel="stylesheet" href="{dialog}styles/modulardialog.css">
<link rel="stylesheet" href="/plugin/Memora/assets/crm/entries.css">
<div id="crm-test" class="memora-crm-entries" data-crm-entries><h3>{html.escape(text['title'])}</h3>
<p>{html.escape(text['description'])}</p><div data-grid></div><div data-status role="status"></div></div>
<script type="module">import {{initCrmEntries}} from '/plugin/Memora/assets/crm/entries.js';initCrmEntries(document.getElementById('crm-test'),{json.dumps(config,ensure_ascii=False)});</script>'''

def llm_fragment(lang):
	path = root / 'plugin/KeyHarbor/test/Display/KeyHarborAdministrationGridBrowserFixture.php'
	return subprocess.check_output(['php', str(path), lang, 'llm'], text=True).replace('https://fixture.invalid/', '/')

class Handler(BaseHTTPRequestHandler):
	def log_message(self, *_):
		pass

	def send(self, body, kind='text/html; charset=utf-8', status=200):
		self.send_response(status)
		self.send_header('Content-Type', kind)
		self.send_header('Cache-Control', 'no-store')
		self.end_headers()
		self.wfile.write(body.encode() if isinstance(body, str) else body)

	def do_GET(self):
		url = urlparse(self.path)
		params = parse_qs(url.query)
		if url.path == '/':
			self.server.lang = params['lang'][0]
			self.server.dev = params['dev'][0] == '1'
			content = fragment(self.server.lang,self.server.dev)
			if not args.component_only:
				initial_ajax = params['ajax'][0] == '1'
				content = subprocess.check_output(['php', str(fixture), self.server.lang, 'shell', 'ajax' if initial_ajax else 'server'], input='' if initial_ajax else content, text=True)
			else:
				content = '<section data-base3-tab-panel>'+content+'</section>'
			host = '<link rel="stylesheet" href="/plugin/Base3Template/assets/custom/style.css">'
			self.send('<!doctype html><html lang="'+self.server.lang+'"><head>'+host+'</head><body class="embed"><main>'+content+'</main></body></html>')
		elif url.path == '/tabs/entries':
			self.send(fragment(self.server.lang,self.server.dev))
		elif url.path == '/tabs/llm':
			self.send(llm_fragment(self.server.lang))
		elif url.path == '/llms':
			self.send(json.dumps({'status':'ok','data': {'llms':[{'id':'llm','name':'Fixture LLM','driver':'fixture','driverLabel':'Fixture','model':'model','connection':'fixture','connectionName':'Fixture','connectionEnabled':True,'enabled':True,'options':{}}],'total':1,'drivers':[{'driver':'fixture','label':'Fixture'}],'connections':[{'id':'fixture','name':'Fixture','type':'openai','enabled':True}],'group':'llm','connectionGroup':'connection'},'timestamp':'2026-01-01'}),'application/json')
		else:
			if self.server.dev and url.path.startswith('/plugin/ClientStack/dev/ModularGrid/modulardropdown/'):
				url = url._replace(path=url.path.replace('/dev/ModularGrid/modulardropdown/', '/assets/modulardropdown/'))
			path = memora / url.path.removeprefix('/plugin/Memora/') if url.path.startswith('/plugin/Memora/') else root / url.path.lstrip('/')
			if not path.is_file():
				self.send('Missing',status=404);return
			kind = 'text/javascript' if path.suffix=='.js' else 'text/css' if path.suffix=='.css' else 'application/octet-stream'
			self.send(path.read_bytes(),kind)

	def do_POST(self):
		request = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
		self.server.calls.append(request)
		action = request.get('action')
		def ok(data):
			self.send(json.dumps({'status':'ok','data':data}), 'application/json')
		rows = self.server.rows
		row = next((r for r in rows if r['id']==request.get('id')),None)
		if action == 'catalog': ok({'types':['person','project','file'],'canCreate':True})
		elif action == 'list':
			result = [r for r in rows if not request.get('search') or request['search'].lower() in r['name'].lower()]
			for key,value in request.get('filters',{}).items():
				if not value: continue
				if key=='type':result=[r for r in result if r['type']==value]
				if key=='archive':result=[r for r in result if r['archive']==(value=='archived')]
			result.sort(key=lambda r: int(r['id']) if request['sort']=='id' else r.get(request['sort'],'') or '', reverse=request['direction']=='desc')
			offset=(request['page']-1)*request['pageSize'];ok({'rows':result[offset:offset+request['pageSize']], 'total':len(result)})
		elif action=='detail':ok({'entry':row,'data':{'description':'Fixture detail'},'activity':{'comment_count':1,'created':None,'lastchanged':None}})
		elif action=='editor':ok({'fields':[{'field':'description','type':'text','description':'','nullable':True,'required':False}], 'data':{'description':'Fixture detail'} if row else {},'name':row['name'] if row else '', 'type':row['type'] if row else request['type']})
		elif action=='save':
			if row: row['name']=request['name']
			else: rows.append(dict(rows[0],id=str(max(int(r['id']) for r in rows)+1),name=request['name'],type=request['type'],editable=True))
			ok({'id': request.get('id',rows[-1]['id'])})
		elif action=='archive':
			for r in rows:
				if r['id'] in request['ids']: r['archive']=request['archive']
			ok({'count':len(request['ids'])})
		elif action=='delete':
			rows.remove(row);ok({'id':row['id']})
		elif action=='relations':ok({'rows':rows[:1],'total':1})
		elif action in ('connect','disconnect'):ok({'id':request['id']})
		elif action=='comments':ok({'items':[{'comment':'Fixture comment','fullname':'Fixture author','datetime':'2026-01-01'}],'count':1})
		elif action=='comment':ok({'id':'1'})
		elif self.path=='/fixture/export':
			selected=request.get('selectedRowIds',[])
			self.send(json.dumps({'rows':[r for r in rows if r['id'] in selected]}),'application/json')
		else:self.send('Unexpected request',status=400)

def reset(server):
	server.rows = [dict(id=str(n), uuid=f'{n:032x}', name=f'Entry {n:03}', type='project' if n%2 else 'person', typename='Project' if n%2 else 'Person',
		archive=n%3==0,dellock=n==124,editable=n!=124,connections=0,created='2026-01-01',changed='2026-12-01',tags=['test']) for n in range(1,126)]
	server.calls=[]

def run_round(page, server, base, n):
	lang = 'de' if n%2 else 'en'
	text = get_catalog(lang)
	page.goto(base+f'/?lang={lang}&dev={n%2}&ajax={n%2}')
	root = page.locator('[data-crm-entries]')
	rows = root.locator('.mg-table tbody tr.mg-row')
	expect(rows.first).to_be_visible(timeout=12000)
	assert len(server.calls)>1
	assert any(c.get('action')=='list' and c['page']==1 and c['pageSize']==50 for c in server.calls)
	expect(root.locator('.mg-zone').first).to_be_visible()
	expect(root.locator('.mg-table .mg-cell-label svg').first).to_be_visible()
	assert root.locator('h3').count()==1
	root.locator('.mg-table-scroll').evaluate('(node)=>{node.scrollTop=node.scrollHeight;node.dispatchEvent(new Event("scroll"));}')
	page.wait_for_function('document.querySelectorAll("[data-crm-entries] .mg-row").length > 50')
	assert any(c.get('action')=='list' and c['page']==2 for c in server.calls)
	# Search by real search control; count and filters go through the adapter.
	search = root.locator('input[type="search"]')
	if not search.count(): search = root.get_by_role('textbox', name=text['cs_grid_search'])
	search.fill('Entry 125')
	expect(rows).to_have_count(1)
	# row detail
	rows.first.focus()
	rows.first.press('Enter')
	expect(root.get_by_text('Fixture detail',exact=True)).to_be_visible()
	expect(root.get_by_role('button',name=text['fullscreen'],exact=True)).to_be_visible()
	# dialog and actual mutation transport
	root.get_by_role('button',name=text['new_entry'],exact=True).click()
	surface = page.locator('.md-surface:visible')
	expect(surface).to_be_visible()
	surface.get_by_label(text['type'],exact=True).select_option('project')
	expect(surface.get_by_label('description',exact=True)).to_be_visible()
	surface.get_by_label(text['name'],exact=True).fill('Created '+str(n))
	surface.get_by_label('description',exact=True).fill('Test')
	surface.get_by_role('button',name=text['save'],exact=True).click()
	expect(surface).to_have_count(0)
	assert any(c.get('action')=='save' and c.get('name')=='Created '+str(n) for c in server.calls)
	# Explicit mount/unload lifecycle in component mode; real TabControl in full mode.
	if args.component_only:
		page.evaluate('''() => {let p=document.querySelector('[data-base3-tab-panel]');p.dispatchEvent(new CustomEvent('base3:tab-control:unload'));p.remove();}''')
		expect(page.locator('.md-surface:visible')).to_have_count(0)
	else:
		page.locator('.base3-tab-control-primary-bar [data-base3-tab-target="llm"]').click()
		expect(page.locator('.service-config-admin .mg-row').first).to_be_visible()
		expect(root).to_have_count(0)
		page.locator('.base3-tab-control-primary-bar [data-base3-tab-target="entries"]').click()
		expect(rows.first).to_be_visible()
		expect(root.locator('table.mg-table')).to_have_count(1)

server=ThreadingHTTPServer(('127.0.0.1',0),Handler)
threading.Thread(target=server.serve_forever,daemon=True).start()
try:
	with sync_playwright() as pw:
		browser=pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_BIN') or '/usr/bin/chromium', args=['--no-sandbox'])
		for n in range(10):
			reset(server)
			page=browser.new_page(viewport={'width': 1200 if n%2 else 850,'height':900})
			page.set_default_timeout(10000)
			errors=[]
			page.on('pageerror',lambda error:errors.append(str(error)))
			run_round(page,server,f'http://127.0.0.1:{server.server_port}',n)
			assert not errors, errors
			page.close()
			print(f'Round {n+1}: PASS',flush=True)
		browser.close()
finally:
	server.shutdown()
