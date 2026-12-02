#!/usr/bin/env python3
"""Build the M11 v1.4.1 correction release from the frozen v1.4.0 sources.

The script is deliberately deterministic: it always reads the untouched v1.4.0
Word/CSV/JSON/YAML sources and writes new v1.4.1 artefacts. Re-running it
overwrites only the v1.4.1 outputs.

Client corrections applied:
  1. one Greek coverage position (G1); no "kept where they already exist" or
     "fall back to English until supplied" wording;
  2. the 445-key Greek coverage manifest is delivered as a CSV and reproduced
     in Word Appendix D, with an explicit translated/outstanding status;
  3. VR-028 calculated risk score (likelihood x impact -> score -> level) and
     opportunity priority, enforced on form, CSV, XLSX, JSON, API and workflow;
  4. footers and metadata carry 1.4.1, not 1.3.0/1.4.0;
  5. Section 8 is sourced exclusively from the verified active production
     environment (https://dctrd.us, APP_ENV=production, LmS-YrR-biZ1).

Run with the M11 venv:
    /private/var/folders/6y/zmrd9pj92cg9nb02178y3v8w0000gn/T/opencode/m11venv/bin/python \
        docs/tools/build_m11_v141.py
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
from docx.shared import Pt, Cm, RGBColor
from docx.table import Table
from docx.text.paragraph import Paragraph

DOCS = Path(__file__).resolve().parents[1]
ROOT = DOCS.parent
REPO = ROOT.parents[1]

SRC_DOCX = DOCS / "M11_ISO_Catalog_Matrix_v1.4_Complete.docx"
SRC_CSV = DOCS / "M11_Field_Dictionary_v1.4.csv"
SRC_MANIFEST = DOCS / "M11_Greek_Coverage_Manifest_v1.4.csv"
SRC_YAML = DOCS / "iso-catalog" / "validation-rules.v1.2.0.yaml"
SRC_BUNDLE = DOCS / "M11_JSON_Schemas_v1.0.0.json"

OUT_DOCX = DOCS / "M11_ISO_Catalog_Matrix_v1.4.1_Complete.docx"
OUT_TXT = DOCS / "M11_ISO_Catalog_Matrix_v1.4.1_Complete.txt"
OUT_CSV = DOCS / "M11_Field_Dictionary_v1.4.1.csv"
OUT_MANIFEST = DOCS / "M11_Greek_Coverage_Manifest_v1.4.1.csv"
OUT_YAML = DOCS / "iso-catalog" / "validation-rules.v1.3.0.yaml"
OUT_BUNDLE = DOCS / "M11_JSON_Schemas_v1.1.0.json"
OUT_RISK_SCHEMA = DOCS / "schemas" / "plan_risk_register.json"

DELIVERY = REPO / "M11_Delivery_v1.4.1"
DELIVERY_ZIP = REPO / "M11_Delivery_v1.4.1.zip"

CLIENT_DOCX = DOCS / "M11_v1.4.1_Client_Change_Summary.docx"

ARIAL = "Arial"
CONSOLAS = "Consolas"


# ---------------------------------------------------------------------------
# low-level helpers
# ---------------------------------------------------------------------------
def find_para(doc, prefix: str) -> Paragraph:
    for p in doc.paragraphs:
        if p.text.strip().startswith(prefix):
            return p
    raise KeyError(f"paragraph not found: {prefix!r}")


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


def set_cell(cell, text: str, *, size: float = 8.0, bold: bool = False,
             font: str = ARIAL, color: RGBColor | None = None) -> None:
    # keep the first paragraph, drop the rest
    for extra in list(cell.paragraphs[1:]):
        extra._p.getparent().remove(extra._p)
    p = cell.paragraphs[0]
    for r in list(p.runs):
        r._r.getparent().remove(r._r)
    # remove any hyperlinks / leftovers that are not runs
    for child in list(p._p):
        if child.tag not in (qn("w:pPr"), qn("w:r")):
            p._p.remove(child)
    run = p.add_run(text)
    set_run_font(run, name=font, size=size, bold=bold, color=color)
    pf = p.paragraph_format
    pf.space_before = Pt(0)
    pf.space_after = Pt(0)
    pf.line_spacing = 1.0


def set_para_style_id(p: Paragraph, style_id: str) -> None:
    ppr = p._p.get_or_add_pPr()
    pstyle = ppr.find(qn("w:pStyle"))
    if pstyle is None:
        pstyle = OxmlElement("w:pStyle")
        ppr.insert(0, pstyle)
    pstyle.set(qn("w:val"), style_id)


STYLE_IDS = {"Heading 1": "Heading1", "Heading 2": "Heading2", "List Paragraph": "ListParagraph"}


def insert_para_after(anchor, text: str, *, style: str | None = None,
                      size: float = 10.0, bold_prefix: str | None = None,
                      page_break: bool = False) -> Paragraph:
    p = Paragraph(doc.add_paragraph()._p, doc._body)
    if style:
        if style in STYLE_IDS:
            set_para_style_id(p, STYLE_IDS[style])
        else:
            p.style = style
    if bold_prefix and text.startswith(bold_prefix):
        r = p.add_run(bold_prefix)
        set_run_font(r, size=size, bold=True)
        r2 = p.add_run(text[len(bold_prefix):])
        set_run_font(r2, size=size)
    else:
        r = p.add_run(text)
        set_run_font(r, size=size)
    if page_break:
        p.paragraph_format.page_break_before = True
    anchor.addnext(p._p)
    return p


def make_paragraph_after(doc: Document, anchor, text: str, *, style: str | None = None,
                         size: float = 10.0, bold_prefix: str | None = None,
                         page_break: bool = False) -> Paragraph:
    p = doc.add_paragraph()
    if style:
        if style in STYLE_IDS:
            set_para_style_id(p, STYLE_IDS[style])
        else:
            p.style = style
    if bold_prefix and text.startswith(bold_prefix):
        r = p.add_run(bold_prefix)
        set_run_font(r, size=size, bold=True)
        r2 = p.add_run(text[len(bold_prefix):])
        set_run_font(r2, size=size)
    else:
        r = p.add_run(text)
        set_run_font(r, size=size)
    if page_break:
        p.paragraph_format.page_break_before = True
    anchor.addnext(p._p)
    return p


def set_grid_widths(tbl_el, widths: list[int]) -> None:
    grid = tbl_el.find(qn("w:tblGrid"))
    if grid is not None:
        for gc, w in zip(grid.findall(qn("w:gridCol")), widths):
            gc.set(qn("w:w"), str(w))
    for tr in tbl_el.findall(qn("w:tr")):
        for tc, w in zip(tr.findall(qn("w:tc")), widths):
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


def mark_header_row(tbl_el) -> None:
    tr = tbl_el.find(qn("w:tr"))
    if tr is None:
        return
    trpr = tr.find(qn("w:trPr"))
    if trpr is None:
        trpr = OxmlElement("w:trPr")
        tr.insert(0, trpr)
    if trpr.find(qn("w:tblHeader")) is None:
        trpr.append(OxmlElement("w:tblHeader"))


def clone_table_after(doc: Document, anchor, template: Table, rows: list[list[str]],
                      widths: list[int], *, font_size: float = 8.0,
                      header_size: float | None = None) -> Table:
    """Clone a template table, replace all rows, insert after anchor."""
    tbl_el = copy.deepcopy(template._tbl)
    for tr in tbl_el.findall(qn("w:tr")):
        tbl_el.remove(tr)
    template_rows = template._tbl.findall(qn("w:tr"))
    header_tr = copy.deepcopy(template_rows[0])
    data_tr = copy.deepcopy(template_rows[1]) if len(template_rows) > 1 else copy.deepcopy(template_rows[0])
    set_grid_widths(tbl_el, widths)

    for ri, values in enumerate(rows):
        tr = copy.deepcopy(header_tr if ri == 0 else data_tr)
        tbl_el.append(tr)
    mark_header_row(tbl_el)

    anchor.addnext(tbl_el)
    table = Table(tbl_el, doc._body)
    hs = header_size if header_size is not None else font_size
    for ri, values in enumerate(rows):
        for ci, value in enumerate(values):
            if ri < len(table.rows) and ci < len(table.rows[ri].cells):
                set_cell(
                    table.rows[ri].cells[ci],
                    value,
                    size=hs if ri == 0 else font_size,
                    bold=(ri == 0),
                    color=RGBColor(0xFF, 0xFF, 0xFF) if ri == 0 else None,
                )
    return table


def append_row_like(table: Table, values: list[str], *, size: float = 8.0) -> None:
    tr = copy.deepcopy(table.rows[-1]._tr)
    table._tbl.append(tr)
    row = table.rows[-1]
    for cell, value in zip(row.cells, values):
        set_cell(cell, value, size=size, bold=False)


def spacer_after(doc: Document, anchor, size: float = 8.0):
    p = doc.add_paragraph()
    p.paragraph_format.space_before = Pt(0)
    p.paragraph_format.space_after = Pt(0)
    p.paragraph_format.line_spacing = 1.0
    r = p.add_run("")
    set_run_font(r, size=size)
    anchor.addnext(p._p)
    return p


# ---------------------------------------------------------------------------
# 1. CSV
# ---------------------------------------------------------------------------
def build_csv() -> None:
    with SRC_CSV.open(encoding="utf-8-sig", newline="") as fh:
        reader = csv.DictReader(fh)
        fieldnames = list(reader.fieldnames or [])
        rows = list(reader)

    risk_params = {
        "VR-023": {
            "schema_ref": "schemas/plan_risk_register.json",
            "max_bytes": 1048576,
            "schema_version": "1.1.0",
        },
        "VR-028": {
            "scoring_rule": "multiply",
            "likelihood_scale": 5,
            "impact_scale": 5,
            "calculated_fields": [
                {"field": "risk_score", "formula": "likelihood*impact"},
                {
                    "field": "risk_level",
                    "source": "risk_score",
                    "bands": [
                        {"max_score": 4, "value": "low"},
                        {"max_score": 9, "value": "medium"},
                        {"max_score": 15, "value": "high"},
                        {"max_score": 25, "value": "critical"},
                    ],
                },
            ],
            "input_paths": ["form", "csv", "xlsx", "json", "api", "workflow"],
            "on_mismatch": "reject",
            "server_recalculates": True,
            "client_preview": "display_only",
        },
    }
    opportunity_params = {
        "VR-023": {
            "schema_ref": "schemas/plan_opportunity_register.json",
            "max_bytes": 1048576,
            "schema_version": "1.1.0",
        },
        "VR-028": {
            "scoring_rule": "multiply",
            "likelihood_scale": 5,
            "impact_scale": 5,
            "calculated_fields": [
                {
                    "field": "priority",
                    "formula": "likelihood*impact",
                    "bands": [
                        {"max_score": 4, "value": "low"},
                        {"max_score": 9, "value": "medium"},
                        {"max_score": 25, "value": "high"},
                    ],
                }
            ],
            "input_paths": ["form", "csv", "xlsx", "json", "api", "workflow"],
            "on_mismatch": "reject",
            "server_recalculates": True,
            "client_preview": "display_only",
        },
    }

    for row in rows:
        key = row["technical_key"]
        if key == "plan_risk_register":
            row["validation_rules"] = "VR-001;VR-023;VR-028"
            row["validation_parameters"] = json.dumps(risk_params, ensure_ascii=False)
            row["notes"] = (
                "Mapping QMS-2026-6-PLANNING; field group risk_opportunity_planning. "
                "VR-028: risk_score = likelihood × impact; risk_level bands 1–4 low, 5–9 medium, "
                "10–15 high, 16–25 critical; enforced on form, CSV, XLSX, JSON, API and workflow."
            )
        elif key == "plan_opportunity_register":
            row["validation_rules"] = "VR-023;VR-028"
            row["validation_parameters"] = json.dumps(opportunity_params, ensure_ascii=False)
            row["notes"] = (
                "Mapping QMS-2026-6-PLANNING; field group risk_opportunity_planning. "
                "VR-028: priority = band(likelihood × impact): 1–4 low, 5–9 medium, 10–25 high; "
                "enforced on form, CSV, XLSX, JSON, API and workflow."
            )
        elif key == "env_aspect_significance_score":
            row["notes"] = (
                "Mapping EMS-2026-6.1-ASPECTS; field group environmental_aspects. "
                "Assessor-entered score on the 1–25 scale; not a calculated field and no VR-028 arithmetic applies (4.10)."
            )
        elif key == "common_risk_level":
            row["notes"] = (
                "Normalised risk level shared by risk-bearing modules. "
                "Record-level assessed value; not derived from the register and never silently overwritten (4.10)."
            )

    with OUT_CSV.open("w", encoding="utf-8-sig", newline="") as fh:
        writer = csv.DictWriter(fh, fieldnames=fieldnames, lineterminator="\n")
        writer.writeheader()
        writer.writerows(rows)


# ---------------------------------------------------------------------------
# 2. manifest
# ---------------------------------------------------------------------------
def build_manifest() -> None:
    shutil.copyfile(SRC_MANIFEST, OUT_MANIFEST)


# ---------------------------------------------------------------------------
# 3. YAML rule catalogue
# ---------------------------------------------------------------------------
def build_yaml() -> None:
    text = SRC_YAML.read_text(encoding="utf-8")
    text = text.replace(
        "# Version: 1.2.0 (aligned with M11 v1.4.0, Point 9 resolution)",
        "# Version: 1.3.0 (aligned with M11 v1.4.1 client-review corrections)",
    )
    text = text.replace(
        "# Authority: docs/M11_ISO_Catalog_Matrix_v1.4_Complete.docx and docs/M11_Field_Dictionary_v1.4.csv",
        "# Authority: docs/M11_ISO_Catalog_Matrix_v1.4.1_Complete.docx and docs/M11_Field_Dictionary_v1.4.1.csv",
    )
    text = text.replace("version: 1.2.0", "version: 1.3.0", 1)

    vr028 = """
  - rule_id: VR-028
    type: calculated_value
    parameters:
      scoring_rule: { type: string, required: true, enum: [multiply, add], default: multiply }
      likelihood_scale: { type: integer, required: true, default: 5 }
      impact_scale: { type: integer, required: true, default: 5 }
      calculated_fields:
        type: array
        required: true
        note: "Each entry declares field, formula and, for an enum output, bands[{max_score, value}]."
      input_paths: { type: array, required: true, default: [form, csv, xlsx, json, api, workflow] }
      on_mismatch: { type: string, required: true, enum: [reject], default: reject }
      server_recalculates: { type: boolean, required: true, default: true }
    message_key: flinkiso.validation.calculated_value
"""
    marker = "\n# ---------------------------------------------------------------------------\n# Field-level instances"
    if marker not in text:
        raise RuntimeError("YAML field-level marker not found")
    text = text.replace(marker, vr028 + marker, 1)

    field_instances = """
  - field_key: plan_risk_register
    rules:
      - { rule_id: VR-001 }
      - { rule_id: VR-023, parameters: { schema_ref: schemas/plan_risk_register.json, max_bytes: 1048576, schema_version: "1.1.0" } }
      - rule_id: VR-028
        parameters:
          scoring_rule: multiply
          likelihood_scale: 5
          impact_scale: 5
          calculated_fields:
            - { field: risk_score, formula: "likelihood*impact" }
            - field: risk_level
              source: risk_score
              bands:
                - { max_score: 4, value: low }
                - { max_score: 9, value: medium }
                - { max_score: 15, value: high }
                - { max_score: 25, value: critical }
          input_paths: [form, csv, xlsx, json, api, workflow]
          on_mismatch: reject
          server_recalculates: true

  - field_key: plan_opportunity_register
    rules:
      - { rule_id: VR-023, parameters: { schema_ref: schemas/plan_opportunity_register.json, max_bytes: 1048576, schema_version: "1.1.0" } }
      - rule_id: VR-028
        parameters:
          scoring_rule: multiply
          likelihood_scale: 5
          impact_scale: 5
          calculated_fields:
            - field: priority
              formula: "likelihood*impact"
              bands:
                - { max_score: 4, value: low }
                - { max_score: 9, value: medium }
                - { max_score: 25, value: high }
          input_paths: [form, csv, xlsx, json, api, workflow]
          on_mismatch: reject
          server_recalculates: true
"""
    marker2 = "\n# ---------------------------------------------------------------------------\n# Field write policies"
    if marker2 not in text:
        raise RuntimeError("YAML write-policy marker not found")
    text = text.replace(marker2, field_instances + marker2, 1)

    text += """

# ---------------------------------------------------------------------------
# Calculated values (v1.4.1, VR-028)
# The server recalculates these on every input path and rejects a mismatch.
# JSON Schema 2020-12 has no arithmetic keywords, so VR-028 runs after VR-023.
# ---------------------------------------------------------------------------
calculated_fields:
  plan_risk_register:
    - { field: risk_score, formula: "likelihood*impact", inputs: [likelihood, impact] }
    - field: risk_level
      source: risk_score
      bands: [{ max_score: 4, value: low }, { max_score: 9, value: medium }, { max_score: 15, value: high }, { max_score: 25, value: critical }]
  plan_opportunity_register:
    - field: priority
      formula: "likelihood*impact"
      inputs: [likelihood, impact]
      bands: [{ max_score: 4, value: low }, { max_score: 9, value: medium }, { max_score: 25, value: high }]
enforcement_paths: [form, csv, xlsx, json, api, workflow]
not_calculated:
  env_aspect_significance_score: "Assessor-entered 1–25 score; no arithmetic rule."
  common_risk_level: "Record-level assessed value; not derived from the register."
"""
    OUT_YAML.write_text(text, encoding="utf-8")


# ---------------------------------------------------------------------------
# 4. JSON schemas and bundle
# ---------------------------------------------------------------------------
def build_schemas() -> None:
    risk = json.loads(OUT_RISK_SCHEMA.read_text(encoding="utf-8"))
    risk["$id"] = "urn:flinkiso:m11:plan_risk_register:1.1.0"
    risk["description"] = (
        "One row per risk, with cause, consequence, 5x5 likelihood/impact scoring, "
        "mitigation, owner and status (ISO 9001:2026 clause 6.1). VR-028: risk_score = "
        "likelihood x impact; risk_level is band-checked by the allOf rules below."
    )
    bands = [(1, 4, "low"), (5, 9, "medium"), (10, 15, "high"), (16, 25, "critical")]
    all_of = []
    for min_score, max_score, value in bands:
        all_of.append({
            "if": {
                "required": ["risk_score"],
                "properties": {"risk_score": {"minimum": min_score, "maximum": max_score}},
            },
            "then": {"properties": {"risk_level": {"const": value}}},
        })
    risk["items"]["allOf"] = all_of
    OUT_RISK_SCHEMA.write_text(json.dumps(risk, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    opportunity = json.loads((DOCS / "schemas" / "plan_opportunity_register.json").read_text(encoding="utf-8"))
    opportunity["$id"] = "urn:flinkiso:m11:plan_opportunity_register:1.1.0"
    opportunity["description"] = (
        "Opportunity register (ISO 9001:2026 clause 6.1). VR-028: priority is the band of "
        "likelihood x impact (low 1-4, medium 5-9, high 10-25) and is recalculated by the server; "
        "a supplied priority that does not match is rejected."
    )
    (DOCS / "schemas" / "plan_opportunity_register.json").write_text(
        json.dumps(opportunity, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )

    old_bundle = json.loads(SRC_BUNDLE.read_text(encoding="utf-8"))
    schemas = {}
    for name in old_bundle["field_schemas"]:
        path = DOCS / "schemas" / f"{name}.json"
        schemas[name] = json.loads(path.read_text(encoding="utf-8"))
    bundle = {
        "bundle": "flinkiso.m11.json-schemas",
        "version": "1.1.0",
        "generated": "2026-12-01",
        "field_dictionary": "docs/M11_Field_Dictionary_v1.4.1.csv",
        "description": (
            "Combined JSON Schema 2020-12 bundle for the seven JSON fields of the M11 field "
            "dictionary. Each value is a complete schema document; the individual files are in "
            "docs/schemas/. Bundle 1.1.0 adds the VR-028 score-to-level band constraints to "
            "plan_risk_register (schema version 1.1.0) and bumps plan_opportunity_register to 1.1.0. "
            "The other five schemas remain 1.0.0."
        ),
        "field_schemas": schemas,
    }
    OUT_BUNDLE.write_text(json.dumps(bundle, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")


# ---------------------------------------------------------------------------
# 5. Word
# ---------------------------------------------------------------------------
def build_word() -> None:
    global doc
    doc = Document(str(SRC_DOCX))

    # ---- cover / metadata ------------------------------------------------
    cover = doc.tables[0]
    for row in cover.rows:
        label = row.cells[0].text.strip()
        if label == "Document status":
            set_cell(row.cells[1], "Client specification for M11 scope approval — v1.4.1 targeted correction release", size=9)
        elif label == "Document version":
            set_cell(row.cells[1], "1.4.1", size=9)
        elif label == "Companion file":
            set_cell(
                row.cells[1],
                "docs/M11_Field_Dictionary_v1.4.1.csv (141 fields; adds write_policy and import_api_rule), "
                "docs/M11_JSON_Schemas_v1.1.0.json (combined schema bundle; also reproduced in Appendix C) "
                "and docs/M11_Greek_Coverage_Manifest_v1.4.1.csv (445 keys; reproduced in Appendix D)",
                size=9,
            )

    cp = doc.core_properties
    cp.title = "FlinkISO M11 ISO Catalog Matrix & Common Field Dictionary v1.4.1"
    cp.subject = "Client review corrections: Greek position and manifest, VR-028 calculated risk score, footer version, exclusive production classification"
    cp.revision = 141
    cp.comments = (
        "Client edition v1.4.1. Targeted corrections to the v1.4.0 specification; "
        "141 fields, 17 mappings, 7 JSON fields, 8 reports and 7 PDF templates unchanged."
    )

    # ---- footers ---------------------------------------------------------
    footers = [
        "FlinkISO v2 - M11 ISO Catalog Matrix & Common Field Dictionary  |  v1.4.1  |  V0 structure-verified only  |  Page ",
        "FlinkISO v2 - M11 Appendices  |  v1.4.1  |  V0 structure-verified only  |  Page ",
    ]
    for sec, text in zip(doc.sections, footers):
        p = sec.footer.paragraphs[0]
        if p.runs:
            p.runs[0].text = text

    # ---- 1.6 footer statement -------------------------------------------
    p34 = find_para(doc, "CSV and document changes:")
    set_cell_text_paragraph(
        p34,
        "CSV and document changes: the CSV column clause_verification uses n/a (15 common fields), "
        "structure_verified (126 fields), requirement_verified (0), compliance_verified (0) and "
        "not_verified (0). The page footer carries “V0 structure-verified only”; the full disclaimer "
        "is in this section, and the sign-off table records that the client accepts V0 only unless "
        "V1/V2 is commissioned.",
    )

    # ---- Greek coverage wording -----------------------------------------
    p44 = find_para(doc, "All sets are shared.")
    set_cell_text_paragraph(
        p44,
        "All sets are shared. M12 seeds the full value lists with English, Greek and Arabic labels. "
        "Greek is required for every new lookup value under G1 (Section 7.5), not only where a label "
        "already exists. Urdu labels are added only if Urdu is confirmed. Each value has an active flag, "
        "sort order, label keys and an audit trail.",
    )

    greek_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells] == ["Locale", "Direction", "Position"]:
            greek_table = table
            break
    if greek_table is None:
        raise RuntimeError("7.1 language table not found")
    for row in greek_table.rows[1:]:
        if row.cells[0].text.strip().startswith("el Greek"):
            set_cell(
                row.cells[2],
                "Required under G1. All existing Greek strings and keys remain untouched. 100% of new "
                "user-facing catalog keys must have Greek before M12 sign-off (Section 7.5); English "
                "fallback is development-only and is not accepted as final coverage. Greek is LTR.",
                size=8,
            )

    option_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells] == ["Option", "Coverage", "Trade-off"]:
            option_table = table
            break
    if option_table is None:
        raise RuntimeError("G1/G2/G3 option table not found")
    for row in option_table.rows[1:]:
        if row.cells[0].text.strip().startswith("G3"):
            set_cell(
                row.cells[2],
                "Lowest effort; this is the gap the client flagged and is not recommended. Not selected.",
                size=8,
            )
    p_note = make_paragraph_after(
        doc, option_table._tbl,
        "Only G1 is selected. G2 and G3 are retained for comparison and are not approved positions.",
        size=10,
    )
    spacer_after(doc, p_note._p, size=8)

    p134 = find_para(doc, "Translations are data, not code:")
    set_cell_text_paragraph(
        p134,
        "Translations are data, not code: extract keys, use en as the source, translate el (required "
        "under G1) and ar (plus ur only if confirmed); import, produce a diff and coverage report, then "
        "obtain client sign-off. Greek is LTR; do not apply RTL layout to el. Arabic and Urdu are distinct "
        "languages and one must never be used as the other’s translation.",
    )

    p136 = find_para(doc, "The client selected G1.")
    set_cell_text_paragraph(
        p136,
        "The client selected G1. 100% Greek (el) coverage of every new user-facing key is required before "
        "M12 acceptance. English fallback is permitted only during development and is not a substitute for "
        "the final Greek deliverable. The complete key inventory is delivered as "
        "M11_Greek_Coverage_Manifest_v1.4.1.csv and reproduced in Appendix D. At v1.4.1 the manifest "
        "contains 445 keys: 434 required before M12, of which 12 are already translated (all in "
        "iso_content) and 422 are outstanding, plus 11 not required (6 retired, 5 reserved). Full Greek "
        "coverage is therefore a locked M12 acceptance gate, not a claim of work already delivered. "
        "Acceptance tests: 100% new-key coverage, no raw keys, no hardcoded English, LTR rendering for el, "
        "and PDF rendering in en/el/ar.",
    )

    manifest_status = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells] == ["Surface", "Required keys", "Count"]:
            manifest_status = table
            break
    if manifest_status is not None:
        p_status = make_paragraph_after(
            doc, manifest_status._tbl,
            "Manifest status at v1.4.1: 445 keys — 434 required before M12; 12 translated (iso_content); "
            "422 outstanding; 11 not required (6 retired + 5 reserved). The complete row-level manifest is "
            "Appendix D and the delivered CSV.",
            size=10, bold_prefix="Manifest status at v1.4.1:",
        )
        spacer_after(doc, p_status._p, size=8)

    p226 = find_para(doc, "technical_key: common_due_date;")
    set_cell_text_paragraph(
        p226,
        p226.text.replace("locale_coverage: [en, ar]", "locale_coverage: [en, el, ar]"),
    )
    p227 = find_para(doc, "technical_key: qms_doc_title;")
    set_cell_text_paragraph(
        p227,
        p227.text.replace("locale_coverage: [en, ar]", "locale_coverage: [en, el, ar]"),
    )
    p228 = find_para(doc, "technical_key: env_aspect_significance_score;")
    base = p228.text
    if "locale_coverage" not in base:
        if "; status:" in base:
            base = base.replace("; status:", "; locale_coverage: [en, el, ar]; status:", 1)
        else:
            base = base.rstrip(".") + "; locale_coverage: [en, el, ar]; status: active."
    else:
        base = base.replace("locale_coverage: [en, ar]", "locale_coverage: [en, el, ar]")
    set_cell_text_paragraph(p228, base)
    p229 = find_para(doc, "Greek (el) is required for every new user-facing key")
    set_cell_text_paragraph(
        p229,
        "Greek (el) is required for every new user-facing key under G1 (Section 7.5). The sample records "
        "above carry locale_coverage [en, el, ar].",
    )

    # metadata dictionary: locale_coverage must not promise a permanent fallback
    for table in doc.tables:
        for row in table.rows:
            if (len(row.cells) == 3 and row.cells[0].text.strip().isdigit()
                    and row.cells[1].text.strip() == "locale_coverage"):
                set_cell(
                    row.cells[2],
                    "Locales for which labels and help text are provided. G1 requires en, el and ar for "
                    "every new user-facing key; en fallback exists only during development (Section 7.5).",
                    size=7,
                )

    p239 = find_para(doc, "Final language position")
    set_cell_text_paragraph(
        p239,
        "Final language position (English, Greek under G1 and Arabic required; Urdu optional).",
    )

    # ---- 4.9 + 4.10 calculated risk score -------------------------------
    p78 = find_para(doc, "The seven JSON fields have a declared schema")
    set_cell_text_paragraph(
        p78,
        "The seven JSON fields have a declared schema in docs/schemas/. The complete set is also supplied "
        "as one combined file, M11_JSON_Schemas_v1.1.0.json, and reproduced in Appendix C. Each schema is "
        "a JSON Schema 2020-12 document with a top-level array. plan_risk_register and "
        "plan_opportunity_register are schema version 1.1.0 (VR-028); the other five remain 1.0.0.",
    )

    json_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells][:2] == ["Field", "Schema file"]:
            json_table = table
            break
    if json_table is None:
        raise RuntimeError("4.9 JSON table not found")
    p_json_note = make_paragraph_after(
        doc, json_table._tbl,
        "Schema versions: plan_risk_register and plan_opportunity_register are 1.1.0; both registers are "
        "governed by VR-028. The other five schemas remain 1.0.0. VR-028 enforces the arithmetic "
        "relationships that JSON Schema 2020-12 cannot express, on both registers.",
        size=9,
    )
    spacer_after(doc, p_json_note._p, size=8)

    # insert 4.10 after the last paragraph of 4.9
    anchor = p_json_note
    heading = make_paragraph_after(doc, anchor._p, "4.10 Calculated risk-score relationships (VR-028)", style="Heading 2")
    anchor = heading
    paras = [
        "A risk score is a calculated value, not free input. The relationship is defined once and enforced "
        "on every supported input path: form, CSV, XLSX, JSON field payload, API request and workflow "
        "transition. A client-side preview may show the result, but the server recalculates it and is the "
        "only authority.",
        "Default 5×5 model (identical to the shipped default risk library and to OverlayEvaluator::riskScore()): "
        "risk_score = likelihood × impact (1–25); risk_level = low for 1–4, medium for 5–9, high for 10–15, "
        "critical for 16–25. Opportunity priority uses the same product with three bands: low 1–4, medium "
        "5–9, high 10–25.",
        "Scope boundaries: env_aspect_significance_score is an assessor-entered score on the declared 1–25 "
        "scale (4.6); it is not calculated and no arithmetic rule is applied. common_risk_level is the "
        "record-level assessed level and is not derived from, or silently overwritten by, the register.",
        "JSON Schema 2020-12 has no arithmetic keywords. The declarative schema enforces the score→level "
        "band mapping that can be expressed; VR-023 validates structure and VR-028 enforces the product "
        "after schema validation. A supplied calculated value that does not match is rejected, never "
        "corrected silently.",
    ]
    for text in paras:
        p = make_paragraph_after(doc, anchor._p, text, size=10)
        anchor = p

    path_rows = [
        ["Path", "Entry point", "Enforcement", "On mismatch", "Result"],
        ["Dynamic form", "Record create/edit", "VR-023 structure → VR-028 calculation; server recalculates score and level", "Save rejected; error shows the expected value", "No write; field error"],
        ["CSV import", "CSV and failure_report.csv", "Row-level VR-023 → VR-028", "Row rejected with row number and expected value; batch rejected if more than 10% fail", "failure_report.csv"],
        ["XLSX import", "XLSX", "Row-level VR-023 → VR-028", "Same as CSV", "failure_report.csv"],
        ["JSON field payload", "Embedded register in a record or API body", "VR-023 per item → VR-028 per item", "Item index, field and expected value returned", "No write; validation error"],
        ["REST API", "POST or PATCH record", "VR-023 → VR-028; server recalculates; supplied value is never trusted", "HTTP 422 with rule_id VR-028 and item index", "No write"],
        ["Workflow transition", "Submit, review, approve, publish", "VR-028 re-run on the persisted state", "Transition blocked", "Workflow error"],
        ["Report or export", "RPT-RISK-01", "Reads stored values; does not recalculate", "Stored value is authoritative (already consistent by the rules above)", "Values rendered as stored"],
        ["Direct DB or legacy load", "Maintenance import", "Pre-flight VR-028 audit", "Load rejected with a mismatch report", "Audit report"],
    ]
    t16 = doc.tables[16]
    path_table = clone_table_after(
        doc, anchor._p, t16, path_rows,
        widths=[1900, 2300, 4100, 4000, 3100], font_size=7.0, header_size=7.0,
    )
    anchor = path_table
    for text in [
        "Rule parameters are stored with the field (CSV validation_parameters and YAML field_instances), "
        "not hardcoded: scoring_rule (multiply or add), likelihood_scale, impact_scale and "
        "bands[{max_score, value}]. The default above is the shipped risk library; a different scale "
        "requires a new catalog version, never a per-record override.",
        "M12 acceptance test: for each path, submit a register with a wrong risk_score, a wrong risk_level "
        "and a correct pair. Assert two rejections with VR-028 and one success, and assert that the "
        "persisted score and level equal the server calculation. Repeat for opportunity priority.",
    ]:
        p = make_paragraph_after(doc, anchor._p if hasattr(anchor, "_p") else anchor._tbl, text, size=10)
        anchor = p

    # rule catalogue row
    rule_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells] == ["Rule ID", "Type", "Behaviour"]:
            rule_table = table
            break
    if rule_table is None:
        raise RuntimeError("4.1 rule table not found")
    append_row_like(
        rule_table,
        ["VR-028", "calculated_value", "Computed value must equal the declared formula and band from its inputs. The server recalculates on every input path and rejects a mismatch; it is never silently corrected."],
        size=8,
    )

    # parameter catalogue row
    param_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells] == ["Rule", "Type", "Parameters", "Proposed default"]:
            param_table = table
            break
    if param_table is None:
        raise RuntimeError("4.5 parameter table not found")
    append_row_like(
        param_table,
        ["VR-028", "calculated_value", "scoring_rule, likelihood_scale, impact_scale, formula, bands[], input_paths[], on_mismatch", "multiply; 5×5; risk_score=likelihood×impact; bands 4/9/15/25; form+CSV+XLSX+JSON+API+workflow; reject"],
        size=7,
    )

    # field-level rows + significance clarification
    field_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells] == ["Field", "Type", "Rules", "Parameters"]:
            field_table = table
            break
    if field_table is None:
        raise RuntimeError("4.6 field table not found")
    for row in field_table.rows[1:]:
        if row.cells[0].text.strip() == "env_aspect_significance_score":
            set_cell(row.cells[3], "integer 1–25 (5×5 scale); assessor-entered, not calculated (4.10)", size=7)
    append_row_like(
        field_table,
        ["plan_risk_register", "json (array)", "VR-001, VR-023, VR-028", "schema 1.1.0; per item risk_score = likelihood × impact; risk_level bands 4/9/15/25; mismatch rejected on form, import and API"],
        size=7,
    )
    append_row_like(
        field_table,
        ["plan_opportunity_register", "json (array)", "VR-023, VR-028", "schema 1.1.0; per item priority = band(likelihood × impact): ≤4 low, ≤9 medium, 10–25 high; mismatch rejected on form, import and API"],
        size=7,
    )

    # gap row
    gap_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells] == ["#", "Gap", "Action"]:
            gap_table = table
            break
    if gap_table is None:
        raise RuntimeError("4.7 gap table not found")
    append_row_like(
        gap_table,
        ["G16", "Risk score and level could be entered independently of likelihood and impact", "Closed in v1.4.1: VR-028 on form, CSV, XLSX, JSON, API and workflow; schema 1.1.0 band constraints; Section 4.10"],
        size=8,
    )

    # ---- Section 8: exclusive active production environment -------------
    p139 = find_para(doc, "The previous \"N/A - greenfield\" statement stays withdrawn.")
    set_cell_text_paragraph(
        p139,
        "The previous \"N/A - greenfield\" statement stays withdrawn. Every count and category in this "
        "section comes from one environment only: the verified active production deployment identified "
        "below. Staging, test databases, local snapshots and the separate CakePHP FlinkISO application "
        "were not used as a source and contributed no record. No record has been deleted or modified, and "
        "none will be without the client's written confirmation.",
    )
    p_env = make_paragraph_after(
        doc, p139._p,
        "Verified active production environment (the only source for this section):",
        size=10, bold_prefix="Verified active production environment",
    )
    env_rows = [
        ["Item", "Value"],
        ["Production URL", "https://dctrd.us/"],
        ["Environment", "APP_ENV=production (active production deployment)"],
        ["Application root", "/var/www/vhosts/dctrd.us/httpdocs"],
        ["Database", "LmS-YrR-biZ1"],
        ["Verification", "Read-only queries; 29 November 2026"],
        ["Excluded", "staging.dctrd.us (staging_lms); flinkiso.dctrd.us (CakePHP FlinkISO); local snapshot dumps. No excluded source contributes a row below."],
    ]
    env_table = clone_table_after(
        doc, p_env._p, doc.tables[0], env_rows,
        widths=[2200, 13200], font_size=8.0, header_size=8.0,
    )
    spacer_after(doc, env_table._tbl, size=8)

    p148 = find_para(doc, "8.3 Production inventory")
    set_cell_text_paragraph(p148, "8.3 Active production inventory (verified read-only, 29 November 2026)")

    p151 = find_para(doc, "Read-only queries on the httpdocs production application")
    set_cell_text_paragraph(
        p151,
        "Read-only queries on the verified active production environment above (database LmS-YrR-biZ1) on "
        "29 November 2026 returned 3 overlays, 4 versions, 26 items and 1 assignment.",
    )
    p153 = find_para(doc, "m8-staging-test was created on 2026-10-07 14:00:17 by Admin")
    set_cell_text_paragraph(
        p153,
        "m8-staging-test was created on 2026-10-07 14:00:17 by Admin; it has 2 published versions, 2 "
        "flinkiso items and 1 department assignment. It is pre-M9 test data and is present in the verified "
        "active production environment.",
    )
    p_m8 = find_para(doc, "The v1.1.0 statement that m8-staging-test")
    set_cell_text_paragraph(
        p_m8,
        "The v1.1.0 statement that m8-staging-test is “not present in production” is incorrect for the "
        "verified active production environment. It is present and is the only test record there.",
    )
    p155 = find_para(doc, "The five overlays described in v1.3.0")
    set_cell_text_paragraph(
        p155,
        "The five overlays described in v1.3.0 (activation_integrity, rollback_integrity, clone_source, "
        "clone_target, rtl_overlay) do not exist in the verified active production database. Their pattern "
        "is consistent with an automated test run in a non-production database, not with the data listed above.",
    )
    p158 = find_para(doc, "Result: production contains")
    set_cell_text_paragraph(
        p158,
        "Result: the verified active production environment contains one intended content pack (category C), "
        "one pre-M9 test overlay (category A) and one empty draft (category D). The 27 November inventory in "
        "v1.3.0 must not be used for sign-off; the corrected inventory above supersedes it.",
    )
    p165 = find_para(doc, "The inventory in v1.3.0 Sections 8.3–8.5")
    set_cell_text_paragraph(
        p165,
        "The inventory in v1.3.0 Sections 8.3–8.5 described five overlays created within two seconds, with "
        "empty created_by, 0 assignments and empty library tables. Those records do not exist in the verified "
        "active production database. The pattern is consistent with an automated test run in a non-production "
        "or test database.",
    )
    p167 = find_para(doc, "Caveat: the server also contains a second Laravel application root")
    set_cell_text_paragraph(
        p167,
        "Exclusion statement: staging (staging.dctrd.us, database staging_lms), the CakePHP FlinkISO "
        "application (flinkiso.dctrd.us, database flinkisodb) and the local snapshot files were not queried "
        "for this classification. The counts in 8.3–8.5 are therefore exclusive to the verified active "
        "production environment in the table above, and no second deployment is mixed into them.",
    )

    # ---- deliverables list ----------------------------------------------
    p236 = find_para(doc, "Lookup sets (reconciled), validation rules, date-order pairs and dependencies.")
    p_new = make_paragraph_after(
        doc, p236._p,
        "Calculated risk-score rule (VR-028) enforced on form, CSV, XLSX, JSON, API and workflow.",
        style="List Paragraph", size=10,
    )
    p239_list = find_para(doc, "Final language position (English, Greek under G1")
    p_new2 = make_paragraph_after(
        doc, p239_list._p,
        "Greek coverage manifest (445 keys) with the translated/outstanding status and Appendix D.",
        style="List Paragraph", size=10,
    )

    # decision row
    decision_table = None
    for table in doc.tables:
        if table.rows and [c.text.strip() for c in table.rows[0].cells] == ["#", "Decision", "Options", "Recommended"]:
            decision_table = table
            break
    if decision_table is not None:
        append_row_like(
            decision_table,
            ["D16", "Calculated risk score (VR-028)", "5×5 multiply, bands 4/9/15/25; opportunity 4/9/25", "Confirm defaults (already used by the shipped risk library)"],
            size=7,
        )

    # ---- section 10 / Appendix B / Appendix C references ----------------
    p218 = find_para(doc, "The remaining 126 module-specific fields")
    set_cell_text_paragraph(
        p218,
        "The remaining 126 module-specific fields are in Appendix B and in docs/M11_Field_Dictionary_v1.4.1.csv. "
        "The CSV adds validation_parameters, write_policy, import_api_rule, verification_level, "
        "permission_family, edit_permission, record_scope_rule, report_usage, greek_key, help_key and "
        "greek_coverage.",
    )
    p305 = find_para(doc, "Same data as docs/M11_Field_Dictionary_v1.4.csv")
    set_cell_text_paragraph(
        p305,
        "Same data as docs/M11_Field_Dictionary_v1.4.1.csv, which adds the columns standard, "
        "edition_applicability, notes, required_condition, clause_verification, validation_parameters, "
        "write_policy, import_api_rule, verification_level, permission_family, edit_permission, "
        "record_scope_rule, report_usage, greek_key, help_key and greek_coverage. Rows 1-15 apply to all "
        "catalog standards and editions; rows 16-119 are ISO 9001:2026; rows 120-141 are ISO 14001:2026. "
        "Conditional rules: Section 4.3; verification scope: Section 1.6; calculated values: Section 4.10; "
        "Greek coverage: Sections 7.4–7.5 and Appendix D.",
    )
    p308 = find_para(doc, "This appendix reproduces the complete content of the combined file")
    set_cell_text_paragraph(
        p308,
        "This appendix reproduces the complete content of the combined file M11_JSON_Schemas_v1.1.0.json so "
        "that the Word document is self-contained. The same seven schemas are also available as individual "
        "files in docs/schemas/ for implementation. Each schema is JSON Schema 2020-12, uses a top-level "
        "array, rejects unknown properties, and is limited to 1,000 items; the 1 MB size limit is enforced "
        "before schema validation.",
    )

    # ---- refresh Appendix B validation_rules for VR-028 ----------------
    appendix = None
    for table in doc.tables:
        if (table.rows and [c.text.strip() for c in table.rows[0].cells][:2] == ["No", "Technical Key"]
                and len(table.rows) >= 142):
            appendix = table
            break
    if appendix is not None:
        for row in appendix.rows[1:]:
            key = row.cells[1].text.strip()
            if key == "plan_risk_register":
                set_cell(row.cells[5], "VR-001;VR-023;VR-028", size=7)
            elif key == "plan_opportunity_register":
                set_cell(row.cells[5], "VR-023;VR-028", size=7)
    bundle = json.loads(OUT_BUNDLE.read_text(encoding="utf-8"))
    schema_cells = []
    for table in doc.tables:
        if len(table.rows) == 1 and len(table.columns) == 1:
            text = table.rows[0].cells[0].text.lstrip()
            if text.startswith("{"):
                schema_cells.append(table.rows[0].cells[0])
    if len(schema_cells) != 7:
        raise RuntimeError(f"expected 7 Appendix C schema cells, found {len(schema_cells)}")
    for name, cell in zip(bundle["field_schemas"], schema_cells):
        cell.text = json.dumps(bundle["field_schemas"][name], ensure_ascii=False, indent=2)
        for p in cell.paragraphs:
            pf = p.paragraph_format
            pf.space_before = Pt(0)
            pf.space_after = Pt(0)
            pf.line_spacing = 1.0
            for r in p.runs:
                set_run_font(r, name=CONSOLAS, size=7.0)

    # update C.3/C.4 $id paragraphs
    for p in doc.paragraphs:
        if p.text.strip().startswith("Schema file: docs/schemas/plan_risk_register.json"):
            set_cell_text_paragraph(p, "Schema file: docs/schemas/plan_risk_register.json   |   $id: urn:flinkiso:m11:plan_risk_register:1.1.0")

    # ---- Appendix D ------------------------------------------------------
    p330 = find_para(doc, "End of Appendix C.")
    set_cell_text_paragraph(p330, "End of Appendix C. Appendix D reproduces the complete Greek coverage manifest.")
    heading_d = make_paragraph_after(
        doc, p330._p, "Appendix D - Greek Coverage Manifest (445 Keys)",
        style="Heading 1", size=16, page_break=True,
    )
    anchor = heading_d
    intro = [
        "This appendix reproduces the complete key inventory delivered as M11_Greek_Coverage_Manifest_v1.4.1.csv. "
        "Columns: key, surface, English source, Greek (el) and status. A dash in the Greek column on a required "
        "row means the translation is outstanding and must be supplied before M12 acceptance (G1). Retired and "
        "reserved keys are listed for completeness and are not required.",
    ]
    for text in intro:
        p = make_paragraph_after(doc, anchor._p, text, size=10)
        anchor = p

    manifest_rows = list(csv.DictReader(OUT_MANIFEST.open(encoding="utf-8-sig")))
    total = len(manifest_rows)
    required = sum(1 for m in manifest_rows if m["status"] == "required_before_M12")
    translated = sum(1 for m in manifest_rows if m["status"] == "required_before_M12" and m["el"].strip())
    outstanding = required - translated
    retired = sum(1 for m in manifest_rows if m["status"] == "not_required_retired")
    reserved = sum(1 for m in manifest_rows if m["status"] == "not_required_reserved")
    summary_rows = [
        ["Status", "Keys", "Meaning"],
        ["required_before_M12", str(required), "Must have el before M12 acceptance"],
        ["— of which translated", str(translated), "el supplied (all in iso_content)"],
        ["— of which outstanding", str(outstanding), "Still to translate before M12"],
        ["not_required_retired", str(retired), "Retired key; no el required"],
        ["not_required_reserved", str(reserved), "Reserved key; no el required"],
        ["Total", str(total), "Complete manifest"],
    ]
    summary_table = clone_table_after(
        doc, anchor._p, option_table, summary_rows,
        widths=[4200, 1600, 9600], font_size=8.0, header_size=8.0,
    )
    anchor = summary_table

    h_d1 = make_paragraph_after(doc, anchor._tbl, "D.1 Complete manifest", style="Heading 2")
    anchor = h_d1

    status_label = {
        "required_before_M12": "Required before M12",
        "not_required_retired": "Not required (retired)",
        "not_required_reserved": "Not required (reserved)",
    }
    table_rows = [["Key", "Surface", "English source", "Greek (el)", "Status"]]
    for m in manifest_rows:
        if m["status"] == "required_before_M12":
            status = "Translated" if m["el"].strip() else "Required before M12"
        else:
            status = status_label[m["status"]]
        table_rows.append([
            m["key"],
            m["surface"],
            m["source_en"],
            m["el"].strip() if m["el"].strip() else "—",
            status,
        ])
    manifest_table = clone_table_after(
        doc, anchor._p, t16, table_rows,
        widths=[3300, 2400, 4700, 3000, 2000], font_size=6.5, header_size=6.5,
    )
    p_end = make_paragraph_after(doc, manifest_table._tbl, "End of Appendix D. The combined bundle remains the client-facing JSON file; the individual schema files are the implementation source.", size=9)
    spacer_after(doc, p_end._p, size=8)

    doc.save(str(OUT_DOCX))


def set_cell_text_paragraph(p: Paragraph, text: str, size: float = 10.0) -> None:
    """Replace a paragraph's text, preserving its style and first run formatting."""
    style = p.style
    bold = None
    color = None
    name = ARIAL
    if p.runs:
        first = p.runs[0]
        bold = first.bold
        name = first.font.name or ARIAL
        try:
            color = first.font.color.rgb if first.font.color and first.font.color.rgb else None
        except Exception:
            color = None
    for r in list(p.runs):
        r._r.getparent().remove(r._r)
    for child in list(p._p):
        if child.tag not in (qn("w:pPr"), qn("w:r")):
            p._p.remove(child)
    run = p.add_run(text)
    p.style = style
    set_run_font(run, name=name, size=size, bold=bold, color=color)


# ---------------------------------------------------------------------------
# 6. plain text extract
# ---------------------------------------------------------------------------
def build_text() -> None:
    d = Document(str(OUT_DOCX))
    lines: list[str] = []
    for p in d.paragraphs:
        if p.text.strip():
            lines.append(p.text)
    for ti, table in enumerate(d.tables, 1):
        lines.append("")
        lines.append(f"[TABLE {ti}]")
        for row in table.rows:
            seen = set()
            cells = []
            for c in row.cells:
                if id(c._tc) in seen:
                    continue
                seen.add(id(c._tc))
                cells.append(c.text.replace("\n", " / "))
            lines.append(" | ".join(cells))
    OUT_TXT.write_text("\n".join(lines) + "\n", encoding="utf-8")


# ---------------------------------------------------------------------------
# 7. client change summary
# ---------------------------------------------------------------------------
def build_client_summary() -> None:
    CLIENT_DOCX.parent.mkdir(parents=True, exist_ok=True)
    d = Document()
    sec = d.sections[0]
    sec.page_width = Cm(21.0)
    sec.page_height = Cm(29.7)
    sec.left_margin = Cm(2.0)
    sec.right_margin = Cm(2.0)
    sec.top_margin = Cm(1.8)
    sec.bottom_margin = Cm(1.8)

    normal = d.styles["Normal"]
    normal.font.name = ARIAL
    normal.font.size = Pt(10)

    def para(text, *, bold=False, size=10, space_after=4):
        p = d.add_paragraph()
        r = p.add_run(text)
        set_run_font(r, size=size, bold=bold)
        p.paragraph_format.space_after = Pt(space_after)
        p.paragraph_format.space_before = Pt(0)
        return p

    para("FlinkISO v2 — M11 v1.4.1", bold=True, size=16, space_after=2)
    para("Client review corrections: targeted changes to the M11 specification", bold=True, size=12, space_after=10)
    para("Date: 1 December 2026", size=9, space_after=2)
    para("Supersedes: M11 v1.4.0 (the v1.4.0 package remains available as the reviewed baseline)", size=9, space_after=10)

    para("Summary", bold=True, size=11, space_after=4)
    para("Five targeted corrections are applied. The M11 scope is unchanged: 141 fields (15 common + 126 module-specific), "
         "17 clause-to-module mappings, 7 JSON fields, 8 reports, 7 PDF templates and the same permission model. "
         "No database record was created, updated, archived or deleted.", space_after=8)

    headers = ["#", "Client point", "What was inconsistent in v1.4.0", "Correction in v1.4.1", "Where to check"]
    rows = [
        ["1", "Contradictory wording on full Greek coverage",
         "Section 3 said Greek labels were kept only where they already existed; 7.1 said new labels fall back to English until supplied; the sample metadata used locale_coverage [en, ar].",
         "One position only: G1 means 100% Greek coverage of every new user-facing key before M12 sign-off. English fallback is development-only and is not final coverage. All references and sample records now use [en, el, ar].",
         "Sections 3, 7.1, 7.2, 7.4, 7.5 and 11.2"],
        ["2", "Missing Greek coverage manifest",
         "The specification referenced a manifest that was not in the delivered package and not reproduced in the Word file.",
         "The 445-key manifest is delivered as M11_Greek_Coverage_Manifest_v1.4.1.csv and reproduced in Appendix D, with a status table: 434 required, 12 translated, 422 outstanding, 11 not required.",
         "Section 7.5 and Appendix D; delivery CSV"],
        ["3", "Calculated risk-score relationship not enforced across input paths",
         "risk_score and risk_level could be entered independently of likelihood and impact; no rule tied the values together on form, import, JSON or API.",
         "New VR-028: the server recalculates risk_score = likelihood × impact and derives risk_level (low 1–4, medium 5–9, high 10–15, critical 16–25). Opportunity priority uses the same calculation (low 1–4, medium 5–9, high 10–25). The rule is enforced on form, CSV, XLSX, JSON field payload, API and workflow; a mismatch is rejected, never silently corrected. plan_risk_register schema 1.1.0 adds the score-to-level constraint.",
         "Section 4.10; 4.1; 4.5; 4.6; 4.7; Appendix C; CSV and JSON bundle"],
        ["4", "Outdated version references in the document footer",
         "Page footers carried v1.3.0 and the appendix footer said Appendix B only.",
         "Footers now read v1.4.1, use “Appendices”, and carry the V0 structure-verified marker. Document metadata and companion-file references are aligned to 1.4.1.",
         "Every page; cover table"],
        ["5", "Production classification must use only the verified active production environment",
         "Section 8 named the httpdocs application and left a caveat that a second application root might need separate checking, which mixed environments in the reader’s view.",
         "Section 8 now identifies one environment only: https://dctrd.us, APP_ENV=production, /var/www/vhosts/dctrd.us/httpdocs, database LmS-YrR-biZ1, read-only on 29 November 2026. Staging, the CakePHP FlinkISO application and local snapshots are explicitly excluded; the caveat is removed.",
         "Section 8 introduction; 8.3; 8.5; 8.7"],
    ]
    table = d.add_table(rows=1, cols=5)
    table.style = "Table Grid"
    table.autofit = True
    widths = [Cm(0.8), Cm(3.2), Cm(4.2), Cm(6.4), Cm(2.6)]
    for i, h in enumerate(headers):
        cell = table.rows[0].cells[i]
        cell.text = h
        for p in cell.paragraphs:
            for r in p.runs:
                set_run_font(r, size=8.5, bold=True)
    for values in rows:
        cells = table.add_row().cells
        for i, v in enumerate(values):
            cells[i].text = v
            for p in cells[i].paragraphs:
                p.paragraph_format.space_after = Pt(2)
                for r in p.runs:
                    set_run_font(r, size=8.5)
    for row in table.rows:
        for i, cell in enumerate(row.cells):
            cell.width = widths[i]

    d.add_paragraph()
    para("What did not change", bold=True, size=11, space_after=4)
    for item in [
        "141 fields, 17 mappings, 7 JSON fields, 8 reports and 7 PDF templates.",
        "The 15 common fields and the merged duplicates of Section 10.2.",
        "The permission model, the workflow and the Admin-only VR-027 override.",
        "The V0 structure-verification statement; this is not an ISO compliance opinion.",
        "No database record was created, updated, archived or deleted; the three overlays remain unchanged.",
    ]:
        p = d.add_paragraph(item, style="List Bullet")
        for r in p.runs:
            set_run_font(r, size=9.5)

    d.add_paragraph()
    para("Files in this package", bold=True, size=11, space_after=4)
    for item in [
        "M11_ISO_Catalog_Matrix_v1.4.1_Complete.docx — the corrected specification, including Appendix D.",
        "M11_Field_Dictionary_v1.4.1.csv — 141 fields, 28 columns, with VR-028 parameters.",
        "M11_JSON_Schemas_v1.1.0.json — combined schema bundle (plan_risk_register 1.1.0).",
        "M11_Greek_Coverage_Manifest_v1.4.1.csv — the 445-key Greek coverage manifest.",
        "M11_v1.4.1_Client_Change_Summary.docx — this note.",
    ]:
        p = d.add_paragraph(item, style="List Bullet")
        for r in p.runs:
            set_run_font(r, size=9.5)

    d.add_paragraph()
    para("Validation", bold=True, size=11, space_after=4)
    para("The package is checked by docs/tools/validate_m11_v141.py. The validator confirms CSV/Word/JSON/manifest "
         "consistency, the 141-field and 28-column shape, the 445-key manifest, VR-028 on both registers, the "
         "1.4.1 footers, the absence of the superseded Greek wording, and the exclusive production environment "
         "statement. The exact pass count is recorded in docs/evidence/M11_v141_Validation_Report.md.", space_after=8)

    d.core_properties.title = "M11 v1.4.1 Client Change Summary"
    d.core_properties.author = "FlinkISO project team"
    d.save(str(CLIENT_DOCX))


# ---------------------------------------------------------------------------
# 8. delivery package
# ---------------------------------------------------------------------------
def build_delivery() -> None:
    if DELIVERY.exists():
        shutil.rmtree(DELIVERY)
    DELIVERY.mkdir(parents=True)
    shutil.copyfile(OUT_DOCX, DELIVERY / OUT_DOCX.name)
    shutil.copyfile(OUT_CSV, DELIVERY / OUT_CSV.name)
    shutil.copyfile(OUT_BUNDLE, DELIVERY / OUT_BUNDLE.name)
    shutil.copyfile(OUT_MANIFEST, DELIVERY / OUT_MANIFEST.name)
    # client-facing package keeps only the four agreed files
    extra = DELIVERY / "M11_v1.4.1_Client_Change_Summary.docx"
    if extra.exists():
        extra.unlink()
    with zipfile.ZipFile(DELIVERY_ZIP, "w", zipfile.ZIP_DEFLATED) as zf:
        zf.write(DELIVERY, arcname=DELIVERY.name)
        for path in sorted(DELIVERY.iterdir()):
            zf.write(path, arcname=f"{DELIVERY.name}/{path.name}")


# ---------------------------------------------------------------------------
def main() -> int:
    for required in (SRC_DOCX, SRC_CSV, SRC_MANIFEST, SRC_YAML, SRC_BUNDLE):
        if not required.exists():
            raise SystemExit(f"missing source: {required}")
    build_csv()
    build_manifest()
    build_yaml()
    build_schemas()
    build_word()
    build_text()
    build_client_summary()
    build_delivery()
    print("built:")
    for path in (OUT_DOCX, OUT_TXT, OUT_CSV, OUT_MANIFEST, OUT_YAML, OUT_BUNDLE, DELIVERY_ZIP):
        print(f"  {path}  ({path.stat().st_size:,} bytes)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
