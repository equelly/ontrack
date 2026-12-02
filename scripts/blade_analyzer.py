#!/usr/bin/env python3
"""Blade syntax analyzer: mimics Blade's block-directive compilation to find
unclosed @if/@auth/@can/@once/@php/@section/@foreach/@forelse/@verbatim/...
which are the ONLY things that produce PHP's
  'syntax error, unexpected end of file, expecting elseif/else/endif'.

Handles:
  - @verbatim ... @endverbatim stripping (so @ inside JS/comments is ignored)
  - one-shot @php($x = ...) vs block @php ... @endphp
  - one-shot @section('x','y') vs block @section('x') ... @endsection
  - one-shot @push('x','y') vs block @push('x') ... @endpush
  - @empty inside @forelse (mid-marker, not a standalone block)
  - unknown @word with a matching @endword -> custom block
  - stack-based NESTING (catches mis-nesting that count-based grep misses)
"""
import os, re, sys

ROOT = sys.argv[1] if len(sys.argv) > 1 else '/home/z/my-project/ontrack/resources/views'

BLOCK = {
    'if': 'endif', 'unless': 'endunless', 'isset': 'endisset', 'empty': 'endempty',
    'auth': 'endauth', 'guest': 'endguest', 'can': 'endcan', 'cannot': 'endcannot',
    'canany': 'endcanany', 'env': 'endenv', 'production': 'endproduction',
    'error': 'enderror', 'hasSection': 'endhasSection', 'hasSlot': 'endhasSlot',
    'once': 'endonce', 'php': 'endphp', 'section': 'endsection', 'push': 'endpush',
    'prepend': 'endprepend', 'foreach': 'endforeach', 'forelse': 'endforelse',
    'while': 'endwhile', 'for': 'endfor', 'switch': 'endswitch', 'verbatim': 'endverbatim',
}
CLOSE_TO_OPEN = {v: k for k, v in BLOCK.items()}

ONE_SHOT = {
    'include', 'includeIf', 'includeWhen', 'includeFirst', 'each', 'yield', 'stack',
    'json', 'class', 'style', 'props', 'csrf', 'method', 'dd', 'dump', 'vite',
    'checked', 'selected', 'disabled', 'extends', 'set', 'component', 'slot',
    'livewire', 'livewireStyles', 'livewireScripts', 'livewireScriptConfig',
    'entangle', 'break', 'continue', 'else', 'elseif', 'case', 'default',
    'triangle', 'query', 'stacks', 'error',  # @error handled as block separately
}


def line_of_offset(s, off):
    return s.count('\n', 0, off) + 1


def find_matching_paren(s, start):
    """s[start] == '('. Return index of matching ')' (handling strings), or -1."""
    depth = 0
    i = start
    n = len(s)
    while i < n:
        c = s[i]
        if c == '(':
            depth += 1
        elif c == ')':
            depth -= 1
            if depth == 0:
                return i
        elif c in '"\'':
            q = c
            i += 1
            while i < n and s[i] != q:
                if s[i] == '\\':
                    i += 1
                i += 1
        i += 1
    return -1


def analyze(path):
    with open(path, 'r', encoding='utf-8') as f:
        content = f.read()

    # Strip @verbatim ... @endverbatim (multiline). Preserve newlines for line numbers.
    def vm_repl(m):
        return '@verbatim@endverbatim' + '\n' * m.group(1).count('\n')
    stripped = re.sub(r'@verbatim\b(.*?)@endverbatim\b', vm_repl, content, flags=re.DOTALL)

    # Also strip Blade comments {{-- ... --}}
    stripped = re.sub(r'\{\{--.*?--\}\}', lambda m: '\n' * m.group(0).count('\n'), stripped, flags=re.DOTALL)

    stack = []  # list of (directive, line)
    issues = []

    # Find all @word tokens in stripped content
    for m in re.finditer(r'@([a-zA-Z][a-zA-Z]*)', stripped):
        word = m.group(1)
        col = m.end()  # offset right after @word
        lineno = line_of_offset(stripped, m.start())

        # Skip whitespace after @word to see if '(' follows
        j = col
        while j < len(stripped) and stripped[j] in ' \t':
            j += 1
        has_paren = j < len(stripped) and stripped[j] == '('
        args = ''
        if has_paren:
            close = find_matching_paren(stripped, j)
            if close > 0:
                args = stripped[j + 1:close]

        if word == 'verbatim' or word == 'endverbatim':
            continue

        if word in CLOSE_TO_OPEN:  # it's a closer like @endif
            expected = CLOSE_TO_OPEN[word]
            if stack:
                top = stack[-1]
                # allow @empty to close nothing special; @endswitch closes switch
                if top[0] == expected or (word == 'endempty' and top[0] == 'empty'):
                    stack.pop()
                else:
                    issues.append(
                        f'L{lineno}: @{word} — expected to close @{expected}, '
                        f'but top of stack is @{top[0]} opened at L{top[1]} (mis-nested)')
                    # try to pop the matching one deeper
                    for k in range(len(stack) - 1, -1, -1):
                        if stack[k][0] == expected:
                            del stack[k:]
                            break
            else:
                issues.append(f'L{lineno}: @{word} with no matching opener')
            continue

        if word in BLOCK:  # opener
            is_one_shot = False
            if has_paren:
                if word == 'php':
                    is_one_shot = True  # @php(...) always one-shot
                elif word in ('section', 'push', 'prepend'):
                    if ',' in args:
                        is_one_shot = True
                # @error, @env, @can, etc. always block even with args

            if is_one_shot:
                continue

            # @empty inside @forelse is a mid-marker, not a block opener
            if word == 'empty' and stack and stack[-1][0] == 'forelse':
                continue

            stack.append((word, lineno))
            continue

        if word in ONE_SHOT:
            continue

        # Unknown directive: check if @endword exists anywhere -> custom block
        end_word = 'end' + word
        if re.search(r'@' + end_word + r'\b', stripped):
            stack.append(('custom:' + word, lineno))
        # else: treat as one-shot (unknown, no closer)

    for word, lineno in stack:
        if word.startswith('custom:'):
            real = word[7:]
            issues.append(f'L{lineno}: @{real} unclosed (expecting @end{real})')
        else:
            issues.append(f'L{lineno}: @{word} unclosed (expecting @{BLOCK[word]})')

    # === <x-...> component tags inside JS/HTML comments ===
    # Blade compiles <x-...> component tags BEFORE JS runs, so a <x-layouts.app>
    # inside a `//` comment or <!-- --> is treated as a real opening tag and
    # expects a matching </x-layouts.app> — unclosed → "expecting endif".
    # (Blade comments {{-- --}} ARE stripped first, so those are safe.)
    in_html_comment = False
    for lineno, line in enumerate(content.split('\n'), 1):
        if '<!--' in line:
            in_html_comment = True
        for m in re.finditer(r'<x-[a-zA-Z]', line):
            pos = m.start()
            before = line[:pos]
            idx = before.find('//')
            is_js_comment = idx >= 0 and before[:idx].count('"') % 2 == 0 and before[:idx].count("'") % 2 == 0
            stripped_line = line.strip()
            is_full_comment = stripped_line.startswith('//') or stripped_line.startswith('*')
            if is_js_comment or is_full_comment or in_html_comment:
                issues.append(
                    f'L{lineno}: <x-...> inside comment — Blade compiles component tags '
                    f'even inside JS/HTML comments (causes "expecting endif"). '
                    f'Remove the <x-...> reference or wrap in @verbatim/@endverbatim.')
                break
        if '-->' in line:
            in_html_comment = False

    return issues


def main():
    results = {}
    total = 0
    for dirpath, _, filenames in os.walk(ROOT):
        for fn in sorted(filenames):
            if fn.endswith('.blade.php'):
                total += 1
                path = os.path.join(dirpath, fn)
                try:
                    issues = analyze(path)
                except Exception as e:
                    issues = [f'ANALYZER ERROR: {e}']
                if issues:
                    results[path] = issues

    print(f'Scanned {total} blade files in {ROOT}')
    if not results:
        print('RESULT: ALL blade files balanced. No unclosed block directives.')
        print('=> None of these files can produce "expecting elseif/else/endif".')
        return 0
    print(f'RESULT: {len(results)} file(s) with issues:')
    for path, issues in results.items():
        rel = path.replace(ROOT + '/', '')
        print(f'\n=== {rel} ===')
        for i in issues:
            print(f'  {i}')
    return 1


if __name__ == '__main__':
    sys.exit(main())
