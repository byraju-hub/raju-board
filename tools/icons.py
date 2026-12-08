# {{i:name}} 를 <svg class="i"><use href="#i-name"/></svg> 로 바꾸고, 쓰인 아이콘만 모아 sprite 를 넣는다 (여러 번 돌려도 같음)
# 쓰는 법: (admin 에서 npm install 한 뒤)  python tools/icons.py docs/index.html docs/manual.html
import re, sys, os
LUC = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'admin', 'node_modules', 'lucide-static', 'icons')
for path in sys.argv[1:]:
    s = open(path, encoding='utf-8').read()
    s = re.sub(r'\{\{i:([a-z0-9-]+)\}\}', r'<svg class="i" aria-hidden="true"><use href="#i-\1"/></svg>', s)
    names = sorted(set(re.findall(r'href="#i-([a-z0-9-]+)"', s)))
    syms = []
    for n in names:
        f = os.path.join(LUC, n + '.svg')
        if not os.path.exists(f):
            sys.exit(f'missing icon: {n}')
        body = open(f, encoding='utf-8').read()
        inner = re.search(r'<svg[^>]*>(.*)</svg>', body, re.S).group(1)
        inner = re.sub(r'\s+', ' ', inner).strip()
        syms.append(f'<symbol id="i-{n}" viewBox="0 0 24 24">{inner}</symbol>')
    sprite = '<!-- icons:start --><svg width="0" height="0" style="position:absolute" aria-hidden="true">' + ''.join(syms) + '</svg><!-- icons:end -->'
    s = re.sub(r'<!-- icons:start -->.*?<!-- icons:end -->', lambda m: sprite, s, flags=re.S)
    open(path, 'w', encoding='utf-8', newline='\n').write(s)
    print(path, len(names), 'icons')
