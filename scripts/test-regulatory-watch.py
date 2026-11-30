#!/usr/bin/env python3
import hashlib
import pathlib
import urllib.error
from unittest.mock import Mock
import runpy
import unittest

watch = runpy.run_path(str(pathlib.Path(__file__).with_name("regulatory-watch.py")))


class WatchTests(unittest.TestCase):
    def test_equal_and_changed(self):
        compare = watch["compare"]
        before = {"a": {"sha256": "a"}, "b": {"sha256": "b"}}
        self.assertEqual(compare(before, before), [])
        self.assertEqual(compare({"a": {"sha256": "c"}, "c": {}}, before), ["a", "b", "c"])

    def test_redirect_is_rejected(self):
        with self.assertRaises(ValueError):
            watch["NoRedirect"]().redirect_request(None, None, 302, "", {}, "https://example.test")

    def response(self, status=200, url="https://example.test/a", body=b"official text"):
        response = Mock(status=status)
        response.geturl.return_value = url
        response.read.return_value = body
        context = Mock()
        context.__enter__ = Mock(return_value=response)
        context.__exit__ = Mock(return_value=False)
        return context

    def test_transient_202_retries_then_hashes_exact_bytes(self):
        opener = Mock()
        opener.open.side_effect = [self.response(202), self.response()]
        sleep = Mock()
        result = watch["observe"](opener, {"a": "https://example.test/a"}, sleep)
        self.assertEqual(result["a"]["sha256"], hashlib.sha256(b"official text").hexdigest())
        self.assertEqual(opener.open.call_count, 2)
        sleep.assert_called_once_with(2)

    def test_persistent_challenge_never_returns_observation(self):
        opener = Mock()
        opener.open.side_effect = [
            self.response(body=b"verify that you're not a robot"),
            self.response(body=b"verify that you're not a robot"),
            self.response(url="https://example.test/b"),
        ]
        with self.assertRaisesRegex(ValueError, "a: Anti-bot challenge"):
            watch["observe"](opener, {"a": "https://example.test/a", "b": "https://example.test/b"}, Mock())
        self.assertEqual(opener.open.call_count, 3)

    def test_wrong_url_and_empty_body_fail_closed(self):
        for response, message in [(self.response(url="https://example.test/other"), "final URL"),
                                  (self.response(body=b""), "source size")]:
            opener = Mock()
            opener.open.return_value = response
            with self.assertRaisesRegex(ValueError, message):
                watch["observe"](opener, {"a": "https://example.test/a"}, Mock())
            opener.open.assert_called_once()

    def test_http_error_is_attributed_to_source(self):
        opener = Mock()
        opener.open.side_effect = urllib.error.HTTPError("https://example.test/a", 404, "missing", {}, None)
        with self.assertRaisesRegex(ValueError, "a: HTTP 404"):
            watch["observe"](opener, {"a": "https://example.test/a"}, Mock())
        opener.open.assert_called_once()


    def test_cellar_identity_and_redirect_restrictions(self):
        spec = watch["CELLAR"]["eu-vida-regulation"]
        body = ('<html><body>Council Regulation (EU) 2025/517 '
                '<a href="http://data.europa.eu/eli/reg/2025/517/oj">ELI</a>'
                + ' Official text. '*200 + '</body></html>').encode()
        watch["validate_cellar_document"](body, spec)
        with self.assertRaises(ValueError):
            watch["validate_cellar_document"](body.replace(b'2025/517', b'2025/518'), spec)
        self.assertFalse(watch["cellar_url_allowed"]("https://example.test/resource/celex/32025R0517",spec[0]))
        self.assertFalse(watch["cellar_url_allowed"]("http://publications.europa.eu/resource/celex/32025R0517",spec[0]))
        self.assertFalse(watch["cellar_url_allowed"]("https://publications.europa.eu/resource/celex/32025R0518",spec[0]))
        self.assertTrue(watch["cellar_url_allowed"]("https://publications.europa.eu/resource/celex/32025R0517",spec[0]))

    def test_cellar_only_after_repeated_transient_failure(self):
        name = "eu-vida-regulation"
        url = watch["SOURCES"][name]
        opener = Mock()
        opener.open.side_effect = [self.response(202,url),self.response(202,url)]
        fallback = Mock(return_value={"url":"official-fallback","sha256":"a"})
        result = watch["observe"](opener,{name:url},Mock(),fallback)
        fallback.assert_called_once_with(name)
        self.assertEqual(result[name]["sha256"],"a")
        opener.open.side_effect = [self.response(202,url),self.response(202,url)]
        fallback.side_effect = ValueError("unverified")
        with self.assertRaisesRegex(ValueError,"Cellar"):
            watch["observe"](opener,{name:url},Mock(),fallback)


if __name__ == "__main__":
    unittest.main()
