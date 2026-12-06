#!/usr/bin/env python3
"""
Скрипт: проставить wire:target всем wire:loading-директивам в blade,
чтобы лоадер срабатывал ТОЛЬКО на действие своей кнопки (Livewire 3:
без wire:target директива срабатывает на ЛЮБОЙ запрос компонента —
Echo-refresh/poll/чужой клик — и все кнопки разом «загружаются»).

Правила:
  1. wire:loading* внутри <button wire:click="EXPR">      → wire:target="EXPR"
  2. wire:loading* внутри <form wire:submit="EXPR"> …
     (кнопка-сабмит без своего wire:click)                → wire:target="EXPR"
  3. wire:loading* без контекста → печать в UNHANDLED для ручной правки.

EXPR копируется дословно (включая {{ $id }} и параметры) — Livewire 3
сравнивает method+params, поэтому для кнопок в строках таблиц
загорается только нажатая строка.
"""
import re
from pathlib import Path

VIEWS = Path('resources/views')

TAG_RE = re.compile(r'<(/?)([a-zA-Z][a-zA-Z0-9-]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>', re.S)
LOADING_ATTR_RE = re.compile(r'wire:loading(?:\.[a-zA-Z0-9_]+)*(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'))?')
CLICK_RE = re.compile(r'wire:click(?:\.[a-z]+)*\s*=\s*"([^"]*)"')
SUBMIT_RE = re.compile(r'wire:submit(?:\.[a-z]+)*\s*=\s*"([^"]*)"')

changed_files, unhandled, total_inserted = [], [], 0

for blade in sorted(VIEWS.rglob('*.blade.php')):
    src = blade.read_text()
    if 'wire:loading' not in src:
        continue

    result, last, stack = [], 0, []
    for m in TAG_RE.finditer(src):
        result.append(src[last:m.start()])  # текст между тегами
        last = m.end()

        closing, name, attrs = m.group(1), m.group(2), m.group(3)
        tag = m.group(0)

        if closing:
            if name in ('button', 'form') and stack:
                stack.pop()
            result.append(tag)
            continue

        if name == 'button':
            cm = CLICK_RE.search(attrs)
            stack.append(('button', cm.group(1) if cm else None))
        elif name == 'form':
            sm = SUBMIT_RE.search(attrs)
            stack.append(('form', sm.group(1) if sm else None))

        # Ищем wire:loading* в этом теге; wire:target уже есть — пропускаем
        if LOADING_ATTR_RE.search(attrs) and 'wire:target' not in attrs:
            # сначала собственный wire:click тега (кликабельные <span>/<a>)
            own = CLICK_RE.search(attrs)
            expr = own.group(1) if own else None
            if expr is None:
                for _kind, e in reversed(stack):
                    if e is not None:
                        expr = e
                        break
            if expr is not None:
                quote = "'" if '"' in expr else '"'
                # Вставляем ПЕРЕД первой wire:loading-директивой в теге
                # (ведущий пробел уже есть в attrs[:start], хвостовой — наш)
                lm = LOADING_ATTR_RE.search(attrs)
                new_attrs = attrs[:lm.start()] + f'wire:target={quote}{expr}{quote} ' + attrs[lm.start():]
                result.append(f'<{name}{new_attrs}>')
                total_inserted += 1
                continue
            line = src[:m.start()].count('\n') + 1
            unhandled.append(f'{blade}:{line} <{name} {attrs[:80]}>')

        result.append(tag)

    result.append(src[last:])
    new_src = ''.join(result)
    if new_src != src:
        blade.write_text(new_src)
        changed_files.append(str(blade))

print(f'Файлов изменено: {len(changed_files)}')
for f in changed_files:
    print('  ', f)
print(f'Вставлено wire:target: {total_inserted}')
if unhandled:
    print('БЕЗ КОНТЕКСТА (вручную!):')
    for u in unhandled:
        print('  ', u)
