"""Apply the shared Home sections to a branded ai-next/chrome snapshot."""
import re
from pathlib import Path
import sys

source = (Path(__file__).resolve().parents[1]/'ai-girl-malaysia.com/Home.html').read_text('utf8')

def between(start,end):
    i = source.index(start)
    return source[i:source.index(end,i)]

def build(html,brand):
    def insert(marker,block):
        nonlocal html
        if html.count(marker)!=1:
            raise ValueError(marker)
        html=html.replace(marker,block+'\n'+marker)
    css=between('<style>\n#app.home','</style>')+'</style>'
    css=css.replace('</style>', '@media(max-width:640px){.k-grid .k-card{min-width:0;overflow-wrap:anywhere}} </style>')
    insert('</head>',css.replace('padding:8px 14px 0}', 'padding:8px 14px 0!important}'))
    for key,before in [('experiences','shortsShelf'),('liveRooms','privateShelf')]:
        block=between('<section class="c-shelf" id="'+key+'"','</section>')+'</section>'
        insert('<section class="c-shelf" id="'+before+'"',block.replace('>Sugus</em>', '>'+brand+'</em>'))
    insert('function loadJson(url) {',between('function fillStrip(', 'function loadJson(url) {'))
    insert('// 轮播独立加载','renderExperiences(store.girls.chars)')
    insert('</head>', '<link rel="stylesheet" href="/ai/assets/site-nav.css?v=1213s2"><script defer src="/ai/js/site-nav.js?v=1213s2"></script>')
    insert('</head>',between('<link rel="stylesheet" href="/ai/assets/home-footer.css', '</head>'))
    html,n=re.subn(r"(SVG\.chat \+ '</a>') \+\n[^\n]+SVG\.shorts[^\n]+\n[^\n]+SVG\.priv[^\n]+",r"\1;",html)
    if n!=1: raise ValueError('unexpected card actions')
    html=html.replace('.c-topbar{top:56px}', '.c-topbar{top:0}').replace(
        '.c-appdl{display:flex;position:fixed;left:0;right:0;top:0;z-index:45;',
        '.c-appdl{display:flex;position:absolute;left:0;right:0;top:64px;z-index:30;')
    return re.sub(r'(/js/main\.js\?v=)[\w-]+', r'\g<1>20261213tabs1',html)

if __name__=='__main__':
    for name,brand in dict(kiss='Kisss',heygirl='Heygirl',sugus='Sugus',kelymi='Loveya').items():
        folder=Path(sys.argv[1])/name
        html=build((folder/'decBase.html').read_text('utf8'),brand)
        (folder/'decHome.html').write_bytes(html.encode())

