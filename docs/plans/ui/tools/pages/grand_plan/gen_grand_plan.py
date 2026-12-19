import json,html,collections,sys
d=json.load(open('docs/plans/ui/tools/work.json',encoding='utf8')); it={x['id']:x for x in d['items']}
e=html.escape; ACT=('open','blocked','awaiting_go','deferred')
FL=[p for p in d['phases'] if p['id'].startswith('F')]; stages=d['stages']
col={s['id']:'var(--s%d)'%(i%8) for i,s in enumerate(stages)}; stg={f:s['id'] for s in stages for f in s['fleets']}
LB={'built_operator':('Built. Waits for your check','w'),'built_outside':('Built. Waits for an outside part','w'),'partly':('Partly built','p'),'none':('Not built yet','n')}
def st(x):
    if x['status'] in('done','moot'): return ('Done' if x['status']=='done' else 'Not needed','d')
    return LB[x.get('build','none')]
def rows_of(p):
    seen=[]; 
    for ln in p.get('lanes',[]):
        for r in ln['rows']:
            if r in it and r not in seen: seen.append(r)
    for x in d['items']:
        if x['phase']==p['id'] and x['id'] not in seen: seen.append(x['id'])
    return seen
tot=collections.Counter(); per={}
for p in FL:
    c=collections.Counter(st(it[r])[1] for r in rows_of(p)); per[p['id']]=c; tot.update(c)
ran={'F%d'%i for i in range(1,18)}
H=[]
H.append('''<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Statecraft Grand Plan</title>
<meta name="claude:search" content="A grand plan page for a software project. It shows the stages with their build fleets, the built state of each fleet, the lanes and work rows of each fleet, the rows that wait for the owner, and the order of install on the owner's machines. The reader opens each fleet to see its rows.">
<style>
:root{--bg:#f6f7f9;--panel:#fff;--ink:#15202b;--mute:#5a6775;--line:#d9dee5;--s0:#7a8794;--s1:#2f6f8f;--s2:#4a7d4f;--s3:#9a6b1f;--s4:#8a4a7a;--s5:#a3453f;--s6:#4d5aa8;--s7:#2e7d78;--d:#3f8a52;--w:#b07a12;--p:#b5562e;--n:#8792a0}
@media (prefers-color-scheme:dark){:root:not([data-theme="light"]){--bg:#10151b;--panel:#182028;--ink:#e6ebf0;--mute:#9aa7b4;--line:#2b3641;--s0:#8f9ba8;--s1:#6fb3d3;--s2:#7fbf85;--s3:#d9a84e;--s4:#c58ab6;--s5:#e0857f;--s6:#96a2ec;--s7:#6cc5bd;--d:#7fbf85;--w:#e0b35a;--p:#e58e63;--n:#6c7886}}
:root[data-theme="dark"]{--bg:#10151b;--panel:#182028;--ink:#e6ebf0;--mute:#9aa7b4;--line:#2b3641;--s0:#8f9ba8;--s1:#6fb3d3;--s2:#7fbf85;--s3:#d9a84e;--s4:#c58ab6;--s5:#e0857f;--s6:#96a2ec;--s7:#6cc5bd;--d:#7fbf85;--w:#e0b35a;--p:#e58e63;--n:#6c7886}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,Segoe UI,Roboto,sans-serif}
main{max-width:1120px;margin:0 auto;padding:28px 18px 60px;display:flex;flex-direction:column;gap:26px}
h1{font-size:26px;margin:0}h2{font-size:18px;margin:0 0 10px}p{margin:0;max-width:72ch}.mute{color:var(--mute)}
.scroll{overflow-x:auto}.chart{display:grid;grid-template-columns:repeat(@N@,minmax(74px,1fr));gap:4px;min-width:@W@px}
.chart .st{grid-row:1;padding:6px 8px;border-radius:6px;color:#fff;font-size:12px;font-weight:600}
@media (prefers-color-scheme:dark){:root:not([data-theme="light"]) .chart .st{color:#10151b}}:root[data-theme="dark"] .chart .st{color:#10151b}
.chart .fl{grid-row:2;background:var(--panel);border:1px solid var(--line);border-top:4px solid;border-radius:6px;padding:6px;font-size:11.5px;display:flex;flex-direction:column;gap:5px}
.chart .fl b{display:block;font-size:13px}.fl .s{margin-top:auto;color:var(--mute);font-size:11px}
.bar{display:flex;height:8px;border-radius:4px;overflow:hidden;background:var(--line)}.bar i{display:block}
.b-d{background:var(--d)}.b-w{background:var(--w)}.b-p{background:var(--p)}.b-n{background:var(--n)}
.legend{display:flex;flex-wrap:wrap;gap:14px;font-size:13px;color:var(--mute);margin-top:10px}.legend i{display:inline-block;width:10px;height:10px;border-radius:2px;margin-right:5px}
.nums{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px}
.num{background:var(--panel);border:1px solid var(--line);border-radius:8px;padding:10px 12px}.num b{font-size:22px;display:block;font-variant-numeric:tabular-nums}
table{width:100%;border-collapse:collapse;background:var(--panel);border:1px solid var(--line)}
th,td{text-align:left;padding:7px 10px;border-bottom:1px solid var(--line);vertical-align:top}th{font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--mute)}
td.id{white-space:nowrap;color:var(--mute);font-variant-numeric:tabular-nums;font-size:13px}
details{background:var(--panel);border:1px solid var(--line);border-left:5px solid;border-radius:8px;padding:10px 14px}
details+details{margin-top:8px}summary{cursor:pointer;font-weight:600}summary span{font-weight:400;color:var(--mute)}
details .need{font-size:13.5px;color:var(--mute);margin-top:8px}details .wrap{margin-top:10px}
.pill{display:inline-block;font-size:11.5px;padding:1px 8px;border-radius:10px;border:1px solid;white-space:nowrap}
.k-d{color:var(--d)}.k-w{color:var(--w)}.k-p{color:var(--p)}.k-n{color:var(--mute)}
.rem{display:block;color:var(--mute);font-size:13px;margin-top:2px}
</style></head><body><main>
<header><h1>Statecraft Grand Plan</h1>
<p class="mute">Version 6, 2026-12-19. This page is written from the work list. The order of work is the desk order of the work list: first the fleets whose open rows need nothing from you (@FIRST@), then the other fleets. The open rows of F19, F28, F29 and F30 were read against the code on 2026-12-19: rows that were built are closed, and rows that were partly built now state only what is left. F31 holds the rows from your answers of 2026-12-19. The bars show what is done, what waits for a check, a device, an account or a second box, and what is still not built. The work list holds the detail of every row.</p></header>''')
H[-1]=H[-1].replace('@FIRST@',', '.join((d.get('desk_order') or {}).get('desk_first',[])) or 'none')
H[0]=H[0].replace('@N@',str(len(FL))).replace('@W@',str(76*len(FL)))
H.append('<section><h2>Stages and fleets</h2><div class="scroll"><div class="chart" role="img" aria-label="The stages holding the fleets in order, with the built state of each fleet">')
c0=1
for s in stages:
    n=len(s['fleets']); H.append('<div class="st" style="grid-column:%d/%d;background:%s">%s</div>'%(c0,c0+n,col[s['id']],e(s['name'].replace('Stage ','')))); c0+=n
for p in FL:
    c=per[p['id']]; n=sum(c.values()) or 1
    bar=''.join('<i class="b-%s" style="width:%.1f%%"></i>'%(k,100*c[k]/n) for k in 'dwpn' if c[k])
    _r=[it[r] for r in rows_of(p)]; _o=sum(1 for x in _r if x['status'] in ACT); state='%d open, %d closed'%(_o,len(_r)-_o)
    H.append('<div class="fl" style="border-top-color:%s"><b>%s</b>%s<div class="bar">%s</div><span class="s">%s</span></div>'%(col[stg[p['id']]],p['id'],e(p['name'].split(' ',1)[1]),bar,state))
H.append('</div></div><div class="legend"><span><i class="b-d"></i>Done</span><span><i class="b-w"></i>Built, waits for a check or an outside part</span><span><i class="b-p"></i>Partly built</span><span><i class="b-n"></i>Not built yet</span></div>')
H.append('<p class="mute" style="margin-top:8px">Each fleet shows its open and closed rows. A row closes only on evidence in the code or on a recorded walk. A fleet with open rows may have most of its code built: see the bar. The parts that need a second box are built and proved with a simulated second node. They wait for two real boxes.</p></section>')
opn=[x for x in d['items'] if x['status'] in ACT]
bo=sum(1 for x in opn if x.get('build')=='built_operator'); bx=sum(1 for x in opn if x.get('build')=='built_outside'); pa=sum(1 for x in opn if x.get('build')=='partly')
H.append('<section><h2>Where the work stands</h2><div class="nums">')
for a,b in [(len(d['items']),'rows in the work list'),(sum(1 for x in d['items'] if x['status']=='done'),'rows done'),(bo,'built, wait for your check'),(bx,'built, wait for a device, an account or a second box'),(pa,'partly built'),(len(opn)-bo-bx-pa,'not built yet'),(sum(1 for x in opn if x['blocker']=='second_node'),'rows that need a second box'),(len((d.get('desk_order') or {}).get('desk_first',[])),'fleets that need nothing from you')]:
    H.append('<div class="num"><b>%s</b>%s</div>'%(a,e(b)))
H.append('</div></section>')
H.append('<section><h2>Rows that wait for your check</h2><p class="mute" style="margin-bottom:10px">The code for these is on the demo box. Each one closes when you see it work.</p><div class="wrap scroll"><table><tr><th>Row</th><th>What</th><th>To close it</th></tr>')
for x in sorted([x for x in opn if x.get('build')=='built_operator'],key=lambda x:(x['phase'],x['order'] or 0)):
    H.append('<tr><td class="id">%s<br>%s</td><td>%s</td><td>%s</td></tr>'%(x['id'],x['phase'],e(x['title']),e(x.get('operator_step') or x.get('remains',''))))
H.append('</table></div></section><section><h2>The fleets</h2>')
for p in FL:
    c=per[p['id']]; bits=[]
    for k,t in (('d','done'),('w','built and waiting'),('p','partly built'),('n','not built')):
        if c[k]: bits.append('%d %s'%(c[k],t))
    H.append('<details style="border-left-color:%s"><summary>%s <span>%s</span></summary><p class="need">%s</p><div class="wrap scroll"><table><tr><th>Row</th><th>What</th><th>State</th></tr>'%(col[stg[p['id']]],e(p['name']),', '.join(bits),e(p['goal'])))
    for r in rows_of(p):
        x=it[r]; lab,k=st(x); rem=x.get('remains') if x['status'] in ACT and x.get('build') else ''
        H.append('<tr><td class="id">%s</td><td>%s%s</td><td><span class="pill k-%s">%s</span></td></tr>'%(r,e(x['title']),('<span class="rem">Remains: %s</span>'%e(rem)) if rem else '',k,lab))
    H.append('</table></div>%s</details>'%(('<p class="need">%s</p>'%e(p['needs'])) if p.get('needs') else ''))
H.append('''</section>
<section><h2>What is left, in order</h2>
<div class="wrap scroll"><table><tr><th>Step</th><th>What</th><th>Who</th></tr>
<tr><td>1</td><td>The setup flow (F19) is built. Voyager is wiped, runs Debian 13, and is installed by one script (F20).</td><td>Operator starts the install. Desk does the rest.</td></tr>
<tr><td>2</td><td>Every built row is seen to work on Voyager, or it is fixed (F21).</td><td>Desk</td></tr>
<tr><td>3</td><td>Vinculum is wiped and installed as the Raspberry Pi 5 template. It joins Voyager (F22).</td><td>Operator gives the command. Desk does the rest.</td></tr>
<tr><td>4</td><td>Discovery is wiped and installed as the smallest box (F23).</td><td>Operator gives the command. Desk does the rest.</td></tr>
<tr><td>5</td><td>Defiant is wiped and installed as the fourth box (F24).</td><td>Operator gives the command. Desk does the rest.</td></tr>
<tr><td>6</td><td>The four boxes work as one mesh. Two-box rows and security runs on real boxes (F25).</td><td>Desk</td></tr>
<tr><td>7</td><td>Installer packages for a PC and a Raspberry Pi. All four boxes made again from them (F26).</td><td>Desk. Operator's word to publish.</td></tr>
<tr><td>8</td><td>Personal data onto Voyager. The Glendora household joins. Isolation proof (F27).</td><td>Operator, then desk</td></tr>
</table></div></section>
<section><h2>Rulings of 2026-12-13 that shaped the plan</h2>
<div class="wrap scroll"><table><tr><th>Subject</th><th>Ruling</th></tr>
<tr><td>Money</td><td>Statecraft takes no money. A person or a body connects its own payment provider and may show its payment handles.</td></tr>
<tr><td>Websites</td><td>A site extends the owner's profile and lives only on a node the owner controls, with the owner's own domain and analytics.</td></tr>
<tr><td>Outside services</td><td>Home Assistant, UniFi and Zabbix stay outside services that the node connects to. The old media program and the outside workflow service are replaced by parts of Statecraft.</td></tr>
<tr><td>Bluesky network</td><td>No connection as an application. Posting out to outside platforms stays as ruled before.</td></tr>
<tr><td>Two-box tests</td><td>They come last. The two-box parts are built and tested with a simulated second node until then.</td></tr>
</table></div></section>
</main></body></html>''')
open(sys.argv[1],'w',encoding='utf8',newline='\n').write('\n'.join(H))
print(dict(tot),len('\n'.join(H)))
