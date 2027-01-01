"""Writes sitemap.xml: the main pages in every language and one entry per Country Guide.
Run from the repository root after adding a guide or a language: python3 tools/build_sitemap.py"""
import os, re
SITE = 'https://www.lordwaverley.com/'
PAGES = ['index.html', 'country-insights.html', 'articles-speeches.html', 'privacy.html']
# Pages that exist in English only. Move one to PAGES (here and in i18n_common.py) once it is translated.
ENGLISH_ONLY = ['export-credit-investment-cover.html']
root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
langs = sorted(f[:-5] for f in os.listdir(os.path.join(root, 'i18n')) if f.endswith('.json') and os.path.isdir(os.path.join(root, f[:-5])))
urls = []
for code in [''] + langs:
    for page in PAGES:
        prefix = code + '/' if code else ''
        assert os.path.exists(os.path.join(root, prefix + page)), prefix + page
        urls.append(SITE + prefix + ('' if page == 'index.html' else page))
for page in ENGLISH_ONLY:
    assert os.path.exists(os.path.join(root, page)), page
    urls.append(SITE + page)
viewer = open(os.path.join(root, 'assets', 'guide-viewer.js'), encoding='utf-8').read()
slugs = re.findall(r'^\s*"([a-z0-9-]+)": \[', viewer, re.M)
for slug in slugs:
    assert os.path.exists(os.path.join(root, 'assets/guides/html', slug + '.html')), slug
    urls.append(SITE + 'guide.html?country=' + slug)
assert len(urls) == len(set(urls)) and len(slugs) > 200
with open(os.path.join(root, 'sitemap.xml'), 'w', encoding='utf-8') as out:
    out.write('<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n')
    out.writelines('<url><loc>%s</loc></url>\n' % u for u in urls)
    out.write('</urlset>\n')
print(len(langs), 'languages,', len(slugs), 'guides,', len(urls), 'addresses')
