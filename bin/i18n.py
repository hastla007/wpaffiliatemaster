#!/usr/bin/env python3
"""i18n tooling without gettext binaries.

  python3 bin/i18n.py pot              -> languages/affiliate-captain.pot
  python3 bin/i18n.py build de_DE      -> .po/.mo/.l10n.php from languages/de_DE.json + JS JSON
  python3 bin/i18n.py missing de_DE    -> list untranslated msgids
"""
import hashlib, json, os, re, struct, sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DOMAIN = "affiliate-captain"
FUNCS = r"(?:__|_e|esc_html__|esc_attr__|esc_html_e|esc_attr_e|_n)"
XFUNCS = r"(?:_x|esc_html_x|esc_attr_x)"
SQ = r"'((?:[^'\\]|\\.)*)'"
DQ = r'"((?:[^"\\]|\\.)*)"'


def unescape_sq(s):
    return s.replace("\\'", "'").replace("\\\\", "\\")


def unescape_dq(s):
    return s.encode("utf-8").decode("unicode_escape").encode("latin-1").decode("utf-8").replace("\\$", "$")


TRANSLATOR_COMMENT = re.compile(r"/\*\s*(translators:.*?)\*/|//\s*(translators:[^\n]*)", re.S | re.I)


def plugin_version():
    m = re.search(r"^ \* Version:\s*(\S+)", open(os.path.join(ROOT, DOMAIN + ".php"), encoding="utf-8").read(), re.M)
    return m.group(1) if m else "0"


def attach_comments(text, calls, comments):
    """Translator comments (/* translators: ... */) belong to the first gettext call after them,
    if it follows within two lines and in the same statement (as in wp i18n make-pot)."""
    starts = sorted(calls, key=lambda c: c[0])
    for m in TRANSLATOR_COMMENT.finditer(text):
        body = " ".join(l.strip(" \t*") for l in (m.group(1) or m.group(2)).strip().splitlines()).strip()
        for pos, key in starts:
            if pos < m.end():
                continue
            between = text[m.end():pos]
            if ";" not in between and between.count("\n") <= 2:
                comments.setdefault(key, [])
                if body not in comments[key]:
                    comments[key].append(body)
            break


def php_strings(comments=None):
    found = {}
    pat = re.compile(FUNCS + r"\(\s*(" + SQ + "|" + DQ + r")(?:\s*,\s*(" + SQ + "|" + DQ + r"))?\s*,\s*'" + DOMAIN + "'")
    pat_n = re.compile(r"_n\(\s*" + SQ + r"\s*,\s*" + SQ + r"\s*,")
    for base in ("src", "."):
        for dirpath, dirnames, files in os.walk(os.path.join(ROOT, base)):
            dirnames.sort()  # Deterministic order: the .pot must not depend on the file system.
            if base == "." and dirpath != ROOT:
                continue
            for f in sorted(files):
                if not f.endswith(".php"):
                    continue
                path = os.path.join(dirpath, f)
                rel = os.path.relpath(path, ROOT)
                text = open(path, encoding="utf-8").read()
                calls = []
                for m in pat_n.finditer(text):
                    key = (unescape_sq(m.group(1)), unescape_sq(m.group(2)))
                    found.setdefault(key, set()).add(rel)
                    calls.append((m.start(), key))
                for m in pat.finditer(text):
                    if text[m.start():m.start() + 3] == "_n(":
                        continue
                    if m.group(2) is not None:
                        s = unescape_sq(m.group(2))
                    else:
                        s = "\\n".join(x for x in [m.group(3)]).replace("\\n", "\n")
                        s = s.replace('\\"', '"').replace("\\$", "$")
                    found.setdefault((s, None), set()).add(rel)
                    calls.append((m.start(), (s, None)))
                if comments is not None:
                    attach_comments(text, calls, comments)
    return found


def php_ctx_strings(comments=None):
    """(context, msgid) pairs from _x()/esc_html_x()/esc_attr_x() calls (translator comments
    collected into comments, keyed by the pair)."""
    out = []
    pat = re.compile(XFUNCS + r"\(\s*" + SQ + r"\s*,\s*" + SQ + r"\s*,\s*'" + DOMAIN + "'")
    for dirpath, dirnames, files in os.walk(os.path.join(ROOT, "src")):
        dirnames.sort()
        for f in sorted(files):
            if f.endswith(".php"):
                text = open(os.path.join(dirpath, f), encoding="utf-8").read()
                calls = []
                for m in pat.finditer(text):
                    pair = (unescape_sq(m.group(2)), unescape_sq(m.group(1)))
                    calls.append((m.start(), pair))
                    if pair not in out:
                        out.append(pair)
                if comments is not None:
                    attach_comments(text, calls, comments)
    return out


def js_strings(comments=None):
    path = os.path.join(ROOT, "assets/js/blocks.js")
    text = open(path, encoding="utf-8").read()
    out = []
    calls = []
    for m in re.finditer(r"__\(\s*'((?:[^'\\]|\\.)*)'\s*,\s*'" + DOMAIN + "'", text):
        s = unescape_sq(m.group(1))
        calls.append((m.start(), s))
        if s not in out:
            out.append(s)
    if comments is not None:
        attach_comments(text, calls, comments)
    return out


def ctx_strings():
    return block_strings() + php_ctx_strings()


def block_strings():
    """(context, msgid) pairs from blocks/*/block.json (translated by WordPress with these contexts)."""
    out = []
    base = os.path.join(ROOT, "blocks")
    for name in sorted(os.listdir(base)) if os.path.isdir(base) else []:
        path = os.path.join(base, name, "block.json")
        if not os.path.exists(path):
            continue
        meta = json.load(open(path, encoding="utf-8"))
        for field, ctx in (("title", "block title"), ("description", "block description")):
            if meta.get(field) and (ctx, meta[field]) not in out:
                out.append((ctx, meta[field]))
    return out


def po_escape(s):
    return s.replace("\\", "\\\\").replace('"', '\\"').replace("\n", "\\n")


def write_pot():
    comments = {}
    strings = php_strings(comments)
    # No creation date: the .pot must stay byte-identical when nothing changed (CI compares it).
    header = [
        "Project-Id-Version: Affiliate Captain %s" % plugin_version(),
        "Report-Msgid-Bugs-To: https://github.com/hastla007/wpaffiliatemaster/issues",
        "MIME-Version: 1.0",
        "Content-Type: text/plain; charset=UTF-8",
        "Content-Transfer-Encoding: 8bit",
        "Language: ",
        "Plural-Forms: nplurals=INTEGER; plural=EXPRESSION;",
        "X-Domain: %s" % DOMAIN,
    ]
    lines = ['msgid ""', 'msgstr ""'] + ['"%s\\n"' % h for h in header] + [""]
    for (s, plural), refs in sorted(strings.items(), key=lambda kv: sorted(kv[1])[0]):
        for c in comments.get((s, plural), []):
            lines.append("#. " + c)
        lines.append("#: " + " ".join(sorted(refs)))
        lines.append('msgid "%s"' % po_escape(s))
        if plural:
            lines += ['msgid_plural "%s"' % po_escape(plural), 'msgstr[0] ""', 'msgstr[1] ""', ""]
        else:
            lines += ['msgstr ""', ""]
    js_comments = {}
    for s in js_strings(js_comments):
        lines += ["#. " + c for c in js_comments.get(s, [])]
        lines += ["#: assets/js/blocks.js", 'msgid "%s"' % po_escape(s), 'msgstr ""', ""]
    ctx_comments = {}
    php_ctx_strings(ctx_comments)
    for ctx, s in ctx_strings():
        lines += ["#. " + c for c in ctx_comments.get((ctx, s), [])]
        lines += ["#: blocks/src", 'msgctxt "%s"' % ctx, 'msgid "%s"' % po_escape(s), 'msgstr ""', ""]
    open(os.path.join(ROOT, "languages", DOMAIN + ".pot"), "w", encoding="utf-8").write("\n".join(lines))
    return len(strings) + len(js_strings())


def write_mo(path, entries):
    """entries: dict msgid(str, plural joined by \\0) -> msgstr (plural forms joined by \\0)."""
    keys = sorted(entries)
    ids = b""
    strs = b""
    offsets = []
    for k in keys:
        kb, vb = k.encode("utf-8"), entries[k].encode("utf-8")
        offsets.append((len(ids), len(kb), len(strs), len(vb)))
        ids += kb + b"\0"
        strs += vb + b"\0"
    n = len(keys)
    keystart = 7 * 4 + 16 * n
    valuestart = keystart + len(ids)
    koffsets, voffsets = [], []
    for o1, l1, o2, l2 in offsets:
        koffsets += [l1, o1 + keystart]
        voffsets += [l2, o2 + valuestart]
    out = struct.pack("Iiiiiii", 0x950412DE, 0, n, 7 * 4, 7 * 4 + n * 8, 0, 0)
    out += struct.pack("%di" % len(koffsets), *koffsets)
    out += struct.pack("%di" % len(voffsets), *voffsets)
    out += ids + strs
    open(path, "wb").write(out)


def php_str(s):
    """PHP double-quoted string literal (NUL and EOT of plural/context keys as escapes)."""
    out = []
    for ch in s:
        if ch in '\\"$':
            out.append("\\" + ch)
        elif ch == "\n":
            out.append("\\n")
        elif ch == "\r":
            out.append("\\r")
        elif ch == "\t":
            out.append("\\t")
        elif ord(ch) < 0x20 or ord(ch) == 0x7F:
            out.append("\\x%02X" % ord(ch))
        else:
            out.append(ch)
    return '"' + "".join(out) + '"'


def write_l10n_php(path, entries):
    """PHP translation file of WordPress 6.5+ (preferred over the .mo, cached by OPcache): the
    headers of the .mo header entry, lower-case, and the messages keyed like the .mo."""
    headers = {}
    for line in entries.get("", "").split("\n"):
        if ":" in line:
            k, v = line.split(":", 1)
            headers[k.strip().lower()] = v.strip()
    lines = ["<?php", "return array("]
    for k in sorted(headers):
        lines.append("\t%s => %s," % (php_str(k), php_str(headers[k])))
    lines.append("\t'messages' => array(")
    for k in sorted(x for x in entries if x != ""):
        lines.append("\t\t%s => %s," % (php_str(k), php_str(entries[k])))
    lines += ["\t),", ");", ""]
    open(path, "w", encoding="utf-8").write("\n".join(lines))


def build(locale):
    tr = json.load(open(os.path.join(ROOT, "languages", locale + ".json"), encoding="utf-8"))
    header = "Project-Id-Version: Affiliate Captain %s\nMIME-Version: 1.0\nContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\nLanguage: %s\nPlural-Forms: nplurals=2; plural=(n != 1);\nX-Domain: %s\n" % (plugin_version(), locale, DOMAIN)
    entries = {"": header}
    po = ['msgid ""', 'msgstr ""'] + ['"%s\\n"' % l for l in header.strip().split("\n")] + [""]
    missing = []
    for (s, plural), refs in php_strings().items():
        if plural:
            t = tr.get(s)
            if not isinstance(t, list):
                missing.append(s)
                continue
            entries[s + "\0" + plural] = t[0] + "\0" + t[1]
            po += ['msgid "%s"' % po_escape(s), 'msgid_plural "%s"' % po_escape(plural), 'msgstr[0] "%s"' % po_escape(t[0]), 'msgstr[1] "%s"' % po_escape(t[1]), ""]
        else:
            if s not in tr:
                missing.append(s)
                continue
            entries[s] = tr[s]
            po += ['msgid "%s"' % po_escape(s), 'msgstr "%s"' % po_escape(tr[s]), ""]
    for ctx, s in ctx_strings():
        key = ctx + "\x04" + s if (ctx + "\x04" + s) in tr else s
        if key not in tr:
            missing.append(ctx + "|" + s)
            continue
        entries[ctx + "\x04" + s] = tr[key]
        po += ['msgctxt "%s"' % ctx, 'msgid "%s"' % po_escape(s), 'msgstr "%s"' % po_escape(tr[key]), ""]
    js = {}
    for s in js_strings():
        if s in tr:
            js[s] = [tr[s]]
        else:
            missing.append(s)
    base = os.path.join(ROOT, "languages", "%s-%s" % (DOMAIN, locale))
    open(base + ".po", "w", encoding="utf-8").write("\n".join(po))
    write_mo(base + ".mo", entries)
    write_l10n_php(base + ".l10n.php", entries)
    md5 = hashlib.md5(b"assets/js/blocks.js").hexdigest()
    jed = {"domain": "messages", "locale_data": {"messages": dict({"": {"domain": "messages", "lang": locale, "plural-forms": "nplurals=2; plural=(n != 1);"}}, **js)}}
    json.dump(jed, open(base + "-" + md5 + ".json", "w", encoding="utf-8"), ensure_ascii=False)
    return missing


if __name__ == "__main__":
    cmd = sys.argv[1] if len(sys.argv) > 1 else "pot"
    if cmd == "pot":
        print(write_pot(), "strings")
    elif cmd == "missing":
        tr = json.load(open(os.path.join(ROOT, "languages", sys.argv[2] + ".json"), encoding="utf-8")) if os.path.exists(os.path.join(ROOT, "languages", sys.argv[2] + ".json")) else {}
        for (s, p), _ in php_strings().items():
            if s not in tr:
                print(json.dumps(s, ensure_ascii=False))
        for s in js_strings():
            if s not in tr:
                print(json.dumps(s, ensure_ascii=False))
        for c, s in ctx_strings():
            if s not in tr and (c + "\x04" + s) not in tr:
                print(json.dumps(c + "\x04" + s, ensure_ascii=False))
    elif cmd == "build":
        missing = build(sys.argv[2])
        print("missing:", len(missing))
        for m in missing:
            print(" ", json.dumps(m, ensure_ascii=False))
