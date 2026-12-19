import json,re,html,sys,collections
W=sys.argv[1]; BASE='https://demo.worldofstatecraft.org'; e=html.escape
rows={x['id']:x for x in json.load(open(W+'/rows.json',encoding='utf8'))}
o=[]
for k in 'abc': o+=json.load(open(W+'/out_%s.json'%k,encoding='utf8'))
extra=json.load(open(W+'/extra.json',encoding='utf8')) if len(sys.argv)>2 else []
NC='usa-2-north-carolina'
FILL={'slug':NC,'jurisdiction':NC,'legislature':'9297cde0-e042-4b30-9442-4a2a12576c96','executive':'f5632b11-fd6c-4fce-a0dc-f251e8ac7522','judiciary':'b44d21fe-693a-4e45-b884-3388d31b7ae0','type':'legislature','institution':'9297cde0-e042-4b30-9442-4a2a12576c96','legislature_id':NC}
AREA=[('This node',('node','setup','system','simworld')),('Settings',('settings','connections','assistant-keys','labels')),('My workspace',('workspace',)),('Household',('household',)),('Organizations',('organizations',)),('Posts, sites and rooms',('posts','site','rooms','videos','civic','atlas','s','blog','articles')),('Community',())]
def area(p):
    if not p: return 'No page to open'
    seg=p.strip('/').split('/')[0].split('?')[0]
    for n,segs in AREA:
        if seg in segs: return n
    return 'Community'
SLOW={}
def link(x):
    p=x.get('path')
    if not p: return None,''
    note=''
    f=dict(FILL)
    if x['id'] in('W-0670','W-0672'): f['legislature_id']='bra-1-brazil'
    def rep(m):
        return f.get(m.group(1),m.group(0))
    q=re.sub(r'\{([^}?]+)\??\}',rep,p)
    if '?' in q and '{' in q.split('?',1)[1]:
        q=q.split('?')[0]; note='Choose the organization on the page.'
    if '{' in q:
        pre=q.split('/{')[0]
        if x['id']=='W-0630': pre='/workspace/workouts'
        q=pre; note='Open one item from this list. The page you need is inside it.'
    elif q!=p: note='The link opens North Carolina (Brazil for the two map rows). Any other place works the same way.'
    if x['id'] in SLOW: note=(note+' ' if note else '')+SLOW[x['id']]
    return q,note
ST={'need':('Needs you','x'),'desk':('Checked by the desk','n'),'partly':('Partly built','p')}
NEED={'device': 'Needs a real device', 'provider_account': 'Needs your outside account', 'second_node': 'Needs a second box', 'operator_run': 'Needs a step only you run'}
items=[]
XI={x['id'] for x in extra}
for x in o:
    if x['id'] in XI: continue
    r=rows[x['id']]; u,note=link(x)
    bl=r.get('blocker') or 'none'; stt='need' if bl in NEED else ('partly' if r['build']=='partly' else 'desk')
    if stt=='desk': note=(note+' ' if note else '')+'The desk opened this page signed in on 2026-12-14 and it loaded. Its actions are covered by tests on the demo box.'
    items.append({'id':x['id'],'title':r['title'],'st':stt,'needs2':NEED.get(bl,''),'u':u,'note':note,'needs':x.get('needs') or '','where':x.get('where') or '','do':x.get('do') or '','no':x.get('no_page') or '','rem':r.get('remains') or '','area':area(u)})
for x in extra:
    x['st']='desk'; items.append(x)
order=[a for a,_ in AREA]+['No page to open']
by=collections.OrderedDict((a,[]) for a in order)
for i in items: by[i['area']].append(i)
for a in by: by[a].sort(key=lambda i:(i['u'] or '',i['id']))
cnt=collections.Counter(i['st'] for i in items)
H=[]
H.append('''<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Defiant Walk List</title>
<meta name="claude:search" content="A walk list for the owner of a software project. Each built work row has a direct link to its page on the demo box, what to do there, and a place to mark the result and write a note. A button copies all feedback as text.">
<style>
:root{--bg:#f5f6f8;--panel:#fff;--ink:#16202a;--mute:#5b6875;--line:#d8dde4;--acc:#2f6f8f;--ok:#3f8a52;--bad:#b5462e;--w:#2f6f8f;--x:#9a6b1f;--p:#8a4a7a;--n:#3f8a52;--field:#fff}
@media (prefers-color-scheme:dark){:root:not([data-theme="light"]){--bg:#10151b;--panel:#182028;--ink:#e6ebf0;--mute:#9aa7b4;--line:#2b3641;--acc:#6fb3d3;--ok:#7fbf85;--bad:#e58e63;--w:#6fb3d3;--x:#d9a84e;--p:#c58ab6;--n:#7fbf85;--field:#0f1419}}
:root[data-theme="dark"]{--bg:#10151b;--panel:#182028;--ink:#e6ebf0;--mute:#9aa7b4;--line:#2b3641;--acc:#6fb3d3;--ok:#7fbf85;--bad:#e58e63;--w:#6fb3d3;--x:#d9a84e;--p:#c58ab6;--n:#7fbf85;--field:#0f1419}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,Segoe UI,Roboto,sans-serif}
main{max-width:900px;margin:0 auto;padding:24px 14px 90px;display:flex;flex-direction:column;gap:18px}
h1{font-size:25px;margin:0}h2{font-size:18px;margin:14px 0 0}p{margin:0;max-width:70ch}.mute{color:var(--mute)}
.bar{position:sticky;top:0;z-index:5;background:var(--bg);padding:8px 0;display:flex;flex-wrap:wrap;gap:8px;align-items:center;border-bottom:1px solid var(--line)}
button,.chip{font:inherit;font-size:13.5px;padding:6px 12px;border-radius:16px;border:1px solid var(--line);background:var(--panel);color:var(--ink);cursor:pointer}
button[aria-pressed="true"]{border-color:var(--acc);color:var(--acc);font-weight:600}
button.go{background:var(--acc);border-color:var(--acc);color:var(--bg);font-weight:600}
button:focus-visible,a:focus-visible,textarea:focus-visible,input:focus-visible{outline:2px solid var(--acc);outline-offset:2px}
.card{background:var(--panel);border:1px solid var(--line);border-left:5px solid var(--line);border-radius:8px;padding:12px 14px;display:flex;flex-direction:column;gap:7px}
.card.s-w{border-left-color:var(--w)}.card.s-x{border-left-color:var(--x)}.card.s-p{border-left-color:var(--p)}.card.s-n{border-left-color:var(--n)}
.card.r-ok{opacity:.62}.top{display:flex;flex-wrap:wrap;gap:8px;align-items:baseline}.top b{font-size:15.5px}
.id{color:var(--mute);font-size:12.5px;font-variant-numeric:tabular-nums}.pill{font-size:11.5px;padding:1px 8px;border-radius:10px;border:1px solid;white-space:nowrap}
.k-w{color:var(--w)}.k-x{color:var(--x)}.k-p{color:var(--p)}.k-n{color:var(--n)}
a.open{display:inline-block;align-self:flex-start;max-width:100%%;overflow-wrap:anywhere;font-weight:600;color:var(--acc);text-decoration:none;border:1px solid var(--acc);border-radius:6px;padding:5px 10px}
.lab{font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--mute)}
.fb{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-top:4px}.fb label{font-size:13.5px;border:1px solid var(--line);border-radius:14px;padding:3px 10px;cursor:pointer}
.fb input{margin-right:4px}textarea{width:100%%;min-height:38px;font:inherit;font-size:14px;color:var(--ink);background:var(--field);border:1px solid var(--line);border-radius:6px;padding:6px 8px}
.sec{display:flex;flex-direction:column;gap:10px}#said{font-size:13px;color:var(--ok)}
</style></head><body><main>
<p style="border:1px solid;border-inline-start-width:5px;border-radius:8px;padding:10px 14px;margin:0 0 14px;max-width:none"><b>2026-12-19.</b> This page is the walk list of 2026-12-14 and is kept as a record. Rows were closed, rewritten and added after that date, and the pages were redesigned into five spaces, so the page names and the states here are out of date. The current list of what needs you is the three "Needs you" tabs of the rubric (/workspace/rubric), written from needs.json. The current state of each row is in the Work tab.</p>
<header><h1>Defiant Walk List</h1>
<p class="mute">%d rows. The page opens on the rows that need you: a real device, your own outside account, a second box, or a step only you run. The desk checked the other pages itself. Mark a result or add a note where you want, then press Copy feedback and paste it to the desk.</p></header>
<div class="bar" role="toolbar" aria-label="Filters and copy">
<button data-f="x" aria-pressed="true">Needs you (%d)</button><button data-f="n" aria-pressed="false">Checked by the desk (%d)</button><button data-f="p" aria-pressed="false">Partly built (%d)</button><button data-f="all" aria-pressed="false">All (%d)</button><button data-f="todo" aria-pressed="false">Not marked yet</button>
<button class="go" id="copy">Copy feedback</button><span id="said" role="status"></span></div>'''%(len(items),cnt['need'],cnt['desk'],cnt['partly'],len(items)))
for a,L in by.items():
    if not L: continue
    H.append('<section class="sec"><h2>%s <span class="mute" style="font-weight:400;font-size:14px">%d rows</span></h2>'%(e(a),len(L)))
    for i in L:
        lab,k=ST[i['st']]
        H.append('<article class="card s-%s" data-k="%s" data-id="%s"><div class="top"><b>%s</b><span class="id">%s</span><span class="pill k-%s">%s</span></div>'%(k,k,i['id'],e(i['title']),i['id'],k,lab))
        if i['u']: H.append('<a class="open" href="%s" target="_blank" rel="noopener">Open %s</a>'%(e(BASE+i['u']),e(i['u'])))
        if i['note']: H.append('<div class="mute" style="font-size:13.5px">%s</div>'%e(i['note']))
        if i['no']: H.append('<div><span class="lab">No page</span><br>%s</div>'%e(i['no']))
        if i.get('needs2'): H.append('<div><span class="lab">Why you</span><br>%s</div>'%e(i['needs2']))
        if i['needs'] and i['needs'] not in('signed-in','none'): H.append('<div><span class="lab">You need</span><br>%s</div>'%e(i['needs']))
        if i['where']: H.append('<div><span class="lab">Where</span><br>%s</div>'%e(i['where']))
        if i['do']: H.append('<div><span class="lab">Do this</span><br>%s</div>'%e(i['do']))
        if i['rem']: H.append('<div class="mute" style="font-size:13.5px"><span class="lab">Known to remain</span><br>%s</div>'%e(i['rem']))
        H.append('<div class="fb" role="group" aria-label="Result for %s">'%i['id']+''.join('<label><input type="radio" name="r-%s" value="%s">%s</label>'%(i['id'],v,t) for v,t in(('ok','Works'),('bad','Problem'),('skip','Skipped')))+'</div><textarea aria-label="Note for %s" placeholder="Note"></textarea></article>'%i['id'])
    H.append('</section>')
H.append('''</main><script>
(function(){var K='walk-list-v1',S={};try{S=JSON.parse(localStorage.getItem(K)||'{}')}catch(e){}
function save(){try{localStorage.setItem(K,JSON.stringify(S))}catch(e){}}
var cards=[].slice.call(document.querySelectorAll('.card'));
cards.forEach(function(c){var id=c.dataset.id,s=S[id]||{};
 c.querySelectorAll('input').forEach(function(r){if(s.r===r.value)r.checked=true;r.addEventListener('change',function(){(S[id]=S[id]||{}).r=r.value;c.classList.toggle('r-ok',r.value==='ok');save()})});
 if(s.r==='ok')c.classList.add('r-ok');var t=c.querySelector('textarea');t.value=s.n||'';t.addEventListener('input',function(){(S[id]=S[id]||{}).n=t.value;save()})});
var F='x';function ap(){cards.forEach(function(c){var s=S[c.dataset.id]||{};c.hidden=!(F==='all'||(F==='todo'?!s.r:c.dataset.k===F))});document.querySelectorAll('.sec').forEach(function(s){s.hidden=!s.querySelector('.card:not([hidden])')})}ap();document.querySelectorAll('[data-f]').forEach(function(b){b.addEventListener('click',function(){F=b.dataset.f;document.querySelectorAll('[data-f]').forEach(function(x){x.setAttribute('aria-pressed',x===b?'true':'false')});
 cards.forEach(function(c){var s=S[c.dataset.id]||{};c.hidden=!(F==='all'||(F==='todo'?!s.r:c.dataset.k===F))});
 document.querySelectorAll('.sec').forEach(function(s){s.hidden=!s.querySelector('.card:not([hidden])')})})});
document.getElementById('copy').addEventListener('click',function(){var L=['WALK FEEDBACK'],n=0;cards.forEach(function(c){var id=c.dataset.id,s=S[id];if(!s||(!s.r&&!s.n))return;n++;
 L.push('['+id+'] '+({ok:'Works',bad:'Problem',skip:'Skipped'}[s.r]||'No mark')+' | '+c.querySelector('b').textContent+(s.n?'\\n  note: '+s.n.replace(/\\n/g,' '):''))});
 var txt=L.join('\\n'),said=document.getElementById('said');function done(){said.textContent=n+' rows copied'}
 function fall(){var ta=document.createElement('textarea');ta.value=txt;document.body.appendChild(ta);ta.select();try{document.execCommand('copy');done()}catch(e){said.textContent='Copy failed. Select the text below.';ta.style.cssText='width:100%;height:200px';return}document.body.removeChild(ta)}
 if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(txt).then(done,fall)}else fall()});
})();
</script></body></html>''')
open(W+'/index.html','w',encoding='utf8',newline='\n').write('\n'.join(H)); print(len(items),dict(cnt),{a:len(L) for a,L in by.items()})
