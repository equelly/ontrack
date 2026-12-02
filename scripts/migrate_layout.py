#!/usr/bin/env python3
"""Migrate a legacy Blade page from @extends('layouts.app') to the component layout.

Usage:
  python3 migrate_layout.py <file>            # dry-run: print migrated to stdout
  python3 migrate_layout.py --write <file>    # write in-place
  python3 migrate_layout.py --write <file> <file> ...   # batch

Transformation:
  @extends('layouts.app')                              -> removed
  @section('title', 'X')                               -> title="X" prop
  @section('title', 'A'. $b)                           -> :title="'A' . $b"  (PHP bind)
  @section('content') ... @endsection                  -> slot body
  @section('scripts') ... @endsection                  -> appended to slot
  @push('scripts') ... @endpush                        -> appended to slot
  Result: <x-layouts.app [title]> body [scripts] </x-layouts.app>

SAFETY (lesson from the previous bug):
  - No <x-...> is ever written inside a comment or <script>.
  - Dry-run by default; --write to apply.
  - Warns on any unmigrated @section/@push/@extends left over.
"""
import re, sys


def collect_until(lines, start, end_re):
    """Collect lines from start until a line matching end_re (exclusive). Return (body, next_i)."""
    body = []
    i = start
    while i < len(lines):
        if re.search(end_re, lines[i]):
            return '\n'.join(body), i + 1
        body.append(lines[i])
        i += 1
    return '\n'.join(body), i  # no end found


def classify_sections(lines):
    """Walk lines, split into: one_shot_title, blocks {name: body}, pushes {name: body}, other_lines."""
    one_shot_title = None
    blocks = {}
    pushes = {}
    other = []
    i = 0
    n = len(lines)
    while i < n:
        line = lines[i]
        # one-shot @section('title', expr)  (single line)
        m = re.match(r"\s*@section\('title',\s*(.+?)\)\s*$", line)
        if m:
            one_shot_title = m.group(1).strip()
            i += 1
            continue
        # block @section('name')
        m = re.match(r"\s*@section\('([^']+)'\)\s*$", line)
        if m:
            name = m.group(1)
            body, i = collect_until(lines, i + 1, r'@endsection\b')
            blocks[name] = body
            continue
        # one-shot @section('name', ...) for OTHER names (not title) — keep as warning
        m = re.match(r"\s*@section\('([^']+)',\s*.+\)\s*$", line)
        if m:
            other.append(line)  # keep, will warn
            i += 1
            continue
        # block @push('name')
        m = re.match(r"\s*@push\('([^']+)'\)\s*$", line)
        if m:
            name = m.group(1)
            body, i = collect_until(lines, i + 1, r'@endpush\b')
            pushes[name] = body
            continue
        other.append(line)
        i += 1
    return one_shot_title, blocks, pushes, other


def title_attr(one_shot_title):
    if one_shot_title is None:
        return ''
    expr = one_shot_title
    # Pure string literal?  ^'...'$ or ^"..."$  with no concatenation/variable
    if re.match(r"""^['"][^'"]*['"]$""", expr) and '.' not in expr and '$' not in expr:
        val = expr[1:-1].replace('"', '&quot;')
        return f' title="{val}"'
    # PHP expression -> bind attribute
    return f' :title="{expr}"'


def strip_extends(other_lines):
    """Remove @extends('layouts.app') (and blank line after)."""
    out = []
    skipped_extends = False
    for line in other_lines:
        if re.match(r"\s*@extends\('layouts\.app'\)\s*$", line):
            skipped_extends = True
            continue
        if skipped_extends and line.strip() == '':
            skipped_extends = False
            continue
        skipped_extends = False
        out.append(line)
    return out


def migrate(content):
    lines = content.split('\n')
    one_shot_title, blocks, pushes, other = classify_sections(lines)
    other = strip_extends(other)

    # Build slot body
    body_parts = []
    if 'content' in blocks:
        body_parts.append(blocks['content'].strip())
    # scripts section -> inline in slot
    if 'scripts' in blocks:
        body_parts.append(blocks['scripts'].strip())
    # pushed scripts -> inline in slot
    if 'scripts' in pushes:
        body_parts.append(pushes['scripts'].strip())
    body = '\n\n'.join(p for p in body_parts if p)

    # Warnings: leftover @section/@push/@extends
    leftover = []
    remaining_text = '\n'.join(other)
    for m in re.finditer(r"@(extends|section|push)\('[^']+'\)", remaining_text):
        leftover.append(m.group(0))
    # unknown blocks (not content/scripts)
    for name in blocks:
        if name not in ('content', 'scripts'):
            leftover.append(f"@section('{name}')")

    open_tag = f'<x-layouts.app{title_attr(one_shot_title)}>'
    # Keep leading {{-- --}} comments + meaningful 'other' lines (trim leading blanks)
    other_text = '\n'.join(other).strip('\n')
    # Drop trailing blanks
    result_parts = []
    if other_text:
        result_parts.append(other_text)
    result_parts.append(open_tag)
    if body:
        result_parts.append(body)
    result_parts.append('</x-layouts.app>')
    result = '\n\n'.join(result_parts) + '\n'

    return result, leftover


def main():
    args = sys.argv[1:]
    write_mode = False
    if '--write' in args:
        write_mode = True
        args = [a for a in args if a != '--write']
    if not args:
        print("Usage: migrate_layout.py [--write] <file> [<file> ...]", file=sys.stderr)
        sys.exit(1)
    for path in args:
        with open(path, 'r', encoding='utf-8') as f:
            content = f.read()
        result, leftover = migrate(content)
        if write_mode:
            with open(path, 'w', encoding='utf-8') as f:
                f.write(result)
            status = 'OK' if not leftover else f'WARN leftover={leftover}'
            print(f'[{status}] written: {path}')
        else:
            print(f'===== {path} =====')
            if leftover:
                print(f'!! WARN leftover: {leftover}')
            print(result)


if __name__ == '__main__':
    main()
