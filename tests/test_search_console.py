import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location("monitor", Path(__file__).parents[1] / ".github/scripts/search-console.py")
monitor = importlib.util.module_from_spec(spec)
spec.loader.exec_module(monitor)
live_spec = importlib.util.spec_from_file_location("live", Path(__file__).parents[1] / ".github/scripts/live-seo.py")
live = importlib.util.module_from_spec(live_spec)
live_spec.loader.exec_module(live)


class InspectionTest(unittest.TestCase):
    def test_live_html_signals(self):
        html = '<head><link rel="canonical" href="https://example.org/"><meta name="description" content="A page"><script type="application/ld+json">{"@type":"WebPage"}</script></head>'
        self.assertEqual([], live.validate(html, {"url": "https://example.org/"})[1])
        broken = html.replace('</head>', '<meta name="robots" content="noindex"></head>')
        self.assertIn("unexpected noindex", live.validate(broken, {"url": "https://example.org/"})[1])

    def test_live_html_requires_each_language_version(self):
        url = "https://islam.zmo.de/westafrica/item/iwac-article-0000001"
        fr = "https://islam.zmo.de/afrique_ouest/item/iwac-article-0000001"
        links = (
            '<link rel="alternate" hreflang="fr" href="' + fr + '">'
            '<link rel="alternate" hreflang="en" href="' + url + '">'
            '<link rel="alternate" hreflang="x-default" href="' + fr + '">'
        )
        page = '<head><link rel="canonical" href="' + url + '"><meta name="description" content="A page">' \
            '<script type="application/ld+json">{"@type":"NewsArticle"}</script>{links}</head>'
        self.assertEqual([], live.validate(page.replace("{links}", links), {"url": url})[1])

        bare = live.validate(page.replace("{links}", ""), {"url": url})[1]
        self.assertEqual(2, len([e for e in bare if "hreflang" in e]), "a page with no alternates fails, once per language")

        wrong = live.validate(page.replace("{links}", links.replace(fr, fr + "0", 1)), {"url": url})[1]
        self.assertEqual(["missing, duplicate or unexpected hreflang fr (expected " + fr + ")"], wrong)

    def test_expected_alternates_follow_the_record_url(self):
        self.assertEqual(
            {"fr": "https://islam.zmo.de/afrique_ouest/item-set/iwac-collection-0000012",
             "en": "https://islam.zmo.de/westafrica/item-set/iwac-collection-0000012"},
            live.expected_alternates({"url": "https://islam.zmo.de/westafrica/item-set/iwac-collection-0000012"}),
        )
        self.assertEqual(
            {"fr": "https://islam.zmo.de/afrique_ouest/media/7", "en": "https://islam.zmo.de/westafrica/media/7"},
            live.expected_alternates({"url": "https://islam.zmo.de/westafrica/media/7"}),
        )
        # The prefixed form, as a site served with /s/ still prints it.
        self.assertEqual(
            {"fr": "https://islam.zmo.de/s/afrique_ouest/item/7", "en": "https://islam.zmo.de/s/westafrica/item/7"},
            live.expected_alternates({"url": "https://islam.zmo.de/s/westafrica/item/7"}),
        )
        self.assertEqual({}, live.expected_alternates({"url": "https://example.org/"}))
        self.assertEqual({"fr": "https://x/fr"}, live.expected_alternates({"url": "https://x/en", "alternates": {"fr": "https://x/fr"}}))
        manifest = __import__("json").loads((Path(__file__).parents[1] / "config/search-console-urls.json").read_text(encoding="utf-8"))
        self.assertTrue(all(live.expected_alternates(entry) for entry in manifest), "every sentinel has language versions to assert")

    def test_sitemaps_are_judged_together(self):
        item = "https://islam.zmo.de/afrique_ouest/item/iwac-article-000000"
        fr, en = "https://islam.zmo.de/afrique_ouest/page/accueil", "https://islam.zmo.de/westafrica/page/home"
        good = {"p1": [fr], "p2": [en], "i1": [item + "1", item + "2"], "i2": [item + "3"]}
        problems, index = live.audit_sitemaps(good, 3)
        self.assertEqual(([], []), (sum(problems.values(), []), index))

        # What 1.9.1 served: each later file a copy of the first.
        copies = {"p1": [fr], "p2": [fr], "i1": [item + "1", item + "2"], "i2": [item + "1", item + "2"], "i3": []}
        problems, index = live.audit_sitemaps(copies, 30)
        self.assertEqual(["1 URLs already listed in p1"], problems["p2"])
        self.assertEqual(["2 URLs already listed in i1"], problems["i2"])
        self.assertEqual(["empty sitemap"], problems["i3"])
        self.assertEqual(["sitemaps list 2 distinct items of 30 public ones",
                          "no static page of westafrica is in a sitemap"], index)

    def test_sitemap_locations_leave_images_out(self):
        xml = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' \
            '<url><loc>https://x/a?b=1&amp;c=2</loc><image:image><image:loc>https://x/a.jpg</image:loc></image:image></url></urlset>'
        self.assertEqual(["https://x/a?b=1&c=2"], live.locations(xml))

    def test_live_html_ignores_fake_body_metadata(self):
        html = '<head></head><body><meta name="description" content="Fake"><script type="application/ld+json">{}</script></body>'
        self.assertIn("missing JSON-LD", live.validate(html, {"url": "https://example.org/"})[1])

    def test_two_observations_and_no_repeated_alert(self):
        rows = [{"url": "https://example.org/", "issues": ["blocked"]}]
        state, alerts, _ = monitor.transitions({}, rows)
        self.assertEqual([], alerts)
        state, alerts, _ = monitor.transitions(state, rows)
        self.assertEqual(["https://example.org/"], alerts)
        state, alerts, _ = monitor.transitions(state, rows)
        self.assertEqual([], alerts)
        retained, _, recovered = monitor.transitions(state, [])
        self.assertEqual(state, retained)
        self.assertEqual([], recovered)
        _, _, recovered = monitor.transitions(state, [{"url": "https://example.org/", "issues": []}])
        self.assertEqual(["https://example.org/"], recovered)

    def test_missing_is_not_healthy(self):
        self.assertEqual(["inspection unavailable"], monitor.findings({}, {"url": "https://example.org/"}))

    def test_expected_canonical(self):
        self.assertEqual([], monitor.findings({"indexStatusResult": {"verdict": "PASS",
            "googleCanonical": "https://example.org/"}}, {"url": "https://example.org/"}))

    def test_rich_result_errors(self):
        result = {"indexStatusResult": {"verdict": "PASS"}, "richResultsResult": {
            "detectedItems": [{"items": [{"issues": [{"severity": "ERROR", "issueMessage": "Missing name"}]}]}]}}
        self.assertEqual(["rich result: Missing name"], monitor.findings(result, {"url": "https://example.org/"}))

    def test_intentionally_excluded(self):
        self.assertEqual([], monitor.findings({"indexStatusResult": {"verdict": "NEUTRAL"}},
                                             {"url": "https://example.org/", "indexable": False}))


if __name__ == "__main__":
    unittest.main()
