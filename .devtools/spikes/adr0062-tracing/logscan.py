#!/usr/bin/env python3
"""Read a slice of a PostgreSQL server log on stdin and check one claim about it.

A log entry starts with a line that begins with a timestamp (log_line_prefix starts
with %m in every configuration the spike runs); continuation lines (a JSON plan,
CONTEXT, STATEMENT) belong to the entry above them.

  logscan.py trace REQUEST_ID [--order A,B]
                                       victual_trace lines for that id; fails if none, or
                                       if --order is given and the objects differ from it
  logscan.py plans APP [--view NAME]   auto_explain entries tagged app=APP; fails if none,
                                       or if --view is given and no nested plan reads NAME
  logscan.py noplans                   fails if the slice holds any auto_explain entry
  logscan.py absent TEXT               fails if TEXT occurs anywhere in the slice
  logscan.py present TEXT              fails if TEXT does not occur in the slice
"""
import json
import re
import sys

START = re.compile(r"^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}")


def entries(text):
    out = []
    for line in text.splitlines():
        if START.match(line) or not out:
            out.append([line])
        else:
            out[-1].append(line)
    return ["\n".join(e) for e in out]


def plan_entries(es):
    return [e for e in es if re.search(r"LOG:\s+duration: [0-9.]+ ms\s+plan:", e)]


def plan_json(entry):
    body = entry.split("plan:", 1)[1]
    try:
        return json.loads(body)
    except ValueError:
        return None


def relations(node, acc):
    if isinstance(node, dict):
        if "Relation Name" in node:
            acc.append(node["Relation Name"])
        for v in node.values():
            relations(v, acc)
    elif isinstance(node, list):
        for v in node:
            relations(v, acc)
    return acc


def main():
    mode = sys.argv[1]
    text = sys.stdin.read()
    es = entries(text)
    if mode == "trace":
        rid = sys.argv[2]
        found = []
        for e in es:
            m = re.search(r"victual_trace (\{.*\})", e.splitlines()[0])
            if m and json.loads(m.group(1)).get("request_id") == rid:
                found.append(e.splitlines()[0])
        for line in found:
            print("    " + line)
        print(f"    {len(found)} victual_trace line(s) carry request_id {rid}")
        if len(sys.argv) > 4 and sys.argv[3] == "--order":
            want = sys.argv[4].split(",")
            got = [json.loads(re.search(r"victual_trace (\{.*\})", line).group(1))["object"]
                   for line in found]
            print(f"    objects in log order: {', '.join(got)}")
            if got != want:
                return 1
        return 0 if found else 1
    if mode == "plans":
        app = sys.argv[2]
        view = sys.argv[4] if len(sys.argv) > 4 and sys.argv[3] == "--view" else None
        tagged = [e for e in plan_entries(es) if f"app={app} " in e.splitlines()[0]]
        nested_view = False
        for e in tagged:
            p = plan_json(e)
            head = e.splitlines()[0]
            if p is None:
                print(f"    {head} (plan not JSON)")
                continue
            q = " ".join(p.get("Query Text", "").split())
            rels = sorted(set(relations(p.get("Plan", {}), [])))
            print(f"    {head}")
            print(f"      Query Text: {q[:110]}")
            print(f"      relations: {', '.join(rels) or '-'}")
            if view and view in q and not q.upper().startswith("INSERT"):
                nested_view = True
        print(f"    {len(tagged)} plan(s) tagged app={app}")
        if not tagged:
            return 1
        if view and not nested_view:
            print(f"    no nested plan reads {view}")
            return 1
        return 0
    if mode == "noplans":
        n = len(plan_entries(es))
        print(f"    {n} auto_explain plan(s) in the slice")
        return 0 if n == 0 else 1
    if mode in ("absent", "present"):
        n = text.count(sys.argv[2])
        print(f"    {n} occurrence(s) in the slice")
        return 0 if (n == 0) == (mode == "absent") else 1
    print(f"unknown mode {mode}", file=sys.stderr)
    return 2


if __name__ == "__main__":
    sys.exit(main())
