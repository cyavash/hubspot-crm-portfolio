"""Render this homepage's HubL subset with public defaults for GitHub Pages."""
import html
import json
import re
from pathlib import Path

root = Path(__file__).resolve().parent
prefix = "themes/functionly/"
page = (root / "templates/home.html").read_text()
page = re.sub(r"<!--.*?-->", "", page, flags=re.S).strip()
page = page.replace("{{ standard_header_includes }}", '<meta name="robots" content="noindex,follow">')
page = page.replace("{{ standard_footer_includes }}", "")

def render(match):
    folder = root / "modules" / (match[1] + ".module")
    fields = {f["name"]: f["default"] for f in json.loads((folder / "fields.json").read_text())}
    body = (folder / "module.html").read_text()
    body = re.sub(r"{{ module\.(\w+)\|escape(?:_url)? }}",
                  lambda m: html.escape(fields[m[1]], quote=True), body)
    return body

page = re.sub(r'{% module "\w+" path="../modules/([\w-]+)" %}', render, page)
page = re.sub(r"{{ get_asset_url\('(?:\.\./)+(.*?)'\) }}", lambda m: prefix + m[1], page)
page = page.replace('href="https://www.functionly.com/orginometry"', 'href="functionly-blog.html"')
if "{{" in page or "{%" in page:
    raise ValueError("Unhandled HubL expression")
(root.parents[1] / "functionly.html").write_text(page)
