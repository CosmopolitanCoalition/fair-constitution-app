import json, sys, html, os
D = os.path.dirname(os.path.abspath(__file__))
F = json.load(open(D + '/final.json', encoding='utf8'))
A = json.load(open(D + '/amend.json', encoding='utf8')) if os.path.exists(D + '/amend.json') else None
ST = json.load(open(D + '/studies.json', encoding='utf8')) if os.path.exists(D + '/studies.json') else []
e = lambda s: html.escape(str(s or ''))

stages = [dict(s) for s in F['stages']]
build = F['build_list']; questions = F['questions']; who = {}
if A:
    ids = {s['id']: i for i, s in enumerate(stages)}
    for s in A['added_stages']:
        if s['id'] in ids: stages[ids[s['id']]] = s
        else: stages.append(s)
    ch = {c['id']: c['change'] for c in A['changed_steps']}
    for s in stages:
        for st in s['steps']:
            if st['id'] in ch: st['changed'] = ch[st['id']]
    build = A['build_list']; questions = A['questions']
    who = {r['step_id']: r['asked_of'] for r in A['box_vs_person']}
inv = []
for s in ST: inv += s.get('inventory') or []

def kind(k):
    k = (k or '').lower()
    return 'req' if k.startswith('required') else ('deep' if 'deeper' in k else 'off')
KN = {'req': 'Required', 'off': 'Offered', 'deep': 'Deeper branch'}
def wk(w):
    w = (w or '').lower()
    return 'box' if w.startswith('box') else ('host' if 'host' in w else ('head' if 'head' in w else ('person' if w else '')))
WN = {'box': 'First owner, once', 'person': 'Every person', 'host': 'Community host', 'head': 'Household head', '': ''}

H = []
H.append('<p style="border:1px solid;border-inline-start-width:5px;border-radius:8px;padding:10px 14px;margin:0 0 14px;max-width:none"><b>2026-12-19.</b> This page is the design of 2026-12-14 and is kept as a record. Much of it is built now. A fresh box starts at /first-start, which runs on the guided flow engine (app/Services/Flows, resources/flows/first-start.json). The one step list is resources/js/registry/setupSteps.json. The rehearsal, the guest call seat and the later-person flow are built. The line below that says nothing is built is no longer true. What is left is in fleet F19 of the work list (/workspace/rubric), and the answers to the questions on this page are in the rubric.</p>')
H.append('<header><p class="eye">Statecraft · design, 2026-12-14</p><h1>Fresh node setup flow</h1><p class="lede">From a blank box to a person, a household, a community and their outside connections. %d stages, %d steps. Each step is required, offered with a skip, or a deeper branch. Nothing here is built yet unless a step says it uses existing pages.</p></header>' % (len(stages), sum(len(s['steps']) for s in stages)))
# diagram: stage strip
H.append('<nav class="strip" aria-label="Stages">')
for s in stages:
    c = {'req': 0, 'off': 0, 'deep': 0}
    for st in s['steps']: c[kind(st['kind'])] += 1
    tb = sum(1 for st in s['steps'] if (st.get('to_build') or '').strip())
    t = s['title'].split(':', 1)[-1].strip()
    H.append('<a class="node" href="#%s"><b>%s</b><span>%s</span><i class="bar">%s%s%s</i><small>%d steps · %d need building</small></a>' % (e(s['id']), e(s['id']), e(t), '<u class="req" style="flex:%d"></u>' % c['req'] if c['req'] else '', '<u class="off" style="flex:%d"></u>' % c['off'] if c['off'] else '', '<u class="deep" style="flex:%d"></u>' % c['deep'] if c['deep'] else '', len(s['steps']), tb))
H.append('</nav><p class="legend"><span class="k req"></span>Required <span class="k off"></span>Offered, can skip <span class="k deep"></span>Deeper branch</p>')
H.append('<div class="tabs" role="tablist"><button data-t="flow" aria-pressed="true">The flow</button><button data-t="q" aria-pressed="false">Questions, answered (%d)</button><button data-t="build" aria-pressed="false">Build list (%d)</button>%s<button data-t="more" aria-pressed="false">Rules and variants</button></div>' % (len(questions), len(build), '<button data-t="inv" aria-pressed="false">Outside connections (%d)</button>' % len(inv) if inv else ''))
H.append('<section data-p="flow"><div class="filters"><button data-f="all" aria-pressed="true">All steps</button><button data-f="req" aria-pressed="false">Required only</button><button data-f="person" aria-pressed="false">Every person</button><button data-f="box" aria-pressed="false">First owner only</button><button data-f="tb" aria-pressed="false">Needs building</button></div>')
for s in stages:
    H.append('<section class="stage" id="%s"><h2><span>%s</span> %s</h2>%s' % (e(s['id']), e(s['id']), e(s['title'].split(':', 1)[-1].strip()), '<p class="pur">%s</p>' % e(s.get('purpose')) if s.get('purpose') else ''))
    for st in s['steps']:
        k = kind(st['kind']); w = wk(who.get(st['id'])); tb = (st.get('to_build') or '').strip()
        H.append('<details class="step" data-k="%s" data-w="%s" data-tb="%s"><summary><code>%s</code><b>%s</b><span class="pill %s">%s</span>%s%s</summary>' % (k, w, '1' if tb else '0', e(st['id']), e(st['title']), k, KN[k], '<span class="pill w">%s</span>' % WN[w] if w else '', '<span class="pill tb">build</span>' if tb else ''))
        H.append('<div class="body"><p>%s</p>' % e(st['person_sees']))
        if st.get('choices'): H.append('<p class="lab">Choices</p><ul>%s</ul>' % ''.join('<li>%s</li>' % e(c) for c in st['choices']))
        for lab, key in (('What it teaches', 'teaches'), ('Go deeper', 'deeper_branch'), ('Changed by your additions', 'changed'), ('Change it later at', 'changeable_later_at'), ('Uses what exists', 'uses_existing'), ('To build', 'to_build')):
            if (st.get(key) or '').strip(): H.append('<p class="lab">%s</p><p class="%s">%s</p>' % (lab, 'tech' if key in ('uses_existing',) else '', e(st[key])))
        H.append('</div></details>')
    H.append('</section>')
H.append('</section>')
ANS = json.load(open(D + '/answers.json', encoding='utf8')) if os.path.exists(D + '/answers.json') else None
if ANS:
    H.append('<section data-p="q" hidden><p class="note">The owner answered all of these on 2026-12-14. The rubric holds his words.</p>')
    for i, q in enumerate(ANS): H.append('<div class="q"><h3>%d. %s</h3><p class="rec">Answer</p><p>%s</p></div>' % (i + 1, e(q['q']), e(q['a'])))
    H.append('</section>')
else:
    H.append('<section data-p="q" hidden><p class="note">Pick an option, add a note if you want, then press Copy answers and paste the block to the desk. The same questions are in the rubric.</p>')
    for i, q in enumerate(questions):
        H.append('<div class="q" data-q="%d"><h3>%d. %s</h3><p>%s</p>' % (i, i + 1, e(q['q']), e(q.get('detail'))))
        for j, o in enumerate(q['options']):
            H.append('<label><input type="radio" name="q%d" value="%s"> <b>%s</b> %s</label>' % (i, chr(65 + j), chr(65 + j), e(o)))
        if q.get('rec'): H.append('<p class="rec">Desk recommendation: %s</p>' % e(q['rec']))
        H.append('<textarea rows="2" placeholder="Note" aria-label="Note for question %d"></textarea></div>' % (i + 1))
    H.append('<button id="copy" class="act">Copy answers</button> <span id="copied" role="status"></span></section>')
H.append('<section data-p="build" hidden><div class="tw"><table><thead><tr><th>#</th><th>Item</th><th>Size</th><th>Why</th></tr></thead><tbody>')
for b in sorted(build, key=lambda b: b.get('order', 99)):
    H.append('<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>' % (e(b.get('order')), e(b['item']), e(b['size']), e(b['why'])))
H.append('</tbody></table></div></section>')
if inv:
    H.append('<section data-p="inv" hidden><div class="tw"><table><thead><tr><th>Group</th><th>Service</th><th>What it gives</th><th>You bring</th><th>Owner</th><th>State</th><th>In first run</th></tr></thead><tbody>')
    for r in sorted(inv, key=lambda r: (r.get('group') or '', r.get('name') or '')):
        H.append('<tr>' + ''.join('<td>%s</td>' % e(r.get(k)) for k in ('group', 'name', 'what_it_gives', 'person_brings', 'owner_kinds', 'state', 'in_first_run')) + '</tr>')
    H.append('</tbody></table></div></section>')
H.append('<section data-p="more" hidden><h2>Rules the flow keeps</h2><ul>%s</ul><h2>How the flow differs</h2><ul>%s</ul><h2>Left out of setup, and where to find it</h2><ul>%s</ul><h2>Test on a blank Linux machine</h2><ol>%s</ol></section>' % (''.join('<li>%s</li>' % e(p) for p in F['principles']), ''.join('<li><b>%s.</b> %s</li>' % (e(v.get('who')), e(v.get('difference'))) for v in F.get('variants', [])), ''.join('<li>%s</li>' % e(p) for p in F.get('not_in_setup', [])), ''.join('<li>%s</li>' % e(p) for p in F['vm_test_plan'])))

CSS = '''
:root{--bg:#f6f7f4;--card:#fff;--ink:#1b2420;--mut:#5d6b64;--line:#d9dfd9;--req:#b4472b;--off:#2d6f8e;--deep:#7a6aa8;--tb:#8a6a12;--acc:#1f6b4f}
@media (prefers-color-scheme:dark){:root:not([data-theme="light"]){--bg:#141917;--card:#1d2421;--ink:#e6ece8;--mut:#9aa8a1;--line:#313b36;--req:#e0876c;--off:#73b6d6;--deep:#b3a5dd;--tb:#d8b453;--acc:#6fc7a3}}
:root[data-theme="dark"]{--bg:#141917;--card:#1d2421;--ink:#e6ece8;--mut:#9aa8a1;--line:#313b36;--req:#e0876c;--off:#73b6d6;--deep:#b3a5dd;--tb:#d8b453;--acc:#6fc7a3}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 "Source Sans 3",system-ui,sans-serif}
main{max-width:1080px;margin:0 auto;padding:28px 18px 80px}h1{font:600 34px/1.15 "Fraunces",Georgia,serif;margin:4px 0 8px;text-wrap:balance}
.eye{font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:var(--mut);margin:0}.lede{max-width:68ch;color:var(--mut);margin:0 0 18px}
.strip{display:flex;gap:8px;overflow-x:auto;padding:4px 0 10px}.node{flex:1 0 128px;background:var(--card);border:1px solid var(--line);border-radius:10px;padding:10px;text-decoration:none;color:var(--ink);display:flex;flex-direction:column;gap:4px;position:relative}
.node b{font:600 13px ui-monospace,monospace;color:var(--acc)}.node span{font-weight:600;font-size:14px;line-height:1.25;min-height:53px}.node small{color:var(--mut);font-size:12px}
.bar{display:flex;height:8px;border-radius:4px;overflow:hidden;background:var(--line)}.bar u{display:block}.req{background:var(--req)}.off{background:var(--off)}.deep{background:var(--deep)}
.legend{font-size:13px;color:var(--mut);margin:0 0 18px}.k{display:inline-block;width:10px;height:10px;border-radius:2px;margin:0 4px 0 10px}
.tabs,.filters{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 14px}button{font:inherit;color:var(--ink);background:var(--card);border:1px solid var(--line);border-radius:999px;padding:6px 14px;cursor:pointer}
button[aria-pressed="true"]{background:var(--acc);border-color:var(--acc);color:var(--bg)}button:focus-visible,summary:focus-visible,a:focus-visible{outline:2px solid var(--acc);outline-offset:2px}
.filters button{font-size:13px;padding:4px 11px}.stage{margin:26px 0}.stage h2,section>h2{font:600 22px "Fraunces",Georgia,serif;margin:0 0 4px}.stage h2 span{font:600 14px ui-monospace,monospace;color:var(--acc);margin-right:6px}
.pur{color:var(--mut);max-width:72ch;margin:0 0 10px}.step{background:var(--card);border:1px solid var(--line);border-radius:10px;margin:6px 0}
summary{display:flex;flex-wrap:wrap;gap:8px;align-items:center;padding:10px 12px;cursor:pointer;list-style:none}summary::-webkit-details-marker{display:none}summary code{font-size:12px;color:var(--mut)}summary b{flex:1 1 220px}
.pill{font-size:12px;border:1px solid currentColor;border-radius:999px;padding:1px 9px;background:none}.pill.req{color:var(--req)}.pill.off{color:var(--off)}.pill.deep{color:var(--deep)}.pill.w{color:var(--mut)}.pill.tb{color:var(--tb)}
.body{padding:0 14px 12px;border-top:1px solid var(--line);max-width:78ch}.lab{font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:var(--mut);margin:12px 0 2px}.body p{margin:8px 0}.tech{font-size:13px;color:var(--mut);overflow-wrap:anywhere}
.q{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:14px;margin:10px 0}.q h3{margin:0 0 6px;font-size:17px}.q label{display:block;padding:6px 0}.rec{color:var(--acc);font-size:14px}
textarea{width:100%;font:inherit;color:var(--ink);background:var(--bg);border:1px solid var(--line);border-radius:8px;padding:8px}.act{background:var(--acc);color:var(--bg);border-color:var(--acc)}.note{color:var(--mut)}
.tw{overflow-x:auto}table{border-collapse:collapse;width:100%;font-size:14px;background:var(--card)}th,td{text-align:left;vertical-align:top;padding:8px 10px;border-bottom:1px solid var(--line)}th{font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:var(--mut)}
section[data-p="more"] li{margin:6px 0;max-width:80ch}
'''
JS = '''
var Q=%s;
document.querySelectorAll('.tabs button').forEach(function(b){b.onclick=function(){document.querySelectorAll('.tabs button').forEach(function(x){x.setAttribute('aria-pressed',x===b)});document.querySelectorAll('section[data-p]').forEach(function(s){s.hidden=s.dataset.p!==b.dataset.t})}});
document.querySelectorAll('.filters button').forEach(function(b){b.onclick=function(){document.querySelectorAll('.filters button').forEach(function(x){x.setAttribute('aria-pressed',x===b)});var f=b.dataset.f;document.querySelectorAll('.step').forEach(function(s){s.hidden=!(f==='all'||(f==='tb'?s.dataset.tb==='1':(f==='req'?s.dataset.k==='req':s.dataset.w===f)))});document.querySelectorAll('.stage').forEach(function(s){s.hidden=!s.querySelector('.step:not([hidden])')})}});
document.querySelectorAll('.node').forEach(function(a){a.onclick=function(){document.querySelector('.tabs button[data-t=flow]').click()}});
var c=document.getElementById('copy');if(c)c.onclick=function(){var o=['SETUP FLOW ANSWERS'];document.querySelectorAll('.q').forEach(function(d){var i=+d.dataset.q,r=d.querySelector('input:checked'),n=d.querySelector('textarea').value.trim();if(r||n)o.push((i+1)+'. '+Q[i]+'\\n   answer: '+(r?r.value:'-')+(n?'\\n   note: '+n:''))});var t=o.join('\\n');(navigator.clipboard?navigator.clipboard.writeText(t):Promise.reject()).then(function(){document.getElementById('copied').textContent='Copied.'},function(){var a=document.createElement('textarea');a.value=t;document.body.appendChild(a);a.select();document.execCommand('copy');a.remove();document.getElementById('copied').textContent='Copied.'})};
''' % json.dumps([q['q'] for q in questions], ensure_ascii=False)
page = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Fresh Node Setup Flow</title><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,600&family=Source+Sans+3:wght@400;600&display=swap"><style>%s</style></head><body><main>%s</main><script>%s</script></body></html>' % (CSS, ''.join(H), JS)
open(D + '/index.html', 'w', encoding='utf8', newline='\n').write(page)
print(len(page), len(stages), sum(len(s['steps']) for s in stages), len(build), len(questions), len(inv))
