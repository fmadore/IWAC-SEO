#!/usr/bin/env python3
"""Check rendered public HTML and the sitemaps independently of Google's last crawl."""
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import re
import sys
from urllib.request import Request, urlopen
import xml.etree.ElementTree as ElementTree

# Each IWAC site and its language. A record keeps its id (and its IWAC
# identifier, which is what item and item-set URLs carry) on both sites, so a
# sentinel's language versions follow from its URL alone. The two IWAC sites
# are served without Omeka's /s/ prefix; any other site keeps it.
USER_AGENT = {"User-Agent": "IWAC-SEO-check/1.2"}
SITEMAP_LIMIT = 50 * 1024 * 1024  # the protocol's own limit per file
SITEMAP_NS = "{http://www.sitemaps.org/schemas/sitemap/0.9}"
# The least share of the public items the sitemaps may list: they are cached for
# a day, and an item outside the site is in the API but not in its sitemap.
ITEM_COVERAGE = 0.95
SITE_LANGUAGES = {"afrique_ouest": "fr", "westafrica": "en"}
RECORD_PATH = re.compile(
    r"^(https?://[^/]+/(?:s/)?)([^/]+)(/(?:item|item-set|media)/(?:\d+|iwac-[a-z]+-\d{7}))$"
)


class Head(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.inside = False
        self.script = None
        self.meta, self.links, self.jsonld = [], [], []

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "head":
            self.inside = True
        if not self.inside:
            return
        if tag == "meta":
            self.meta.append(attrs)
        if tag == "link":
            self.links.append(attrs)
        if tag == "script" and attrs.get("type") == "application/ld+json":
            self.script = ""

    def handle_endtag(self, tag):
        if tag == "script" and self.script is not None:
            self.jsonld.append(self.script)
            self.script = None
        if tag == "head":
            self.inside = False

    def handle_data(self, data):
        if self.script is not None:
            self.script += data


def expected_alternates(entry):
    """The language versions a sentinel must link: its manifest `alternates`,
    else, for a record URL on one of the IWAC sites, the same record on each."""
    if "alternates" in entry:
        return entry["alternates"]
    match = RECORD_PATH.match(entry["url"])
    if not match or match.group(2) not in SITE_LANGUAGES:
        return {}
    return {language: match.group(1) + slug + match.group(3) for slug, language in SITE_LANGUAGES.items()}


def validate(html, expected):
    head = Head()
    head.feed(html)
    errors = []
    canonical = [row.get("href") for row in head.links if row.get("rel") == "canonical"]
    if canonical != [expected.get("canonical", expected["url"])]:
        errors.append("missing, duplicate or unexpected canonical")
    descriptions = [row.get("content", "").strip() for row in head.meta if row.get("name") == "description"]
    if len(descriptions) != 1 or not descriptions[0]:
        errors.append("missing or duplicate meta description")
    robots = ",".join(row.get("content", "") for row in head.meta if row.get("name", "").lower() == "robots")
    if expected.get("indexable", True) and "noindex" in robots.lower():
        errors.append("unexpected noindex")
    if not head.jsonld:
        errors.append("missing JSON-LD")
    # Asserted, not only cross-checked: the reciprocity pass below only sees
    # the links a page has, so a page that lost every hreflang passed it.
    alternates = {}
    for row in head.links:
        if row.get("hreflang") and "alternate" in (row.get("rel") or "").lower().split():
            alternates.setdefault(row["hreflang"].lower(), []).append(row.get("href"))
    for language, url in expected_alternates(expected).items():
        if alternates.get(language.lower()) != [url]:
            errors.append("missing, duplicate or unexpected hreflang " + language + " (expected " + url + ")")
    for raw in head.jsonld:
        try:
            document = json.loads(raw)
            if not isinstance(document, (dict, list)):
                errors.append("JSON-LD must be an object or array")
        except ValueError:
            errors.append("invalid JSON-LD")
    return head, errors


def locations(xml):
    """Every <loc> of a sitemap index or a urlset, in document order. An
    <image:loc> is in another namespace, so it is not one of them."""
    return [(loc.text or "").strip() for loc in ElementTree.fromstring(xml).iter(SITEMAP_NS + "loc")]


def audit_sitemaps(children, total_items):
    """What is wrong with the child sitemaps, as {url: [errors]}. The files are
    judged together: seven copies of one valid file are seven valid files."""
    problems = {url: [] for url in children}
    owner = {}
    for url, listed in children.items():
        if not listed:
            problems[url].append("empty sitemap")
        repeated = {}
        for loc in listed:
            if loc in owner:
                repeated[owner[loc]] = repeated.get(owner[loc], 0) + 1
            else:
                owner[loc] = url
        for other, count in repeated.items():
            problems[url].append(str(count) + " URLs already listed in " + other)
    items = sum(1 for loc in owner if "/item/" in loc)
    index = []
    if total_items and items < total_items * ITEM_COVERAGE:
        index.append("sitemaps list " + str(items) + " distinct items of " + str(total_items) + " public ones")
    for slug in SITE_LANGUAGES:
        if not any("/" + slug + "/page/" in loc for loc in owner):
            index.append("no static page of " + slug + " is in a sitemap")
    return problems, index


def fetch(url, limit=SITEMAP_LIMIT):
    with urlopen(Request(url, headers=USER_AGENT), timeout=60) as response:
        body = response.read(limit + 1)
        if len(body) > limit:
            raise ValueError("response exceeds " + str(limit) + " bytes")
        return body, response.headers


def check_sitemaps(origin):
    """The sitemap index and every file it names, as result rows."""
    index_url = origin + "/sitemap.xml"
    try:
        children, failed = {}, []
        for url in locations(fetch(index_url)[0]):
            try:
                children[url] = locations(fetch(url)[0])
            except (OSError, ValueError, ElementTree.ParseError) as error:
                failed.append({"url": url, "errors": [str(error)]})
        total = int(fetch(origin + "/api/items?per_page=1")[1].get("Omeka-S-Total-Results") or 0)
        problems, index = audit_sitemaps(children, total)
        # With a file missing the totals prove nothing beyond that file.
        rows = [{"url": index_url, "errors": [] if failed else index}]
        return rows + failed + [{"url": url, "errors": errors} for url, errors in problems.items()]
    except (OSError, ValueError, ElementTree.ParseError) as error:
        return [{"url": index_url, "errors": [str(error)]}]


def main():
    manifest = json.loads(Path("config/search-console-urls.json").read_text(encoding="utf-8"))
    results, heads = [], {}
    for entry in manifest:
        try:
            request = Request(entry["url"], headers=USER_AGENT)
            with urlopen(request, timeout=30) as response:
                body = response.read(8 * 1024 * 1024 + 1)
                if len(body) > 8 * 1024 * 1024:
                    raise ValueError("HTML exceeds checker's 8 MiB limit")
                head, errors = validate(body.decode("utf-8"), entry)
                if response.url != entry["url"]:
                    errors.append("sentinel redirects")
                if entry.get("indexable", True) and "noindex" in response.headers.get("X-Robots-Tag", "").lower():
                    errors.append("unexpected X-Robots-Tag noindex")
                heads[entry["url"]] = head
        except (OSError, ValueError) as error:
            errors = [str(error)]
        results.append({"url": entry["url"], "errors": errors})
    for result in results:
        for link in heads.get(result["url"], Head()).links:
            target = link.get("href")
            if link.get("hreflang") and target in heads:
                reciprocal = any(row.get("href") == result["url"] and row.get("hreflang") for row in heads[target].links)
                if not reciprocal:
                    result["errors"].append("non-reciprocal hreflang: " + target)
    results += check_sitemaps("/".join(manifest[0]["url"].split("/", 3)[:3]))
    output = Path("live-seo-results")
    output.mkdir(exist_ok=True)
    (output / "checks.json").write_text(json.dumps(results, indent=2), encoding="utf-8")
    lines = ["# Live SEO checks", "", "Public HTML and sitemaps only; no claim about Google's indexing or video prominence.", ""]
    lines += ["- " + row["url"] + ": " + "; ".join(row["errors"]) for row in results if row["errors"]]
    if len(lines) == 4:
        lines.append("All sentinel and sitemap checks passed.")
    summary = "\n".join(lines) + "\n"
    print(summary)
    if os.environ.get("GITHUB_STEP_SUMMARY"):
        with open(os.environ["GITHUB_STEP_SUMMARY"], "a", encoding="utf-8") as handle:
            handle.write(summary)
    return int(any(row["errors"] for row in results))


if __name__ == "__main__":
    sys.exit(main())
