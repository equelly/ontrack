#!/usr/bin/env python3
"""Генерация PDF-заглушек для блока 6 лендинга SiMqa.

Создаёт 3 одностраничных PDF с текстом "Документ в подготовке" —
чтобы ссылки в лендинге не вели в 404 до подготовки настоящих документов.

Шрифт: DejaVuSans (с кириллицей) — системный, гарантированно есть.
Выход: /home/z/my-project/ontrack/public/docs/{user-manual,admin-manual,rostpatent-2026692706}.pdf
"""
import os
from reportlab.lib.pagesizes import A4
from reportlab.lib.units import mm
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.lib.colors import HexColor
from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer
from reportlab.lib.styles import ParagraphStyle
from reportlab.lib.enums import TA_CENTER

OUT_DIR = "/home/z/my-project/ontrack/public/docs"
FONT_REG = "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"
FONT_BOLD = "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf"

pdfmetrics.registerFont(TTFont("DejaVu", FONT_REG))
pdfmetrics.registerFont(TTFont("DejaVu-Bold", FONT_BOLD))

INDIGO = HexColor("#4f46e5")
SLATE = HexColor("#1e293b")
MUTED = HexColor("#64748b")
AMBER = HexColor("#b45309")

DOCS = [
    {
        "file": "user-manual.pdf",
        "title": "Руководство пользователя",
        "subtitle": "SiMqa — программная экосистема управления горнотранспортным комплексом",
    },
    {
        "file": "admin-manual.pdf",
        "title": "Руководство администратора и инструкция по развёртыванию",
        "subtitle": "SiMqa — On-Premise развёртывание, настройка, эксплуатация",
    },
    {
        "file": "rostpatent-2026692706.pdf",
        "title": "Свидетельство о государственной регистрации программы для ЭВМ № 2026692706",
        "subtitle": "Роспатент — подтверждающий документ",
    },
]


def build(path, title, subtitle):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    doc = SimpleDocTemplate(
        path, pagesize=A4,
        leftMargin=25*mm, rightMargin=25*mm, topMargin=30*mm, bottomMargin=25*mm,
        title=f"SiMqa — {title}", author="Пустоселов Андрей Павлович",
    )
    h1 = ParagraphStyle("h1", fontName="DejaVu-Bold", fontSize=28, leading=34,
                        textColor=INDIGO, alignment=TA_CENTER, spaceAfter=8)
    h2 = ParagraphStyle("h2", fontName="DejaVu", fontSize=12, leading=16,
                        textColor=MUTED, alignment=TA_CENTER, spaceAfter=6)
    badge = ParagraphStyle("badge", fontName="DejaVu-Bold", fontSize=16, leading=22,
                           textColor=AMBER, alignment=TA_CENTER, spaceAfter=18)
    body = ParagraphStyle("body", fontName="DejaVu", fontSize=11, leading=16,
                          textColor=SLATE, alignment=TA_CENTER)
    foot = ParagraphStyle("foot", fontName="DejaVu", fontSize=9, leading=13,
                          textColor=MUTED, alignment=TA_CENTER)

    story = [
        Spacer(1, 45*mm),
        Paragraph("SiMqa", h1),
        Spacer(1, 6*mm),
        Paragraph(title, h2),
        Paragraph(subtitle, h2),
        Spacer(1, 25*mm),
        Paragraph("Документ в подготовке", badge),
        Paragraph("Полная версия документа будет доступна в ближайшее время.", body),
        Spacer(1, 6*mm),
        Paragraph("По вопросам приобретения и пилотного тестирования — контакты на ознакомительной странице.", body),
        Spacer(1, 60*mm),
        Paragraph("Правообладатель: Пустоселов Андрей Павлович · г. Губкин, Белгородская область, РФ", foot),
        Paragraph("Свидетельство Роспатент № 2026692706", foot),
    ]
    doc.build(story)
    print(f"✓ {os.path.basename(path)}  ({os.path.getsize(path)} bytes)")


def main():
    os.makedirs(OUT_DIR, exist_ok=True)
    for d in DOCS:
        build(os.path.join(OUT_DIR, d["file"]), d["title"], d["subtitle"])
    print(f"\nГотово: {len(DOCS)} PDF в {OUT_DIR}")


if __name__ == "__main__":
    main()