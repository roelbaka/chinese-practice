"""Write sitemap.xml: the public pages and every lesson, with the date each last changed in git.
Run from the repo root after adding lessons or class notes:  python3 server/make_sitemap.py"""
import glob
import os
import subprocess
from xml.sax.saxutils import escape

SITE = 'https://xuexi.nl'
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CLASSES = ['beginners', 'improvers', 'hsk1', 'hsk2', 'hsk3', 'hsk4', 'proverbs']


def changed(*paths):
    out = subprocess.run(['git', 'log', '-1', '--format=%cs', '--', *paths], cwd=ROOT, capture_output=True, text=True).stdout.strip()
    return out or None


urls = [  # (path, files it is built from, priority)
    ('/', ['index.html'], '1.0'),
    ('/journal/', ['journal/index.html', *glob.glob('*/data/*.json', root_dir=ROOT)], '0.9'),
    ('/daily/', ['daily/index.html'], '0.7'),
    ('/homework/', ['homework/index.html'], '0.6'),
    ('/games/', ['games/index.html'], '0.7'),
    ('/vocabulary/', ['vocabulary/index.html'], '0.7'),
    ('/race/', ['race/index.html'], '0.6'),
    ('/radicals/', ['radicals/index.html'], '0.6'),
]
for c in CLASSES:
    urls.append((f'/{c}/', [f'{c}/index.html'], '0.8'))
    for f in sorted(glob.glob(f'{c}/data/*.json', root_dir=ROOT)):
        lesson = os.path.basename(f)[:-5]
        urls.append((f'/{c}/lesson.html?id={lesson}', [f], '0.7'))

lines = ['<?xml version="1.0" encoding="UTF-8"?>', '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">']
for path, files, prio in urls:
    lastmod = changed(*files)
    lines.append(f'  <url><loc>{escape(SITE + path)}</loc>' + (f'<lastmod>{lastmod}</lastmod>' if lastmod else '') + f'<priority>{prio}</priority></url>')
lines.append('</urlset>')
open(os.path.join(ROOT, 'sitemap.xml'), 'w').write('\n'.join(lines) + '\n')
print(len(urls), 'urls')
