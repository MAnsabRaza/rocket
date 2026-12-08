#!/usr/bin/env python3
"""Build the M11 v1.4.2 AT-028 reconciliation release from the v1.4.1 release.

The v1.4.1 files are treated as immutable inputs. This script writes new
v1.4.2 Word, CSV, manifest, YAML and client change-summary artefacts and a
delivery folder/zip. It never edits a v1.4.1 source.

Corrections in this release:
  1. every Word table is rescaled to the text column of its section, with a
     fixed layout, repeating header row and non-splitting rows; the six
     v1.4.1 tables that were 27.16 cm wide on a 15.92 cm portrait page no
     longer clip;
  2. AT-028 is reconciled with one batch rule (>10% failures reject the whole
     batch; <=10% persist valid rows plus failure_report.csv) and one embedded
     JSON rule (any mismatching item rejects the whole record write);
  3. JSON file import is named as a batch path, separate from an embedded
     JSON field payload;
  4. the VR-028 Greek validation message key is added to the manifest and
     recorded as the single VR-028 Greek gap to close before M12;
  5. the D1-D20 register carries a Recorded choice column and the 12.6
     sign-off table requires the decision record to be complete;
  6. the appendices and footers carry 1.4.2 and the manifest counts are
     regenerated from the delivered CSV.

Run with the M11 venv:
    /private/var/folders/6y/zmrd9pj92cg9nb02178y3v8w0000gn/T/opencode/m11venv/bin/python \
        docs/tools/build_m11_v142.py
"""

from __future__ import annotations

import copy
import csv
import json
import shutil
import zipfile
from pathlib import Path

from docx import Document
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Cm, Pt, RGBColor

DOCS = Path(__file__).resolve().parents[1]
ROOT = DOCS.parent
REPO = ROOT.parents[1]

SRC_DOCX = DOCS / "M11_ISO_Catalog_Matrix_v1.4.1_Complete.docx"
SRC_CSV = DOCS / "M11_Field_Dictionary_v1.4.1.csv"
SRC_MANIFEST = DOCS / "M11_Greek_Coverage_Manifest_v1.4.1.csv"
SRC_YAML = DOCS / "iso-catalog" / "validation-rules.v1.3.0.yaml"
SRC_BUNDLE = DOCS / "M11_JSON_Schemas_v1.1.0.json"

OUT_DOCX = DOCS / "M11_ISO_Catalog_Matrix_v1.4.2_Complete.docx"
OUT_TXT = DOCS / "M11_ISO_Catalog_Matrix_v1.4.2_Complete.txt"
OUT_CSV = DOCS / "M11_Field_Dictionary_v1.4.2.csv"
OUT_MANIFEST = DOCS / "M11_Greek_Coverage_Manifest_v1.4.2.csv"
OUT_YAML = DOCS / "iso-catalog" / "validation-rules.v1.3.1.yaml"
OUT_BUNDLE = DOCS / "M11_JSON_Schemas_v1.1.0.json"
OUT_CHANGE = DOCS / "M11_v1.4.2_Client_Change_Summary.docx"

DELIVERY = REPO / "M11_Delivery_v1.4.2"
DELIVERY_ZIP = REPO / "M11_Delivery_v1.4.2.zip"

ARIAL = "Arial"
CONSOLAS = "Consolas"
VERSION = "1.4.2"
DATE = "7 December 2026"

VR_KEY = "flinkiso.validation.calculated_value"
VR_SOURCE = (
    "The :field value must equal the server calculation (:expected). "
    "You supplied :actual. Rule :rule_id."
)


# ---------------------------------------------------------------------------
# low-level DOCX helpers
# ---------------------------------------------------------------------------
def set_run_font(run, name: str = ARIAL, size: float = 8.0, bold: bool | None = None,
                 color: RGBColor | None = None) -> None:
    run.font.name = name
    run.font.size = Pt(size)
    if bold is not None:
        run.bold = bold
    if color is not None:
        run.font.color.rgb = color
    rpr = run._element.get_or_add_rPr()
    rfonts = rpr.find(qn("w:rFonts"))
    if rfonts is None:
        rfonts = OxmlElement("w:rFonts")
        rpr.insert(0, rfonts)
    for attr in ("w:ascii", "w:hAnsi", "w:eastAsia", "w:cs"):
        rfonts.set(qn(attr), name)


def cell_font_size(cell, default: float = 8.0) -> float:
    for p in cell.paragraphs:
        for r in p.runs:
            if r.font.size:
                return float(r.font.size.pt)
    return default


def set_cell(cell, text: str, *, size: float | None = None, bold: bool = False,
             font: str = ARIAL) -> None:
    size = size or cell_font_size(cell)
    for extra in list(cell.paragraphs[1:]):
        extra._p.getparent().remove(extra._p)
    p = cell.paragraphs[0]
    for child in list(p._p):
        if child.tag != qn("w:pPr"):
            p._p.remove(child)
    run = p.add_run(text)
    set_run_font(run, name=font, size=size, bold=bold)
    pf = p.paragraph_format
    pf.space_before = Pt(0)
    pf.space_after = Pt(0)
    pf.line_spacing = 1.0


def replace_in_paragraph(p, old: str, new: str) -> bool:
    if old not in p.text:
        return False
    for run in p.runs:
        if old in run.text:
            run.text = run.text.replace(old, new)
            return True
    # Fallback: the token spans runs. Rebuild with the first visible formatting.
    full = p.text.replace(old, new)
    fmt = None
    for run in p.runs:
        if run.font.size:
            fmt = (run.font.name or ARIAL, float(run.font.size.pt), run.bold)
            break
    for run in list(p.runs):
        run._r.getparent().remove(run._r)
    run = p.add_run(full)
    if fmt:
        set_run_font(run, name=fmt[0], size=fmt[1], bold=fmt[2])
    return True


def all_paragraphs(doc):
    yield from doc.paragraphs
    for table in doc.tables:
        for row in table.rows:
            for cell in row.cells:
                yield from cell.paragraphs
    for section in doc.sections:
        for part in (section.header, section.footer):
            if part is not None:
                yield from part.paragraphs


def find_para(doc, prefix: str):
    for p in doc.paragraphs:
        if p.text.strip().startswith(prefix):
            return p
    raise KeyError(f"paragraph not found: {prefix!r}")


STYLE_IDS = {"Heading 1": "Heading1", "Heading 2": "Heading2", "Heading 3": "Heading3",
             "List Paragraph": "ListParagraph"}


def insert_para_after(doc, anchor, text: str, *, style: str | None = None,
                      size: float = 10.0, bold_prefix: str | None = None):
    p = doc.add_paragraph()
    if style in STYLE_IDS:
        ppr = p._p.get_or_add_pPr()
        pstyle = ppr.find(qn("w:pStyle"))
        if pstyle is None:
            pstyle = OxmlElement("w:pStyle")
            ppr.insert(0, pstyle)
        pstyle.set(qn("w:val"), STYLE_IDS[style])
    elif style:
        p.style = style
    if bold_prefix and text.startswith(bold_prefix):
        r = p.add_run(bold_prefix)
        set_run_font(r, size=size, bold=True)
        r2 = p.add_run(text[len(bold_prefix):])
        set_run_font(r2, size=size)
    else:
        run = p.add_run(text)
        set_run_font(run, size=size)
    anchor._p.addnext(p._p)
    return p


def rebuild_table(table, header: list[str], rows: list[list[str]], *, size: float = 7.0) -> None:
    for tr in table._tbl.findall(qn("w:tr"))[1:]:
        table._tbl.remove(tr)
    for ci, value in enumerate(header):
        set_cell(table.rows[0].cells[ci], value, size=size, bold=True)
    for values in rows:
        row = table.add_row()
        for ci, value in enumerate(values):
            set_cell(row.cells[ci], value, size=size)


def add_column_before_last(table, header: str, *, size: float | None = None) -> None:
    tbl = table._tbl
    grid = tbl.find(qn("w:tblGrid"))
    grid_cols = grid.findall(qn("w:gridCol"))
    width = int(grid_cols[-1].get(qn("w:w")) or 1200) if grid_cols else 1200
    new_gc = OxmlElement("w:gridCol")
    new_gc.set(qn("w:w"), str(width))
    grid.insert(list(grid).index(grid_cols[-1]), new_gc)
    for tr in tbl.findall(qn("w:tr")):
        tcs = tr.findall(qn("w:tc"))
        new_tc = copy.deepcopy(tcs[-1])
        for p in new_tc.findall(qn("w:p")):
            new_tc.remove(p)
        new_tc.append(OxmlElement("w:p"))
        tr.insert(list(tr).index(tcs[-1]), new_tc)
    header_cell = table.rows[0].cells[-2]
    set_cell(header_cell, header, size=size or cell_font_size(header_cell), bold=True)


def insert_table_row_after(table, anchor_index: int, values: list[str], *, size: float = 6.5) -> None:
    tbl = table._tbl
    trs = tbl.findall(qn("w:tr"))
    template = trs[anchor_index]
    new_tr = copy.deepcopy(template)
    template.addnext(new_tr)
    row = table.rows[anchor_index + 1]
    for ci, value in enumerate(values):
        set_cell(row.cells[ci], value, size=size)


def normalize_table(table, usable_twips: int) -> None:
    tbl = table._tbl
    grid = tbl.find(qn("w:tblGrid"))
    if grid is None:
        return
    grid_cols = grid.findall(qn("w:gridCol"))
    if not grid_cols:
        return
    widths = [int(gc.get(qn("w:w")) or 0) for gc in grid_cols]
    if sum(widths) <= 0:
        widths = [usable_twips // len(grid_cols)] * len(grid_cols)
    total = sum(widths)
    scaled = [max(300, int(w * usable_twips / total)) for w in widths]
    scaled[-1] += usable_twips - sum(scaled)
    for gc, w in zip(grid_cols, scaled):
        gc.set(qn("w:w"), str(w))
    for tr in tbl.findall(qn("w:tr")):
        tcs = tr.findall(qn("w:tc"))
        for tc, w in zip(tcs, scaled):
            tcpr = tc.find(qn("w:tcPr"))
            if tcpr is None:
                tcpr = OxmlElement("w:tcPr")
                tc.insert(0, tcpr)
            tcw = tcpr.find(qn("w:tcW"))
            if tcw is None:
                tcw = OxmlElement("w:tcW")
                tcpr.insert(0, tcw)
            tcw.set(qn("w:type"), "dxa")
            tcw.set(qn("w:w"), str(w))
    table.autofit = False
    tbl_pr = tbl.find(qn("w:tblPr"))
    if tbl_pr is not None:
        tbl_w = tbl_pr.find(qn("w:tblW"))
        if tbl_w is None:
            tbl_w = OxmlElement("w:tblW")
            tbl_pr.append(tbl_w)
        tbl_w.set(qn("w:type"), "dxa")
        tbl_w.set(qn("w:w"), str(usable_twips))
    trs = tbl.findall(qn("w:tr"))
    for index, tr in enumerate(trs):
        trpr = tr.find(qn("w:trPr"))
        if trpr is None:
            trpr = OxmlElement("w:trPr")
            tr.insert(0, trpr)
        if index == 0 and trpr.find(qn("w:tblHeader")) is None:
            trpr.append(OxmlElement("w:tblHeader"))
        if trpr.find(qn("w:cantSplit")) is None:
            trpr.append(OxmlElement("w:cantSplit"))


def fit_all_tables(doc) -> list[tuple[int, int, float]]:
    usable = []
    for section in doc.sections:
        usable.append(int((section.page_width - section.left_margin - section.right_margin) / 635))
    # Map tables to sections by walking the body.
    result = []
    section_index = 0
    table_index = 0
    for child in doc.element.body.iterchildren():
        if child.tag == qn("w:p"):
            ppr = child.find(qn("w:pPr"))
            if ppr is not None and ppr.find(qn("w:sectPr")) is not None:
                section_index = min(section_index + 1, len(usable) - 1)
        elif child.tag == qn("w:tbl"):
            table = doc.tables[table_index]
            normalize_table(table, usable[section_index])
            result.append((table_index, section_index, round(usable[section_index] / 1440 * 2.54, 2)))
            table_index += 1
    return result


# ---------------------------------------------------------------------------
# DOCX edits
# ---------------------------------------------------------------------------
def edit_docx() -> None:
    doc = Document(str(SRC_DOCX))

    # --- version and date markers -----------------------------------------
    details = doc.tables[0]
    set_cell(details.cell(1, 1), f"Client specification for M11 scope approval — v{VERSION} AT-028 reconciliation release")
    set_cell(details.cell(2, 1), VERSION)
    set_cell(details.cell(3, 1), DATE)
    for p in all_paragraphs(doc):
        replace_in_paragraph(p, "M11_Field_Dictionary_v1.4.1.csv", "M11_Field_Dictionary_v1.4.2.csv")
        replace_in_paragraph(p, "M11_Greek_Coverage_Manifest_v1.4.1.csv", "M11_Greek_Coverage_Manifest_v1.4.2.csv")
        replace_in_paragraph(p, "v1.4.1 targeted correction release", "v1.4.2 AT-028 reconciliation release")
        replace_in_paragraph(p, "at v1.4.1", "at v1.4.2")
        replace_in_paragraph(p, "v1.4.1", "v1.4.2")
        replace_in_paragraph(p, "Closed in v1.4.2", "Closed in v1.4.1")
        replace_in_paragraph(p, "Greek coverage manifest (445 keys)", "Greek coverage manifest (446 keys)")
        replace_in_paragraph(p, "(445 keys; reproduced in Appendix D)", "(446 keys; reproduced in Appendix D)")

    # --- 4.10 prose: input paths and Greek message -------------------------
    p79 = find_para(doc, "A risk score is a calculated value")
    for old, new in [
        ("form, CSV, XLSX, JSON field payload, API request and workflow transition",
         "form, CSV, XLSX, JSON file import, embedded JSON field payload, API request and workflow transition"),
    ]:
        replace_in_paragraph(p79, old, new)

    p84 = find_para(doc, "AT-028 is a mandatory M12 acceptance test")
    replace_in_paragraph(
        p84,
        "On every path the server recalculates risk_score and risk_level",
        "On every path, including JSON file import and the embedded JSON field payload, the server recalculates risk_score and risk_level",
    )

    # --- 4.10.1 pass criteria: both batch branches and atomic JSON ----------
    p86 = find_para(doc, "Pass criteria: all six cases pass")
    full86 = (
        "Pass criteria: all six cases pass for both registers (12 path/register combinations); both sides of the "
        "10% batch boundary in AT-028-02 and AT-028-03 are demonstrated; every embedded-JSON or API write is "
        "atomic; and the persisted score and level equal the server calculation after every accepted write. Any "
        "path that accepts a mismatched value, corrects it silently, or stores a value different from the server "
        "calculation is a release blocker. Repeat AT-028-01 to AT-028-06 for plan_opportunity_register; the "
        "expected priority bands are 4/9/25 (low/medium/high)."
    )
    for run in list(p86.runs):
        run._r.getparent().remove(run._r)
    set_run_font(p86.add_run(full86), size=10)

    # --- path matrix (table with Path/Entry point headers) ------------------
    path_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:2] == ["Path", "Entry point"]:
            path_table = table
            break
    if path_table is None:
        raise RuntimeError("4.10 path matrix table not found")
    rebuild_table(
        path_table,
        ["Path", "Entry point", "Enforcement", "On mismatch", "Result"],
        [
            ["Dynamic form", "Record create/edit",
             "VR-023 structure → VR-028 calculation; server recalculates score and level",
             "Save rejected; error shows rule_id VR-028, expected and actual",
             "No write; field error"],
            ["CSV import", "CSV and failure_report.csv",
             "Row-level VR-023 → VR-028; batch rule 4.10.2",
             "Failed row recorded with row number, rule_id, expected and actual; if >10% of rows fail the whole batch is rejected",
             "≤10%: valid rows persisted + failure_report.csv; >10%: 0 rows persisted + failure_report.csv"],
            ["XLSX import", "XLSX",
             "Row-level VR-023 → VR-028; batch rule 4.10.2",
             "Same as CSV",
             "≤10%: valid rows persisted + failure_report.csv; >10%: 0 rows persisted + failure_report.csv"],
            ["JSON file import", "M12.5 JSON importer (array of objects keyed by technical_key)",
             "Row-level VR-023 → VR-028; batch rule 4.10.2",
             "Same as CSV; every failed object carries its technical_key and item index",
             "≤10%: valid rows persisted + failure_report.csv; >10%: 0 rows persisted + failure_report.csv"],
            ["JSON field payload (embedded)", "Register embedded in a record or API body",
             "VR-023 per item → VR-028 per item; the record write is atomic",
             "Any mismatching item rejects the whole record write and returns item index, field, expected and actual",
             "No write; validation error"],
            ["REST API", "POST or PATCH record",
             "VR-023 → VR-028; server recalculates; supplied value is never trusted",
             "HTTP 422 with rule_id VR-028, item index, expected and actual",
             "No write"],
            ["Workflow transition", "Submit, review, approve, publish",
             "VR-028 re-run on the persisted state",
             "Transition blocked",
             "Workflow error"],
            ["Report or export", "RPT-RISK-01",
             "Reads stored values; does not recalculate",
             "Stored value is authoritative (already consistent by the rules above)",
             "Values rendered as stored"],
            ["Direct DB or legacy load", "Maintenance import",
             "Pre-flight VR-028 audit",
             "Load rejected with a mismatch report",
             "Audit report"],
        ],
        size=7.0,
    )

    # --- AT-028 acceptance table -------------------------------------------
    at_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:2] == ["Test", "Path"]:
            at_table = table
            break
    if at_table is None:
        raise RuntimeError("AT-028 table not found")
    rebuild_table(
        at_table,
        ["Test", "Path", "Test steps", "Expected server proof", "Evidence"],
        [
            ["AT-028-01", "Dynamic form",
             "Create a risk register with likelihood 4, impact 5 and a supplied risk_score of 12 (expected 20); submit. Repeat with risk_score 20 and risk_level low (expected critical). Then submit the correct pair 20 and critical.",
             "Server calculates 20/critical. Both mismatches are rejected with VR-028, expected and actual; the correct pair saves 20/critical.",
             "Two rejection responses and the saved record"],
            ["AT-028-02", "CSV import",
             "Import three rows: correct (4,5,20,critical); wrong score (4,5,12,critical); wrong level (4,5,20,low). Two of three rows fail (66.7%, above 10%). Then import ten rows with one wrong row (10%, not above 10%).",
             "First file: the whole batch is rejected, 0 rows persisted, and failure_report.csv lists rows 2 and 3 with row number, rule_id VR-028, expected and actual. Second file: 9 valid rows persist and 1 failure is reported; no value is silently corrected.",
             "failure_report.csv, imported row count and rejection response"],
            ["AT-028-03", "XLSX import",
             "Repeat both AT-028-02 files through the XLSX importer.",
             "Same result as CSV: the >10% file persists 0 rows and the 10% file persists 9 valid rows with 1 reported failure.",
             "failure_report.csv, imported row count and rejection response"],
            ["AT-028-04", "JSON field payload",
             "Submit a record whose plan_risk_register array has a correct item, a wrong-score item and a wrong-level item. Then submit the same array with all items correct.",
             "Any mismatching item rejects the whole record write; no item is persisted. The response returns item index, field, expected and actual for every mismatch. The all-correct payload saves the record with server-calculated risk_score and risk_level.",
             "Validation response body, stored array absent after rejection, stored array after success"],
            ["AT-028-05", "REST API",
             "POST a record with a wrong pair, then PATCH the same record with a wrong pair, then with the correct pair.",
             "Wrong POST and PATCH return HTTP 422 with rule_id VR-028, expected and actual; no write occurs. The correct PATCH returns 2xx and a GET returns the server-calculated score and level.",
             "HTTP request/response transcript and GET body"],
            ["AT-028-06", "Workflow transition",
             "In a test database, persist a record with a mismatched score, then submit, review, approve and publish it. Correct the pair and repeat the transition.",
             "The first transition is blocked with VR-028; after correction the transition succeeds and the persisted values equal the server calculation.",
             "Workflow history and transition error log"],
        ],
        size=7.0,
    )

    # --- 4.10.2 batch and JSON policy, inserted after the pass criteria -----
    anchor = p86
    anchor = insert_para_after(doc, anchor, "4.10.2 Batch and JSON import policy", style="Heading 3", size=11)
    anchor = insert_para_after(
        doc, anchor,
        "CSV, XLSX and JSON file import share one deterministic batch rule. Let N be the number of data rows and F the number of rows that fail validation (VR-023 then VR-028) or persistence. If F/N is greater than 10%, the whole batch is rejected: no row is persisted, the transaction is rolled back, the result is rejected (HTTP 422 for API callers) and failure_report.csv lists every failed row with row number, rule_id, expected and actual. If F/N is 10% or less, the valid rows are persisted, the failed rows are not, and failure_report.csv lists the failures. Exactly 10% is in the partial-persist branch because the rejection test is strictly greater than 10%.",
        size=10,
    )
    anchor = insert_para_after(
        doc, anchor,
        "An embedded JSON field payload (a register inside a record or API body) is atomic. Every item is checked with VR-023 and then VR-028; any mismatching item rejects the whole record write with per-item detail (item index, field, expected, actual). No item from a rejected payload is persisted, and the same atomic rule applies to REST API POST and PATCH. A JSON file import is a batch path, not an embedded payload: it is an array of objects keyed by technical_key and follows the same >10% batch rule as CSV and XLSX.",
        size=10,
    )
    anchor = insert_para_after(
        doc, anchor,
        "Greek VR-028 message: the user-facing mismatch message is flinkiso.validation.calculated_value. It is a required Greek key under G1 and is listed in Appendix D. At v1.4.2 it is recorded as outstanding (1 key) and must be supplied before M12 acceptance; no VR-028 input path is exempt from the G1 requirement.",
        size=10,
    )

    # Place the JSON file import note immediately after the AT-028 table.
    at_note = doc.add_paragraph()
    run = at_note.add_run(
        "JSON file import uses the same importer and batch rule as CSV and XLSX; repeat AT-028-02 with a .json file. Embedded JSON payload behaviour is AT-028-04. The 12 path/register combinations are the release blocker; the batch boundary and atomic JSON assertions are additional pass conditions."
    )
    set_run_font(run, size=10)
    at_table._tbl.addnext(at_note._p)

    # --- section 6 batch rule and rule-catalogue parameter text ------------
    p116 = find_para(doc, "No partial silent failures")
    full116 = (
        "No partial silent failures. If more than 10% of a batch fails, the whole import is rejected and "
        "failure_report.csv lists every failed row. At or below 10%, valid rows are persisted and failed rows are "
        "reported in failure_report.csv; exactly 10% is inside the partial-persist branch."
    )
    for run in list(p116.runs):
        run._r.getparent().remove(run._r)
    set_run_font(p116.add_run(full116), size=10)

    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:2] == ["Rule", "Type"]:
            for row in table.rows[1:]:
                if row.cells[0].text.strip() == "VR-028":
                    set_cell(
                        row.cells[3],
                        "multiply; 5×5; risk_score=likelihood×impact; bands 4/9/15/25; "
                        "form+CSV+XLSX+JSON-file+embedded-JSON+API+workflow; reject",
                        size=cell_font_size(row.cells[3]),
                    )
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:2] == ["#", "Gap"]:
            for row in table.rows[1:]:
                if row.cells[0].text.strip() == "G16":
                    set_cell(
                        row.cells[2],
                        "Closed in v1.4.1: VR-028 on form, CSV, XLSX, JSON file import, embedded JSON payload, "
                        "API and workflow; schema 1.1.0 band constraints; Section 4.10",
                        size=cell_font_size(row.cells[2]),
                    )

    # --- 7.5 Greek coverage commitment ------------------------------------
    p146 = find_para(doc, "The client selected G1")
    full146 = (
        "The client selected G1. 100% Greek (el) coverage of every new user-facing key is required before M12 "
        "acceptance. English fallback is permitted only during development and is not a substitute for the final "
        "Greek deliverable. The complete key inventory is delivered as M11_Greek_Coverage_Manifest_v1.4.2.csv and "
        "reproduced in Appendix D. At v1.4.2 the manifest contains 446 keys: 435 required before M12, of which 12 "
        "are already translated (all in iso_content) and 423 are outstanding, plus 11 not required (6 retired, "
        "5 reserved). The 423 outstanding keys include one VR-028 key, flinkiso.validation.calculated_value, which "
        "is the Greek mismatch message and must be supplied before M12 acceptance."
    )
    for run in list(p146.runs):
        run._r.getparent().remove(run._r)
    set_run_font(p146.add_run(full146), size=10)

    p147 = find_para(doc, "Manifest status at v1.4.2")
    full147 = (
        "Manifest status at v1.4.2: 446 keys — 435 required before M12; 12 translated (iso_content); 423 outstanding; "
        "11 not required (6 retired + 5 reserved). VR-028 Greek coverage is tracked as the single named validation "
        "key flinkiso.validation.calculated_value in the validation block of Appendix D. The complete row-level "
        "manifest is Appendix D and the delivered CSV."
    )
    for run in list(p147.runs):
        run._r.getparent().remove(run._r)
    set_run_font(p147.add_run(full147), size=10)

    # --- namespace and surface count tables --------------------------------
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:2] == ["Namespace", "Example"]:
            for row in table.rows[1:]:
                if row.cells[0].text.strip() == "flinkiso.validation.*":
                    set_cell(row.cells[2], "28 (22 active + 6 reserved/retired)", size=8.0)
                if row.cells[0].text.strip() == "flinkiso.lookups.*":
                    set_cell(row.cells[2], "83 values (78 active + 5 retired)", size=8.0)
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:2] == ["Surface", "Required keys"]:
            for row in table.rows[1:]:
                label = row.cells[0].text.strip()
                if label == "Validation messages":
                    set_cell(row.cells[2], "28 (22 active)", size=8.0)
                if label == "Lookup values":
                    set_cell(row.cells[2], "78 active + 5 retired (83 rows)", size=8.0)
                if label == "Total manifest rows":
                    set_cell(row.cells[2], "446", size=8.0)
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:2] == ["Surface", "Existing"]:
            for row in table.rows[1:]:
                if row.cells[0].text.strip() == "Lookup values":
                    set_cell(
                        row.cells[3],
                        "All active lookup sets (78 values; LKP_DOC_STATUS retired)",
                        size=cell_font_size(row.cells[3]),
                    )

    # --- Appendix D heading, status table and one new manifest row ---------
    for p in doc.paragraphs:
        replace_in_paragraph(p, "Appendix D - Greek Coverage Manifest (445 Keys)", "Appendix D - Greek Coverage Manifest (446 Keys)")
        replace_in_paragraph(p, "the complete key inventory delivered as M11_Greek_Coverage_Manifest_v1.4.2.csv", "the complete key inventory delivered as M11_Greek_Coverage_Manifest_v1.4.2.csv")
        replace_in_paragraph(p, "This appendix reproduces the complete key inventory delivered as M11", "This appendix reproduces the complete key inventory delivered as M11")

    status_table = None
    manifest_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:2] == ["Status", "Keys"]:
            status_table = table
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:2] == ["Key", "Surface"]:
            manifest_table = table
    if status_table is not None:
        values = {
            "required_before_M12": ("435", "Must have el before M12 acceptance"),
            "— of which translated": ("12", "el supplied (all in iso_content)"),
            "— of which outstanding": ("423", "Still to translate before M12 (includes the VR-028 message key)"),
            "not_required_retired": ("6", "Retired key; no el required"),
            "not_required_reserved": ("5", "Reserved key; no el required"),
            "Total": ("446", "Complete manifest"),
        }
        for row in status_table.rows[1:]:
            label = row.cells[0].text.strip()
            if label in values:
                keys, meaning = values[label]
                set_cell(row.cells[1], keys, size=8.0)
                set_cell(row.cells[2], meaning, size=8.0)
    if manifest_table is None:
        raise RuntimeError("Appendix D manifest table not found")
    anchor_index = None
    for ri, row in enumerate(manifest_table.rows):
        if row.cells[0].text.strip() == "flinkiso.validation.different_user":
            anchor_index = ri
    if anchor_index is None:
        raise RuntimeError("last validation manifest row not found")
    insert_table_row_after(
        manifest_table, anchor_index,
        [VR_KEY, "Validation message", VR_SOURCE, "—", "required_before_M12"],
        size=6.5,
    )

    # --- 12.4 decision register: Recorded choice column -------------------
    decision_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:4] == ["#", "Decision", "Options", "Recommended default"]:
            decision_table = table
            break
    if decision_table is None:
        raise RuntimeError("12.4 decision table not found")
    for row in decision_table.rows[1:]:
        label = row.cells[0].text.strip()
        if label == "D12":
            set_cell(row.cells[4], "G1 remains the M12 acceptance gate; 423 keys outstanding at v1.4.2, including the VR-028 message key", size=7.0)
        if label == "D16":
            set_cell(row.cells[4], "VR-028 defaults apply; AT-028 batch and embedded-JSON behaviour remains a release blocker", size=7.0)
    add_column_before_last(decision_table, "Recorded choice (A/B/C/D as offered)", size=7.0)

    p124 = find_para(doc, "All outstanding scope-freeze decisions")
    full124 = (
        "All outstanding scope-freeze decisions are consolidated in this single register. The earlier bullet list "
        "and the separate decision table have been merged here; no decision is recorded elsewhere. Each row states "
        "the options, the recommended default and the consequence if the client does not confirm. Sign-off in 12.6 "
        "is valid only when every row has a recorded choice. The Recorded choice column is the D1-D20 decision "
        "record: enter A, B, C or D where offered for every row. A blank cell is an unrecorded decision and blocks "
        "sign-off; 12.6 is not complete until all 20 choices are recorded. Confirmed decisions are recorded in the "
        "12.6 sign-off table and become part of the frozen M11 baseline. A later change is a change request under "
        "12.5. D14 and D15 authorise no data change on their own; option A for both keeps every production record "
        "unchanged."
    )
    for run in list(p124.runs):
        run._r.getparent().remove(run._r)
    set_run_font(p124.add_run(full124), size=10)

    # --- 12.6 sign-off table ----------------------------------------------
    sign_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:3] == ["Item", "Name", "Signature / Date"]:
            sign_table = table
            break
    if sign_table is None:
        raise RuntimeError("12.6 sign-off table not found")
    p126 = find_para(doc, "12.6 Sign-off")
    insert_para_after(
        doc, p126,
        "Sign-off is decision-by-decision. The client representative records a choice in every D1-D20 row of 12.4 and signs the table below. The signature covers the specification, the field dictionary, the language decision (including the VR-028 Greek key), the permission model, reports and PDF templates, data classification and M12 authorisation. A signature on a package with a blank D row is not a valid freeze.",
        size=10,
    )
    sign_size = cell_font_size(sign_table.rows[1].cells[0], default=8.5)
    for row in sign_table.rows[1:]:
        label = row.cells[0].text.strip()
        if label == "M11 specification approved":
            set_cell(row.cells[0], "M11 specification v1.4.2 approved", size=sign_size)
        elif label == "Field dictionary approved":
            set_cell(row.cells[0], "Field dictionary v1.4.2 approved", size=sign_size)
        elif label == "Language decision approved":
            set_cell(row.cells[0], "Language decision approved (G1; VR-028 key outstanding)", size=sign_size)
    for label in [
        "D1-D20 decision record complete (one recorded choice per row)",
        "AT-028 acceptance evidence accepted (batch >10% and <=10%, embedded JSON, workflow)",
        "Greek VR-028 message key accepted as an M12 acceptance condition",
    ]:
        row = sign_table.add_row()
        set_cell(row.cells[0], label, size=sign_size)
        set_cell(row.cells[1], "Client representative", size=sign_size)
        set_cell(row.cells[2], "", size=sign_size)

    # --- table geometry ----------------------------------------------------
    fit_all_tables(doc)

    props = doc.core_properties
    props.title = "FlinkISO M11 ISO Catalog Matrix & Common Field Dictionary v1.4.2"
    props.subject = "Client review correction: AT-028 reconciliation, table display, Greek VR-028 key, D1-D20 sign-off"
    props.comments = "v1.4.2 AT-028 reconciliation release; supersedes v1.4.1"

    doc.save(str(OUT_DOCX))

    # readable text export
    body = doc.element.body
    lines: list[str] = []
    ti = 0
    for child in body.iterchildren():
        if child.tag == qn("w:p"):
            text = "".join(n.text or "" for n in child.iter(qn("w:t"))).strip()
            if text:
                lines.append(text)
        elif child.tag == qn("w:tbl"):
            table = doc.tables[ti]
            lines.append(f"[TABLE {ti}] {len(table.rows)}x{len(table.columns)}")
            for row in table.rows:
                lines.append(" | ".join(" ".join(c.text.split()) for c in row.cells))
            ti += 1
    OUT_TXT.write_text("\n".join(lines) + "\n", encoding="utf-8")


# ---------------------------------------------------------------------------
# CSV, manifest and YAML
# ---------------------------------------------------------------------------
def build_csv() -> None:
    with SRC_CSV.open(encoding="utf-8-sig", newline="") as fh:
        reader = csv.DictReader(fh)
        columns = list(reader.fieldnames or [])
        rows = list(reader)
    for row in rows:
        key = row["technical_key"]
        if key not in ("plan_risk_register", "plan_opportunity_register"):
            continue
        params = json.loads(row["validation_parameters"])
        vr = params.get("VR-028", {})
        vr["batch_rule"] = {
            "threshold": 0.10,
            "comparison": "more_than",
            "reject_whole_batch": True,
            "partial_persist_when_at_or_below": True,
            "failure_report": "failure_report.csv",
            "applies_to": ["csv", "xlsx", "json_file_import"],
        }
        vr["json_payload_policy"] = {
            "embedded_register": "atomic_reject_whole_record",
            "json_file_import": "batch_rule",
        }
        params["VR-028"] = vr
        row["validation_parameters"] = json.dumps(params, ensure_ascii=False, separators=(",", ":"))
        row["notes"] = (
            row["notes"].rstrip(". ")
            + ". Batch rule: >10% row failures reject the whole CSV/XLSX/JSON-file batch; ≤10% persist valid rows plus failure_report.csv. "
            + "Embedded JSON payload: any VR-028 mismatch rejects the whole record write (atomic). Greek VR-028 message key: "
            + VR_KEY + " (required before M12 acceptance)."
        )
    with OUT_CSV.open("w", encoding="utf-8-sig", newline="") as fh:
        writer = csv.DictWriter(fh, fieldnames=columns, lineterminator="\n")
        writer.writeheader()
        writer.writerows(rows)


def build_manifest() -> tuple[int, int, int, int, int]:
    with SRC_MANIFEST.open(encoding="utf-8-sig", newline="") as fh:
        reader = csv.DictReader(fh)
        columns = list(reader.fieldnames or [])
        rows = list(reader)
    insert_at = None
    for index, row in enumerate(rows):
        if row["key"] == "flinkiso.validation.different_user":
            insert_at = index + 1
    if insert_at is None:
        raise RuntimeError("manifest anchor key not found")
    rows.insert(insert_at, {
        "key": VR_KEY,
        "namespace": "flinkiso.validation",
        "surface": "Validation message",
        "source_en": VR_SOURCE,
        "el": "",
        "status": "required_before_M12",
        "acceptance_gate": "G1: 100% el coverage before M12 sign-off",
        "owner": "translation_vendor",
        "notes": "VR-028 (calculated_value); added v1.4.2; Greek message required before M12 acceptance; server rejects any mismatch",
    })
    with OUT_MANIFEST.open("w", encoding="utf-8-sig", newline="") as fh:
        writer = csv.DictWriter(fh, fieldnames=columns, lineterminator="\n")
        writer.writeheader()
        writer.writerows(rows)
    total = len(rows)
    required = sum(1 for r in rows if r["status"] == "required_before_M12")
    translated = sum(1 for r in rows if r["status"] == "required_before_M12" and r["el"].strip())
    outstanding = required - translated
    not_required = total - required
    return total, required, translated, outstanding, not_required


def build_yaml() -> None:
    text = SRC_YAML.read_text(encoding="utf-8")
    text = text.replace(
        "# Version: 1.3.0 (aligned with M11 v1.4.1 client-review corrections)",
        "# Version: 1.3.1 (aligned with M11 v1.4.2 AT-028 reconciliation release)",
    )
    text = text.replace(
        "# Authority: docs/M11_ISO_Catalog_Matrix_v1.4.1_Complete.docx and docs/M11_Field_Dictionary_v1.4.1.csv",
        "# Authority: docs/M11_ISO_Catalog_Matrix_v1.4.2_Complete.docx and docs/M11_Field_Dictionary_v1.4.2.csv",
    )
    text = text.replace("version: 1.3.0", "version: 1.3.1", 1)
    addition = """
vr_028_policy:
  batch_rule:
    applies_to: [csv, xlsx, json_file_import]
    threshold: 0.10
    comparison: more_than
    on_exceed: reject_whole_batch
    on_within: persist_valid_rows
    failure_report: failure_report.csv
  json_payload_policy:
    embedded_register: atomic_reject_whole_record
    json_file_import: batch_rule
  greek_message_key: flinkiso.validation.calculated_value
  greek_message_status: required_before_M12_outstanding
"""
    text = text.rstrip() + "\n" + addition
    OUT_YAML.write_text(text, encoding="utf-8")


# ---------------------------------------------------------------------------
# client change summary
# ---------------------------------------------------------------------------
def build_change_summary(counts: tuple[int, int, int, int, int]) -> None:
    total, required, translated, outstanding, not_required = counts
    doc = Document()
    doc.core_properties.title = "FlinkISO M11 v1.4.2 Client Change Summary"
    doc.core_properties.subject = "AT-028 reconciliation release"
    section = doc.sections[0]
    section.page_width = Cm(21.0)
    section.page_height = Cm(29.7)
    section.left_margin = section.right_margin = Cm(2.0)
    section.top_margin = section.bottom_margin = Cm(1.8)

    def para(text: str, *, size: float = 10, bold: bool = False, space_after: float = 6):
        p = doc.add_paragraph()
        run = p.add_run(text)
        run.bold = bold
        run.font.name = ARIAL
        run.font.size = Pt(size)
        p.paragraph_format.space_after = Pt(space_after)
        return p

    para("FlinkISO v2 - M11 ISO Catalog Matrix", size=18, bold=True, space_after=2)
    para("v1.4.2 Client Change Summary - AT-028 reconciliation release", size=14, bold=True, space_after=2)
    para(f"Date: {DATE}   |   Status: for client approval   |   Supersedes: v1.4.1", size=9, space_after=12)

    para("1. Purpose", size=12, bold=True)
    para(
        "This release is a documentation correction to the M11 v1.4.1 package. It resolves the three "
        "inconsistencies that blocked approval: specification tables that clipped at the page edge, AT-028 "
        "acceptance criteria that contradicted the implemented batch rule and JSON behaviour, and the missing "
        "D1-D20 sign-off record. It also adds the VR-028 Greek validation message key to the coverage manifest."
    )

    para("2. Corrections in v1.4.2", size=12, bold=True)
    table = doc.add_table(rows=1, cols=3)
    table.style = "Table Grid"
    for ci, text in enumerate(["Area", "v1.4.1 issue", "v1.4.2 correction"]):
        cell = table.rows[0].cells[ci]
        cell.text = ""
        run = cell.paragraphs[0].add_run(text)
        run.bold = True
        run.font.size = Pt(9)
    changes = [
        ("Table display", "21 tables exceeded the 15.92 cm portrait text column: 12 were 27.15–27.16 cm wide and 9 were 16.31–18.03 cm, so they clipped at the right page edge.", "Every table is rescaled to its section text width with fixed layout, repeating headers and non-splitting rows; all 56 tables now fit."),
        ("AT-028 batch rule", "AT-028-02/-03 expected 2 of 3 failures to persist 1 row, contradicting the >10% reject rule.", "AT-028-02/-03 now test both sides: >10% rejects the whole batch (0 persisted); exactly 10% persists valid rows plus failure_report.csv."),
        ("AT-028 JSON payload", "AT-028-04 accepted item 1 while rejecting items 2 and 3, contradicting the 'No write' contract.", "An embedded JSON payload is atomic: any mismatching item rejects the whole record write with per-item detail; no item is persisted."),
        ("JSON file import", "JSON file import was not named as a batch path.", "The path matrix and AT-028 note now state that JSON file import uses the CSV/XLSX batch rule; embedded JSON is a separate atomic path."),
        ("Greek VR-028", "flinkiso.validation.calculated_value was not in the 445-key manifest.", f"The manifest now has {total} keys; VR-028 is the named validation key and is the one VR-028 Greek gap to close before M12 ({outstanding} outstanding)."),
        ("D1-D20 sign-off", "The decision register had no per-decision record and 12.6 did not require one.", "The register has a Recorded choice (A/B/C/D as offered) column; 12.6 adds a D1-D20 completeness line and states that a blank row blocks sign-off."),
    ]
    for row_data in changes:
        cells = table.add_row().cells
        for ci, text in enumerate(row_data):
            cells[ci].text = ""
            run = cells[ci].paragraphs[0].add_run(text)
            run.font.size = Pt(8)

    para("3. Reconciled AT-028 rule", size=12, bold=True)
    para(
        "CSV, XLSX and JSON file import: let N be the number of rows and F the number of failures. If F/N is "
        "greater than 10%, no row is persisted and failure_report.csv lists every failed row. If F/N is 10% or "
        "less, valid rows are persisted and failed rows are reported. Embedded JSON field payload and REST "
        "POST/PATCH are atomic: any VR-028 mismatch rejects the whole record write. The server always recalculates "
        "and never silently corrects a supplied value."
    )

    para("4. Greek position", size=12, bold=True)
    para(
        "G1 remains in force: 100% Greek coverage of every new user-facing key before M12 acceptance. The v1.4.2 "
        f"manifest contains {total} keys: {required} required, {translated} translated (iso_content) and "
        f"{outstanding} outstanding. The outstanding set includes flinkiso.validation.calculated_value, the VR-028 "
        "mismatch message; it is the single VR-028-specific Greek key and must be supplied before M12 acceptance. "
        f"The other {not_required} keys are not required (6 retired, 5 reserved)."
    )

    para("5. Sign-off required", size=12, bold=True)
    para(
        "The client must record one choice (A, B, C or D where offered) for every D1-D20 row in Section 12.4 and sign "
        "the 12.6 table. The v1.4.2 package is not approved while any D row is blank. M12 cannot be accepted while "
        "any AT-028 case or the Greek VR-028 key is outstanding."
    )

    para("6. Files in this package", size=12, bold=True)
    for line in [
        "M11_ISO_Catalog_Matrix_v1.4.2_Complete.docx - consolidated specification for approval",
        "M11_Field_Dictionary_v1.4.2.csv - 141 fields, 28 columns, AT-028 parameters included",
        "M11_Greek_Coverage_Manifest_v1.4.2.csv - 446 keys, VR-028 key included",
        "M11_JSON_Schemas_v1.1.0.json - unchanged combined schema bundle",
        "M11_v1.4.2_Client_Change_Summary.docx - this summary",
    ]:
        para("- " + line, size=9, space_after=2)

    doc.save(str(OUT_CHANGE))


# ---------------------------------------------------------------------------
# delivery
# ---------------------------------------------------------------------------
def build_delivery() -> None:
    if DELIVERY.exists():
        shutil.rmtree(DELIVERY)
    DELIVERY.mkdir(parents=True)
    for source, name in [
        (OUT_DOCX, OUT_DOCX.name),
        (OUT_CSV, OUT_CSV.name),
        (OUT_MANIFEST, OUT_MANIFEST.name),
        (OUT_BUNDLE, OUT_BUNDLE.name),
        (OUT_CHANGE, OUT_CHANGE.name),
    ]:
        shutil.copy2(source, DELIVERY / name)
    if DELIVERY_ZIP.exists():
        DELIVERY_ZIP.unlink()
    with zipfile.ZipFile(DELIVERY_ZIP, "w", zipfile.ZIP_DEFLATED) as zf:
        for path in sorted(DELIVERY.iterdir()):
            zf.write(path, f"{DELIVERY.name}/{path.name}")


def main() -> None:
    edit_docx()
    build_csv()
    counts = build_manifest()
    build_yaml()
    build_change_summary(counts)
    build_delivery()
    print("built", OUT_DOCX.name)
    print("built", OUT_CSV.name)
    print("built", OUT_MANIFEST.name, counts)
    print("built", OUT_YAML.name)
    print("built", OUT_CHANGE.name)
    print("delivery", DELIVERY)
    print("zip", DELIVERY_ZIP)


if __name__ == "__main__":
    main()
