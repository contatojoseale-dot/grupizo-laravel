"""Render a Grupizo report to PDF with WeasyPrint (>= 70).

Usage: render-report-pdf.py OUTPUT.pdf < report.html

The HTML comes from ReportRenderer::renderStandalone on stdin. Only files under
public/assets can be loaded; any other URL (network, file system) is refused, so
report content can never make this process fetch remote or private resources.
"""
import sys
from pathlib import Path
from urllib.parse import urlsplit

from weasyprint import HTML
from weasyprint.urls import URLFetcher, URLFetcherResponse

BASE_URL = 'https://grupizo.invalid/'
ASSETS = (Path(__file__).resolve().parent.parent / 'public' / 'assets').resolve()
MIME = {'.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg',
        '.webp': 'image/webp', '.woff': 'font/woff', '.woff2': 'font/woff2', '.ttf': 'font/ttf'}


class LocalAssetsFetcher(URLFetcher):
    def __init__(self):
        super().__init__(allowed_protocols={'data', 'https'}, allow_redirects=False)

    def fetch(self, url, headers=None):
        parts = urlsplit(url)
        if parts.scheme == 'data':
            return super().fetch(url, headers)
        if parts.scheme != 'https' or parts.netloc != 'grupizo.invalid' or not parts.path.startswith('/assets/'):
            raise ValueError('Recurso externo bloqueado no PDF.')
        path = (ASSETS / parts.path[len('/assets/'):]).resolve()
        if ASSETS not in path.parents or not path.is_file():
            raise ValueError('Recurso local inválido no PDF.')
        content_type = MIME.get(path.suffix.lower(), 'application/octet-stream')
        return URLFetcherResponse(url, path.read_bytes(), {'Content-Type': content_type})


def main():
    if len(sys.argv) != 2 or not sys.argv[1].endswith('.pdf'):
        raise SystemExit('Uso: render-report-pdf.py OUTPUT.pdf < relatorio.html')
    html = sys.stdin.buffer.read(20_000_000).decode('utf-8')
    HTML(string=html, base_url=BASE_URL, url_fetcher=LocalAssetsFetcher()).write_pdf(sys.argv[1])
    sys.stdout.write('{"ok":true}')


if __name__ == '__main__':
    main()
