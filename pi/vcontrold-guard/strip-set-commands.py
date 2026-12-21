#!/usr/bin/env python3
# Removes every <command name="set..."> block from a vcontrold vito.xml and proves nothing else changed.
# usage: python3 strip-set.py <in.xml> <out.xml>
import re
import sys
import xml.etree.ElementTree as ET

src, dst = sys.argv[1], sys.argv[2]
text = open(src, encoding="utf-8").read()

stripped, removed = re.subn(r'^[ \t]*<command name="set[^"]*"[^>]*>.*?</command>[ \t]*\n', "", text, flags=re.S | re.M)

before = ET.fromstring(text)
after = ET.fromstring(stripped)


def commands(root):
    out = {}
    for c in root.iter("command"):
        c.tail = None
        out.setdefault(c.get("name"), []).append(ET.tostring(c))
    return out


b, a = commands(before), commands(after)
set_before = [n for n in b if n.startswith("set")]
rest_before = {n: v for n, v in b.items() if not n.startswith("set")}
assert sum(len(b[n]) for n in set_before) == removed, (sum(len(b[n]) for n in set_before), removed)
assert not [n for n in a if n.startswith("set")], "set command left"
assert a == rest_before, "other commands changed"
assert [c.tag for c in before] == [c.tag for c in after], "top-level structure changed"
assert ET.tostring(before.find("devices")) == ET.tostring(after.find("devices")), "devices changed"

open(dst, "w", encoding="utf-8").write(stripped)
print("removed %d set commands, %d commands left (%d get)" % (removed, len(a), len([n for n in a if n.startswith("get")])))
