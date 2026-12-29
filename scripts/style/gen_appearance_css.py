# Lane A0: writes resources/css/cga/appearance.css from the tables below.
#   python3 scripts/style/gen_appearance_css.py
# The values come from the approved designs (public/design/first-start/index.html).
import sys
from pathlib import Path
out_path = sys.argv[1] if len(sys.argv) > 1 else str(Path(__file__).resolve().parents[2] / 'resources/css/cga/appearance.css')
SCHEMES = {
 'blue-orange': ('Blue and orange: safe for red-green colour blindness (protan, deutan). Wong set.',
  {'--gov-primary':'#0072b2','--gov-primary-hover':'#0a82c6','--gov-gold':'#e69f00','--gov-gold-fg':'#f2b53a','--gov-focus':'#f2b53a','--gov-gold-line':'#c98a00','--gov-link':'#f2b53a',
   '--status-success':'#56b4e9','--status-success-fg':'#d6ecfa','--status-danger':'#ff8f4d','--status-danger-fg':'#ffe0cc','--status-warning':'#f0e442','--status-warning-fg':'#fbf6c4','--status-info':'#e3a6cc','--status-info-fg':'#f7e1ef',
   '--orb-a':'#f2b53a','--orb-b':'#0072b2','--orb-c':'#003c5e',
   '--aura-1':'color-mix(in oklch, #0072b2 34%, transparent)','--aura-2':'color-mix(in oklch, #e69f00 14%, transparent)'},
  {'--gov-primary':'#005f94','--gov-primary-hover':'#004b75','--gov-gold':'#9a5d00','--gov-gold-fg':'#844f00','--gov-focus':'#9a5d00','--gov-gold-line':'#b06d00','--gov-link':'#844f00',
   '--status-success':'#005f94','--status-success-fg':'#003f63','--status-danger':'#a8420a','--status-danger-fg':'#6e2a05','--status-warning':'#6e5c00','--status-warning-fg':'#4a3e00','--status-info':'#8a3d6b','--status-info-fg':'#5c2846',
   '--aura-1':'color-mix(in oklch, #56b4e9 26%, transparent)','--aura-2':'color-mix(in oklch, #e69f00 18%, transparent)'}),
 'magenta-teal': ('Magenta and teal: safe for blue-yellow colour blindness (tritan).',
  {'--gov-primary':'#9a3492','--gov-primary-hover':'#ad42a4','--gov-gold':'#4fd1b8','--gov-gold-fg':'#6fdcc6','--gov-focus':'#6fdcc6','--gov-gold-line':'#2aa38c','--gov-link':'#6fdcc6',
   '--status-success':'#4fd1b8','--status-success-fg':'#d4f5ee','--status-danger':'#ff7aa8','--status-danger-fg':'#ffdbe8','--status-warning':'#f6f6f6','--status-warning-fg':'#f6f6f6','--status-info':'#c9b3ff','--status-info-fg':'#ece4ff',
   '--orb-a':'#6fdcc6','--orb-b':'#9a3492','--orb-c':'#4a1546',
   '--aura-1':'color-mix(in oklch, #9a3492 34%, transparent)','--aura-2':'color-mix(in oklch, #1f8a7a 18%, transparent)'},
  {'--gov-primary':'#8a2d83','--gov-primary-hover':'#6f2369','--gov-gold':'#0f6e60','--gov-gold-fg':'#0c5e52','--gov-focus':'#0f6e60','--gov-gold-line':'#1f8a7a','--gov-link':'#0c5e52',
   '--status-success':'#0f6e60','--status-success-fg':'#0a4a40','--status-danger':'#a3185a','--status-danger-fg':'#6e0f3c','--status-warning':'#333333','--status-warning-fg':'#222222','--status-info':'#5b3fa6','--status-info-fg':'#3d2a70',
   '--aura-1':'color-mix(in oklch, #cc79a7 24%, transparent)','--aura-2':'color-mix(in oklch, #1f8a7a 16%, transparent)'}),
 'shades': ('Shades and shapes: for people who see little or no colour. A state is never shown by colour\n   alone in any scheme; in this one the shared state components also add a shape (appearance-shapes.css).',
  {'--gov-primary':'#e9e9ec','--gov-primary-hover':'#ffffff','--gov-primary-fg':'#111114','--gov-gold':'#ffffff','--gov-gold-fg':'#ffffff','--gov-focus':'#ffffff','--gov-gold-line':'#bdbdc4','--gov-link':'#ffffff',
   '--status-success':'#ffffff','--status-success-fg':'#ffffff','--status-danger':'#ffffff','--status-danger-fg':'#ffffff','--status-warning':'#ffffff','--status-warning-fg':'#ffffff','--status-info':'#ffffff','--status-info-fg':'#ffffff',
   '--orb-a':'#ffffff','--orb-b':'#8a8a94','--orb-c':'#2a2a30','--aura-1':'rgba(255, 255, 255, .06)','--aura-2':'rgba(255, 255, 255, .03)',
   '--adm-0':'#9a9aa3','--adm-1':'#8c8c95','--adm-2':'#7e7e87','--adm-3':'#707079','--adm-4':'#62626b','--adm-5':'#54545d'},
  {'--gov-primary':'#1c1c20','--gov-primary-hover':'#000000','--gov-primary-fg':'#ffffff','--gov-gold':'#000000','--gov-gold-fg':'#000000','--gov-focus':'#000000','--gov-gold-line':'#444444','--gov-link':'#000000',
   '--status-success':'#000000','--status-success-fg':'#000000','--status-danger':'#000000','--status-danger-fg':'#000000','--status-warning':'#000000','--status-warning-fg':'#000000','--status-info':'#000000','--status-info-fg':'#000000',
   '--orb-a':'#1c1c20','--orb-b':'#8a8a94','--orb-c':'#e9e9ec','--aura-1':'rgba(0, 0, 0, .04)','--aura-2':'rgba(0, 0, 0, .02)'}),
}
HIGH_DARK = {'--gov-bg':'#000000','--gov-surface':'#000000','--gov-surface-2':'#000000','--gov-border':'#d9d9de','--gov-border-strong':'#ffffff',
  '--gov-fg':'#ffffff','--gov-fg-muted':'#ffffff','--gov-fg-subtle':'#e6e6ea','--gov-fg-strong':'#ffffff','--aura-1':'transparent','--aura-2':'transparent','--ring-focus-strength':'100%'}
HIGH_LIGHT = {'--gov-bg':'#ffffff','--gov-surface':'#ffffff','--gov-surface-2':'#ffffff','--gov-border':'#2a2a2a','--gov-border-strong':'#000000',
  '--gov-fg':'#000000','--gov-fg-muted':'#111111','--gov-fg-subtle':'#222222','--gov-fg-strong':'#000000','--aura-1':'transparent','--aura-2':'transparent','--ring-focus-strength':'100%'}

def block(sel, d, ind='  '):
    # The mockup's orb and aura tokens have no use in the product.
    d = {k: v for k, v in d.items() if not k.startswith(('--orb', '--aura'))}
    w = max(len(k) for k in d) + 1
    body = '\n'.join(f'{ind}  {(k+":").ljust(w)} {v};' for k, v in d.items())
    return f'{ind}{sel} {{\n{body}\n{ind}}}'

def light_pair(attr, d):
    # Light keys must cover every dark key, so no dark value leaks into the light page.
    return ("@media (prefers-color-scheme: light) {\n" + block(f":root:not([data-theme='dark']){attr}", d) + "\n}\n" + block(f":root[data-theme='light']{attr}", d, '') + "\n")

for name, (_, dark, light) in SCHEMES.items():
    missing = [k for k in dark if k not in light and not k.startswith(('--orb', '--adm'))]
    assert not missing, (name, missing)
assert set(HIGH_DARK) == set(HIGH_LIGHT)

parts = ["""/* ============================================================================
   cga/appearance.css - lane A0: contrast, colour schemes, text size, screen class.
   ----------------------------------------------------------------------------
   Token values only. No component rule belongs here (the shapes of states and
   the focus ring rules are in cga/appearance-shapes.css).
   The root attributes are written by the server (resources/views/app.blade.php)
   and kept by resources/js/composables/useAppearance.js:
     data-theme     light | dark      (absent: follow the device; theme-light.css)
     data-contrast  normal | high
     data-scheme    standard | blue-orange | magenta-teal | shades
     data-text      normal | large | largest
     data-screen    touch | monitor | tv   (lib/deviceMode.js, beside data-device)
   Values come from the approved designs public/design/first-start/index.html
   and public/design/frame/index.html. Each light block is written twice, like
   theme-light.css: once for follow the device, once for a chosen light theme.
   The light blocks set every token the dark block sets.
   Written by scripts/style/gen_appearance_css.py: change the tables there, then run it.
   ============================================================================ */

/* 1. Text size. One multiplier on the root text size; every rem size follows.
      device-modes.css multiplies it with the screen scale (--ui-scale). */
:root { --text-scale: 1; }
:root[data-text='large'] { --text-scale: 1.15; }
:root[data-text='largest'] { --text-scale: 1.3; }
html { font-size: calc(100% * var(--text-scale)); }

/* 2. The focus ring. One width per screen class; read by --ring-focus, which the
      shared :focus-visible rule draws (components.css). A TV ring is seen from
      three metres. */
:root {
  --focus-ring-width: 3px;
  --focus-ring-offset: 2px;
  --ring-focus: 0 0 0 var(--focus-ring-width) color-mix(in oklch, var(--gov-focus) var(--ring-focus-strength), transparent);
}
:root[data-screen='touch'] { --focus-ring-width: 3px; --focus-ring-offset: 2px; }
:root[data-screen='monitor'] { --focus-ring-width: 3px; --focus-ring-offset: 2px; }
:root[data-screen='tv'] { --focus-ring-width: 5px; --focus-ring-offset: 5px; }
"""]
n = 3
for name, (title, dark, light) in SCHEMES.items():
    parts.append(f"/* {n}. {title} */\n" + block(f":root[data-scheme='{name}']", dark, '') + "\n" + light_pair(f"[data-scheme='{name}']", light))
    n += 1
parts.append(f"/* {n}. High contrast: plain ground, full-strength text, strong edges, a full-strength focus ring.\n   It applies over any scheme. */\n" + block(":root[data-contrast='high']", HIGH_DARK, '') + "\n" + light_pair("[data-contrast='high']", HIGH_LIGHT))
n += 1
parts.append(f"/* {n}. The mouse pointer is hidden while a person uses a remote (lib/pointerHide.js sets the attribute). */\n"
             ":root[data-pointer='hidden'], :root[data-pointer='hidden'] * { cursor: none !important; }\n")
open(out_path, 'w', encoding='utf-8', newline='\n').write('\n'.join(parts))
