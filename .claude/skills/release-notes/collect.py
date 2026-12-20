#!/usr/bin/env python3
"""Collects the raw material for Part-DB release notes. Read only: it publishes nothing.

Usage: python3 -I .claude/skills/release-notes/collect.py [--from TAG] [--to REF] [--version X.Y.Z]
"""
import argparse
import json
import re
import subprocess
import sys

REPO = "Part-DB/Part-DB-server"


def run(*cmd, check=True):
    result = subprocess.run(cmd, capture_output=True, text=True)
    if result.returncode != 0:
        if check:
            sys.exit(f"Command failed: {' '.join(cmd)}\n{result.stderr}")
        print(f"WARNING: {' '.join(cmd[:3])} failed: {result.stderr.strip()}", file=sys.stderr)
        return None
    return result.stdout


def version_tuple(tag):
    return tuple(int(x) for x in tag.lstrip("v").split("."))


def show_json(ref, path):
    content = run("git", "show", f"{ref}:{path}", check=False)
    return json.loads(content) if content else {}


def requirements(ref):
    composer = show_json(ref, "composer.json").get("require", {})
    result = {k: v for k, v in composer.items() if k == "php" or k.startswith("ext-")}
    for key, value in show_json(ref, "package.json").get("engines", {}).items():
        result[key] = value
    return result


def pull_requests(shas):
    """Maps each commit hash to (pushed to GitHub, merged PR or None, GitHub login of the author)."""
    owner, name = REPO.split("/")
    info = {}
    for start in range(0, len(shas), 40):
        batch = shas[start:start + 40]
        fields = " ".join(
            f'c{i}: object(oid: "{sha}") {{ ... on Commit {{ author {{ user {{ login }} }} '
            "associatedPullRequests(first: 5) { nodes { number merged author { login } "
            "baseRepository { nameWithOwner } } } } }"
            for i, sha in enumerate(batch)
        )
        query = f'query {{ repository(owner: "{owner}", name: "{name}") {{ {fields} }} }}'
        output = run("gh", "api", "graphql", "-f", f"query={query}", check=False)
        if not output:
            continue
        data = json.loads(output)["data"]["repository"]
        for i, sha in enumerate(batch):
            node = data.get(f"c{i}")
            if not node:
                info[sha] = (False, None, None)
                continue
            prs = [p for p in node["associatedPullRequests"]["nodes"]
                   if p["merged"] and p["baseRepository"]["nameWithOwner"] == REPO]
            user = node["author"]["user"]
            info[sha] = (True, prs[0] if prs else None, user["login"] if user else None)
    return info


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--from", dest="previous", help="previous release tag (default: newest release tag below the version)")
    parser.add_argument("--to", default="HEAD", help="ref to release (default: HEAD)")
    parser.add_argument("--version", help="version to release (default: content of VERSION at --to)")
    args = parser.parse_args()

    run("git", "fetch", "--tags", "--quiet", "origin", check=False)
    version = args.version or run("git", "show", f"{args.to}:VERSION").strip()

    tags = [t for t in run("git", "tag", "--merged", args.to).split() if re.fullmatch(r"v\d+\.\d+\.\d+", t)]
    previous = args.previous
    if not previous:
        older = [t for t in tags if version_tuple(t) < version_tuple(version)]
        if not older:
            sys.exit("No previous release tag found, pass --from")
        previous = max(older, key=version_tuple)
    revision_range = f"{previous}..{args.to}"

    print(f"# Release data for {version}")
    print(f"version: {version}")
    print(f"previous_tag: {previous}")
    print(f"range: {revision_range}")
    if f"v{version}" in tags and not args.version:
        print(f"WARNING: v{version} is already tagged. VERSION was probably not bumped yet.")
    if run("git", "status", "--porcelain", "--untracked-files=no").strip():
        print("WARNING: there are uncommitted changes, they are not part of the notes.")

    print("\n## Database migrations added since the previous release")
    migrations = run("git", "diff", "--name-only", "--diff-filter=A", previous, args.to, "--", "migrations/").split()
    for path in migrations:
        source = run("git", "show", f"{args.to}:{path}")
        match = re.search(r"function getDescription\(\).*?return\s+(['\"])(.*?)\1\s*;", source, re.S)
        print(f"- {path}: {match.group(2) if match else '(no description)'}")
    print(f"DATABASE_CHANGES: {'yes' if migrations else 'no'}")

    print("\n## Changed platform requirements")
    old, new = requirements(previous), requirements(args.to)
    changed = [f"- {k}: {old.get(k, '-')} -> {new.get(k, '-')}" for k in sorted(old.keys() | new.keys()) if old.get(k) != new.get(k)]
    print("\n".join(changed) or "none")

    print("\n## New environment variables in .env")
    env = run("git", "diff", previous, args.to, "--", ".env")
    added = re.findall(r"^\+#?\s*([A-Z][A-Z0-9_]+)=", env, re.M)
    removed = re.findall(r"^-#?\s*([A-Z][A-Z0-9_]+)=", env, re.M)
    print(", ".join(v for v in added if v not in removed) or "none")

    # Every non merge commit of the range, no matter if it came in via a PR or directly
    log = run("git", "log", "--no-merges", "--reverse", "--format=%x1e%H%x1f%an%x1f%s%x1f%b%x1f", "--name-only", revision_range)
    commits = [record.split("\x1f") for record in log.split("\x1e")[1:]]
    info = pull_requests([c[0] for c in commits])

    groups = {}
    for sha, author, subject, body, files in commits:
        pushed, pr, login = info.get(sha, (None, None, None))
        groups.setdefault(pr["number"] if pr else None, []).append((sha, author, login, pushed, subject, body, files.split()))

    print(f"\n## Commits ({len(commits)} total)")
    for number, entries in sorted(groups.items(), key=lambda g: (g[0] is None, g[0] or 0)):
        if number:
            pr_author = (info[entries[0][0]][1]["author"] or {}).get("login", "ghost")
            print(f"\n### PR #{number} by @{pr_author}: https://github.com/{REPO}/pull/{number}")
        else:
            print(f"\n### Direct commits (no PR) - {len(entries)} commits, each one needs to be considered")
        for sha, author, login, pushed, subject, body, files in entries:
            flag = " [NOT PUSHED]" if pushed is False else ""
            areas = sorted({f.split("/")[0] for f in files})
            print(f"- {sha[:9]} ({'@' + login if login else author}){flag} {subject}  {{{', '.join(areas)}}}")
            # Drop trailers, and keep the body short
            body = "\n".join(l for l in body.splitlines() if l.strip() and not re.match(r"(Co-Authored-By|Signed-off-by):|\[ci skip\]|\* New translations", l, re.I))
            if body and not subject.startswith("New Crowdin"):
                for line in body[:600].splitlines():
                    print(f"    {line}")

    print("\n## GitHub generated notes (use for New Contributors and PR authors)")
    generated = run("gh", "api", f"repos/{REPO}/releases/generate-notes",
                    "-f", f"tag_name=v{version}", "-f", f"previous_tag_name={previous}",
                    "-f", "target_commitish=master", check=False)
    print(json.loads(generated)["body"] if generated else "unavailable")

    print("\n## Header banners of the previous release (copy the recurring ones)")
    body = run("gh", "release", "view", previous, "--repo", REPO, "--json", "body", "-q", ".body", check=False)
    print(re.split(r"^#", body.replace("\r", ""), maxsplit=1, flags=re.M)[0].strip() if body else "unavailable")


if __name__ == "__main__":
    main()
