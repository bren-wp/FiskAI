#!/usr/bin/env python3
"""Read-only change detection; raw response changes require human review."""
import argparse
import hashlib
import json
import pathlib
import ssl
import sys
import time
import urllib.error
import urllib.request
import urllib.parse
import re
from html.parser import HTMLParser

SOURCES = {
    "fiscalization-law": "https://narodne-novine.nn.hr/clanci/sluzbeni/2025_06_89_1233.html",
    "e-invoice": "https://porezna.gov.hr/fiskalizacija/bezgotovinski-racuni/eracun",
    "kpd-2027": "https://porezna.gov.hr/fiskalizacija/bezgotovinski-racuni/bezgotovinski-racuni-novosti/o/izmjene-kpd-sijecanj-2027",
    "f1-2027": "https://porezna.gov.hr/fiskalizacija/gotovinski-racuni/gotovinski-racuni-novosti/o/pravilnik-krajnja-potrosnja",
    "f2-public-bodies-2027": "https://porezna.gov.hr/fiskalizacija/bezgotovinski-racuni/bezgotovinski-racuni-novosti/o/obveze-drzavnih-tijela-jls",
    "f1-technical": "https://porezna.gov.hr/fiskalizacija/gotovinski-racuni/tehnicki-podaci/o/tehnicki-podaci",
    "f1-rulebook": "https://narodne-novine.nn.hr/clanci/sluzbeni/full/2025_12_153_2278.html",
    "f1-rulebook-amendment-2026": "https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_97_1181.html",
    "f2-rulebook": "https://narodne-novine.nn.hr/clanci/sluzbeni/2026_01_11_88.html",
    "f2-technical": "https://porezna.gov.hr/fiskalizacija/bezgotovinski-racuni/fiskalizacija-bezgotovinskih-racuna",
    "accounting-2026": "https://narodne-novine.nn.hr/clanci/sluzbeni/2026_06_59_727.html",
    "vat-2026": "https://narodne-novine.nn.hr/clanci/sluzbeni/2026_03_32_377.html",
    "tax-procedure": "https://narodne-novine.nn.hr/clanci/sluzbeni/2025_12_151_2263.html",
    "corporate-tax": "https://narodne-novine.nn.hr/clanci/sluzbeni/2025_12_151_2261.html",
    "eu-vida-directive": "https://eur-lex.europa.eu/legal-content/HR/TXT/?uri=CELEX%3A32025L0516",
    "eu-vida-regulation": "https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX%3A32025R0517",
    "eu-vida-implementing-regulation": "https://eur-lex.europa.eu/legal-content/HR/TXT/?uri=CELEX%3A32025R0518",
}
LIMIT = 8 * 1024 * 1024


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise ValueError("Redirect requires manual source review")



# Official Publications Office content negotiation by the same CELEX identifier.
# https://op.europa.eu/en/web/cellar/cellar-data/publications
CELLAR = {
    "eu-vida-directive": ("32025L0516", "hrv", "dir", "516", "direktiva vijeća"),
    "eu-vida-regulation": ("32025R0517", "eng", "reg", "517", "council regulation"),
    "eu-vida-implementing-regulation": ("32025R0518", "hrv", "reg_impl", "518", "provedbena uredba vijeća"),
}
CELLAR_ROOT = "https://publications.europa.eu/resource/"

def cellar_url_allowed(url, celex):
    p = urllib.parse.urlsplit(url)
    return (p.scheme == "https" and p.netloc == "publications.europa.eu"
            and not p.query and not p.fragment
            and (p.path == "/resource/celex/" + celex
                 or re.fullmatch(r"/resource/cellar/[0-9a-fA-F-]{36}(?:\.[0-9]{2,3})?(?:/[A-Za-z0-9_.-]+)*", p.path) is not None)
            and not any(part in (".", "..") for part in p.path.split("/")))

class CellarRedirect(urllib.request.HTTPRedirectHandler):
    max_redirections = 4
    def __init__(self, celex):
        self.celex = celex
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if not cellar_url_allowed(newurl, self.celex):
            raise ValueError("Unapproved Cellar redirect")
        return super().redirect_request(req, fp, code, msg, headers, newurl)

class VisibleText(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.parts = []
    def handle_data(self, data):
        self.parts.append(data)

def validate_cellar_document(data, spec):
    celex, language, kind, number, heading = spec
    decoded = data.decode("utf-8-sig", errors="strict")
    parser = VisibleText()
    parser.feed(decoded)
    text = " ".join(" ".join(parser.parts).split()).casefold()
    raw = decoded.casefold()
    eli = f"data.europa.eu/eli/{kind}/2025/{number}/oj"
    # Require the specific act's heading near the start, matching ELI and substantial content.
    # An index, challenge, metadata-only response or unrelated act is not evidence.
    expected = heading + " (eu) 2025/" + number
    if len(text) < 1500 or expected not in text[:6000] or eli not in raw:
        raise ValueError("Cellar document identity or content not verified")
    if "<html" not in raw and "<xhtml:html" not in raw:
        raise ValueError("Expected official XHTML document")

def read_cellar(name, opener=None):
    spec = CELLAR[name]
    celex, language, *_ = spec
    url = CELLAR_ROOT + "celex/" + celex
    if opener is None:
        opener = urllib.request.build_opener(
            urllib.request.ProxyHandler({}), CellarRedirect(celex),
            urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    req = urllib.request.Request(url, headers={"Accept": "application/xhtml+xml",
        "Accept-Language": language, "Accept-Encoding": "identity", "User-Agent": "FiskAI regulatory review/1.0"})
    with opener.open(req, timeout=20) as response:
        if response.status != 200 or not cellar_url_allowed(response.geturl(), celex):
            raise ValueError("Unverified Cellar response")
        data = response.read(LIMIT+1)
        if not data or len(data)>LIMIT:
            raise ValueError("Unexpected Cellar source size")
        validate_cellar_document(data, spec)
        return {"url": url, "sha256": hashlib.sha256(data).hexdigest(),
                "celex": celex, "language": language, "transport": "cellar"}

def compare(observed, baseline):
    return sorted(name for name in set(observed) | set(baseline)
                  if observed.get(name) != baseline.get(name))


class RetryableResponse(ValueError):
    pass


def read_source(opener, url):
    req = urllib.request.Request(url, headers={
        "User-Agent": "FiskAI regulatory review/1.0", "Accept-Encoding": "identity"})
    with opener.open(req, timeout=12) as response:
        if response.geturl() != url:
            raise ValueError("Unexpected final URL; manual source review required")
        if response.status in (202, 429, 500, 502, 503, 504):
            raise RetryableResponse(f"HTTP {response.status}")
        if response.status != 200:
            raise ValueError(f"Unexpected HTTP {response.status}")
        data = response.read(LIMIT + 1)
        if not data or len(data) > LIMIT:
            raise ValueError("Unexpected source size")
        # A challenge page is not a legal document, even with HTTP 200.
        lower = data[:262144].lower()
        if (b"verify that you're not a robot" in lower
                or b"verify that you are not a robot" in lower
                or b"awswafcaptcha" in lower
                or b"awswafchallenge" in lower):
            raise RetryableResponse("Anti-bot challenge instead of source document")
        return {"url": url, "sha256": hashlib.sha256(data).hexdigest()}


def observe(opener=None, sources=None, sleep=time.sleep, cellar=read_cellar):
    if opener is None:
        opener = urllib.request.build_opener(
            urllib.request.ProxyHandler({}), NoRedirect(),
            urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    if sources is None:
        sources = SOURCES
    result = {}
    failures = []
    for name, url in sources.items():
        for attempt in range(2):
            retry = False
            try:
                result[name] = read_source(opener, url)
                print(f"Observed {name}", flush=True)
                break
            except urllib.error.HTTPError as error:
                message = f"HTTP {error.code}"
                retry = error.code in (202, 429, 500, 502, 503, 504)
                error.close()
            except RetryableResponse as error:
                message = str(error)
                retry = True
            except urllib.error.URLError as error:
                # Do not retry certificate validation failures or bypass TLS.
                message = type(error.reason).__name__
                retry = isinstance(error.reason, TimeoutError)
            except TimeoutError:
                message = "TimeoutError"
                retry = True
            except (ValueError, OSError) as error:
                message = str(error) if isinstance(error, ValueError) else type(error).__name__
            if retry and attempt == 0:
                print(f"{name}: {message}; retrying once", file=sys.stderr, flush=True)
                sleep(2)
                continue
            if retry and name in CELLAR and url == SOURCES[name]:
                try:
                    result[name] = cellar(name)
                    print(f"Observed {name} via official Cellar; source identity checked", flush=True)
                    break
                except (ValueError, OSError, UnicodeError) as error:
                    message += "; Cellar: " + type(error).__name__ + ": " + str(error)
            failures.append(f"{name}: {message}")
            print(f"{name}: {message}", file=sys.stderr, flush=True)
            break
    if failures:
        # Never publish a partial observation as the next successful baseline.
        raise ValueError("SOURCE_OBSERVATION_FAILED: " + "; ".join(failures))
    return result


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--output", type=pathlib.Path, required=True)
    parser.add_argument("--baseline", type=pathlib.Path)
    args = parser.parse_args()
    observed = observe()
    args.output.write_text(json.dumps(observed, sort_keys=True, indent=2) + "\n", encoding="utf-8")
    if args.baseline is None:
        print("First observation only: not approved legal evidence.")
        return
    baseline = json.loads(args.baseline.read_text(encoding="utf-8"))
    changed = compare(observed, baseline)
    if changed:
        raise SystemExit("REVIEW_REQUIRED: official source response changed: " + ", ".join(changed))
    print("Source response hashes unchanged; not a legal compliance determination.")


if __name__ == "__main__":
    main()
